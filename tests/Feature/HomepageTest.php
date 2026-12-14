<?php

namespace Tests\Feature;

use App\Models\Document;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class HomepageTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_hero_keeps_the_original_examples_and_opens_on_r_code(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $card = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-landing-demo]');

        $this->assertNotNull($card->querySelector('[data-demo-view="code"][aria-pressed="true"]'));
        $this->assertNotNull($card->querySelector('[data-demo-view-panel="results"][hidden]'));
        $this->assertNotNull($card->querySelector('[data-demo-view-panel="files"][hidden]'));
        $this->assertCount(6, $card->querySelectorAll('[data-demo-slide]'));
        $this->assertSame('Publish a plot', $card->querySelector('[data-demo-slide="0"]')->getAttribute('aria-label'));
        $this->assertSame('Publish a model', $card->querySelector('[data-demo-slide="1"]')->getAttribute('aria-label'));
        $code = $card->querySelector('[data-demo-slide]:not([hidden]) [data-demo-code="r"]:not([hidden])');
        $this->assertStringContainsString('library(framework)', $code->textContent);
        $this->assertStringContainsString('publish(plot, slug = "flipper-and-mass")', $code->textContent);
        // The results are deferred until the first tab switch.
        $panel = $card->querySelector('[data-demo-view-panel="results"]');
        $results = \Dom\HTMLDocument::createFromString($panel->querySelector('template')?->innerHTML ?? $panel->innerHTML, LIBXML_NOERROR);
        $this->assertCount(6, $results->querySelectorAll('[data-output]'));
        $this->assertNotNull($results->querySelector('[data-output="0"] [data-chart] img'));
        $this->assertNull($results->querySelector('[data-output="1"] [data-chart]'));
        $this->assertCount(2, $results->querySelectorAll('[data-model-table="r1"] tbody tr'));
        $this->assertCount(4, $results->querySelectorAll('[data-model-table="r2"] tbody tr'));
        $this->assertCount(3, $results->querySelectorAll('[data-table-search]'));
        $this->assertNull($results->querySelector('[data-table-export], [data-table-precision], [data-table-size]'));
        foreach ($results->querySelectorAll('a') as $link) {
            $this->assertSame('View on Framework Cloud', trim($link->textContent));
        }
        foreach (['penguin-body-mass/versions/2', 'penguin-analysis', 'study-results', 'field-measurements', 'penguin-integrity'] as $artifact) {
            $this->assertStringContainsString('https://framework.pub/@examples/penguin-study/'.$artifact, $html);
        }
    }

    public function test_each_hero_example_has_a_matching_project_file(): void
    {
        $html = $this->get('/')->assertOk()->getContent();
        $panel = \Dom\HTMLDocument::createFromString($html, LIBXML_NOERROR)->querySelector('[data-example-paths]');
        $editor = \Dom\HTMLDocument::createFromString($panel->querySelector('template')?->innerHTML ?? $panel->innerHTML, LIBXML_NOERROR);
        $paths = json_decode($panel->getAttribute('data-example-paths'), true);
        foreach ($paths as $language => $files) {
            $this->assertCount(6, array_unique($files));
            $this->assertStringContainsString('/plot.', $files[0]);
            $this->assertSame('settings/data.yml', $files[2]);
            $this->assertSame($language === 'stata' ? 'do/measurements.do' : 'settings/connections.yml', $files[4]);
            foreach ($files as $file) {
                $this->assertNotNull($editor->querySelector("[data-project-source-language=\"$language\"][data-project-source=\"$file\"]"));
            }
        }
    }

    public function test_the_homepage_keeps_its_workflow_and_explains_each_product(): void
    {
        $this->get('/')
            ->assertOk()
            ->assertSee('Structured workflows for statistics and data science')
            ->assertSee('Start your project')
            ->assertSee('Conduct your analysis')
            ->assertSee('Publish your work')
            ->assertSee('Start a Framework project')->assertSee('Start from Framework Cloud')->assertSee('Start from your computer')->assertSee('fw new penguin-study')->assertSee('destination=download', false)
            ->assertSee('Put it on GitHub')->assertSee('Download penguin-study.zip')
            ->assertSee('data-demo-slide', false)
            ->assertSee('data-bayes', false)
            ->assertSee('data-observations', false)
            ->assertSee('data-posterior', false)
            ->assertSee('Graphs in Stata');
    }

    public function test_without_a_live_example_the_result_card_has_no_link(): void
    {
        config(['framework.homepage_example_url' => null]);

        $this->get('/')->assertSee('Penguin body mass model')->assertDontSee('View model');
    }

    public function test_stata_tabs_appear_once_the_package_is_released(): void
    {
        config(['framework.stata_package' => true]);

        $response = $this->get('/')->assertSee('data-project-language="stata"', false);
        foreach (['r' => 'penguin-study', 'python' => 'penguin-study-python', 'stata' => 'penguin-study-stata'] as $language => $project) {
            $response->assertSee('data-plot-link="'.$language.'"', false)
                ->assertSee('data-model-link="'.$language.'"', false)
                ->assertSee("https://framework.pub/@examples/$project/flipper-and-mass")
                ->assertSee("https://framework.pub/@examples/$project/penguin-body-mass");
        }
    }

    public function test_the_example_command_publishes_two_public_versions_that_open_signed_out(): void
    {
        Storage::fake('local');
        config(['framework.artifacts_disk' => 'local']);

        $this->artisan('fw:homepage-example')->assertSuccessful();
        $this->artisan('fw:homepage-example')->assertSuccessful();

        $document = Document::where('slug', 'penguin-body-mass')->whereHas('project', fn ($q) => $q->where('slug', 'penguin-study'))->sole();
        $this->assertSame(2, $document->versions()->count());
        $this->assertSame('public', $document->visibility);

        $this->get($document->shareUrl())->assertOk()->assertSee('Version 2 (latest)', false);
        foreach (['penguins', 'mass-by-species', 'flipper-and-mass'] as $slug) {
            $other = Document::where('project_id', $document->project_id)->where('slug', $slug)->firstOrFail();
            $this->assertSame(1, $other->versions()->count());
            $this->get($other->shareUrl())->assertOk();
        }

        config(['framework.homepage_example_url' => $document->shareUrl()]);
        $this->get('/')->assertSee('View model')->assertSee('speciesGentoo')
            ->assertSee(parse_url($document->shareUrl(), PHP_URL_PATH), false);
    }
}
