<?php

namespace Tests\Feature;

use App\Models\DocumentVersion;
use App\Models\Project;
use App\Models\User;
use App\Support\ArtifactPublisher;
use App\Support\DarkFigure;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/** An SVG figure gets light and dark display copies when it is published, served beside it. */
class FigureCopiesTest extends TestCase
{
    use RefreshDatabase;

    private const CONTENT = 'https://content.example.test';

    private const KEY = 'test-signing-key';

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->project = Project::factory()->for($user)->create(['slug' => 'priors']);
    }

    private function withWorker(): void
    {
        config(['app.url' => 'https://app.example.test', 'framework.content_url' => self::CONTENT,
            'framework.content_signing_key' => self::KEY, 'framework.content_worker_disk' => 'local']);
        URL::forceRootUrl('https://app.example.test');
    }

    private function figure(string $name = 'r-fig-prior-lines.svg'): string
    {
        return (string) file_get_contents(base_path("tests/fixtures/figures/{$name}"));
    }

    private function publish(string $content, string $name = 'prior-lines.svg', array $input = []): DocumentVersion
    {
        return app(ArtifactPublisher::class)->publish($this->project, $input + [
            'slug' => pathinfo($name, PATHINFO_FILENAME), 'visibility' => 'unlisted',
            'file' => UploadedFile::fake()->createWithContent($name, $content),
        ]);
    }

    private function copyPath(DocumentVersion $version, string $file): string
    {
        return dirname($version->disk_path).'/'.$file;
    }

    /** The claims in a Worker link, after checking its signature the way the Worker does. */
    private function claims(string $url): array
    {
        $this->assertStringStartsWith(self::CONTENT.'/c/', $url);
        preg_match('#/c/([A-Za-z0-9_-]+)\.([A-Za-z0-9_-]+)(?:/(.*))?$#', $url, $m);
        $this->assertSame(rtrim(strtr(base64_encode(hash_hmac('sha256', $m[1], self::KEY, true)), '+/', '-_'), '='), $m[2]);

        return json_decode(base64_decode(strtr($m[1], '-_', '+/')), true) + ['path' => $m[3] ?? ''];
    }

    // ---- Publishing ----

    public function test_publishing_an_svg_figure_stores_both_copies_beside_it(): void
    {
        $original = $this->figure();
        $version = $this->publish($original);
        $disk = Storage::disk('local');

        $this->assertSame($original, $disk->get($version->disk_path));
        $this->assertSame(DarkFigure::convert($original)['light'], $disk->get($this->copyPath($version, 'figure.light.svg')));
        $this->assertSame(DarkFigure::convert($original)['dark'], $disk->get($this->copyPath($version, 'figure.dark.svg')));
        $this->assertTrue(DarkFigure::has($version));
    }

    public function test_other_figures_get_no_copies(): void
    {
        $png = $this->publish(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='), 'dot.png');

        $this->assertNull(DarkFigure::path($png, 'dark'));
        $this->assertFalse(DarkFigure::has($png));
        $this->assertSame(['content'], array_map('basename', Storage::disk('local')->files(dirname($png->disk_path))));
    }

    public function test_a_figure_cloud_cannot_read_still_publishes_without_copies(): void
    {
        Log::spy();
        $version = $this->publish('<svg xmlns="http://www.w3.org/2000/svg"><rect', 'broken.svg');

        $this->assertTrue($version->exists);
        $this->assertFalse(Storage::disk('local')->exists($this->copyPath($version, 'figure.dark.svg')));
        $this->assertFalse(DarkFigure::has($version));
        Log::shouldHaveReceived('warning')->withArgs(fn ($message) => str_contains($message, 'display copies'))->once();
    }

    public function test_a_figure_over_the_size_cap_publishes_without_copies(): void
    {
        $big = str_replace('</svg>', '<!--'.str_repeat('x', DarkFigure::MAX_BYTES).'--></svg>', $this->figure());
        $version = $this->publish($big, 'big.svg');

        $this->assertTrue($version->exists);
        $this->assertFalse(DarkFigure::has($version));
    }

    public function test_deleting_a_version_deletes_its_copies(): void
    {
        $version = $this->publish($this->figure());
        $version->deleteFiles();

        $this->assertSame([], Storage::disk('local')->files(dirname($version->disk_path)));
    }

    public function test_merging_carries_the_copies(): void
    {
        $target = $this->publish($this->figure('stata-06.svg'), 'strips.svg')->document;
        $source = $this->publish($this->figure(), 'prior-lines.svg')->document;

        app(ArtifactPublisher::class)->merge($target, $source);
        $merged = $target->fresh()->latestVersion();

        $this->assertNotSame($source->latestVersion()->disk_path, $merged->disk_path);
        $this->assertSame(Storage::disk('local')->get($this->copyPath($source->latestVersion(), 'figure.dark.svg')), Storage::disk('local')->get($this->copyPath($merged, 'figure.dark.svg')));
        $this->assertTrue(DarkFigure::has($merged));
    }

    // ---- Reader page ----

    public function test_the_page_shows_the_copy_for_each_theme_through_the_worker(): void
    {
        $this->withWorker();
        $version = $this->publish($this->figure());

        $page = $this->get('https://app.example.test/d/'.$version->document->key)->assertOk()->getContent();
        preg_match('/<img data-figure="light" src="([^"]+)"[^>]*class="([^"]+)"/', $page, $light);
        preg_match('/<img data-figure="dark" src="([^"]+)"[^>]*class="([^"]+)"/', $page, $dark);

        $this->assertSame(['k' => $this->copyPath($version, 'figure.light.svg'), 't' => 'image/svg+xml'], array_intersect_key($this->claims(html_entity_decode($light[1])), ['k' => 1, 't' => 1]));
        $this->assertSame('prior-lines.light.svg', $this->claims(html_entity_decode($light[1]))['path']);
        $this->assertSame($this->copyPath($version, 'figure.dark.svg'), $this->claims(html_entity_decode($dark[1]))['k']);
        $this->assertArrayNotHasKey('a', $this->claims(html_entity_decode($dark[1])));
        // The theme class picks the copy
        $this->assertContains('dark:hidden', explode(' ', $light[2]));
        $this->assertContains('hidden', explode(' ', $dark[2]));
        $this->assertContains('dark:block', explode(' ', $dark[2]));
        $this->assertStringContainsString('loading="lazy"', $page);
        $this->assertStringContainsString('dark:bg-slate-800', $page);
        // The original stays the download
        $download = $this->get('https://app.example.test/d/'.$version->document->key.'/download')->assertRedirect();
        $this->assertSame($version->disk_path, $this->claims($download->headers->get('Location'))['k']);
    }

    public function test_a_figure_without_copies_shows_as_published_on_a_white_card(): void
    {
        $version = $this->publish($this->figure());
        Storage::disk('local')->delete([$this->copyPath($version, 'figure.light.svg'), $this->copyPath($version, 'figure.dark.svg')]);
        DarkFigure::forget($version);

        $page = $this->get('/d/'.$version->document->key)->assertOk()->getContent();

        $this->assertStringNotContainsString('data-figure=', $page);
        $this->assertStringContainsString('<img src="'.e($version->contentUrl()).'"', $page);
    }

    public function test_without_the_worker_the_app_serves_copies_under_signed_access(): void
    {
        $version = $this->publish($this->figure());

        $page = $this->get('/d/'.$version->document->key)->assertOk()->getContent();
        preg_match('/<img data-figure="dark" src="([^"]+)"/', $page, $m);
        $url = html_entity_decode($m[1]);
        $this->assertStringContainsString('/figure/1/', $url);
        $this->assertStringEndsWith('/dark.svg', $url);

        $response = $this->get($url)->assertOk();
        $this->assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertSame(Storage::disk('local')->get($this->copyPath($version, 'figure.dark.svg')), $response->streamedContent());

        // A wrong or missing access token is refused
        $this->get(preg_replace('#/figure/1/[^/]+/#', '/figure/1/nope/', $url))->assertForbidden();
        $this->get(str_replace('/dark.svg', '/sepia.svg', $url))->assertNotFound();
    }

    public function test_a_private_figure_s_copies_need_access(): void
    {
        $this->withWorker();
        $version = $this->publish($this->figure(), 'prior-lines.svg', ['visibility' => 'private']);

        $this->get('https://app.example.test/d/'.$version->document->key)->assertNotFound();
        $this->getJson('/api/embed/v1/artifacts/'.$version->document->key.'/versions/1/image/dark')->assertNotFound();
    }

    // ---- Embed API ----

    public function test_the_embed_document_names_both_copies(): void
    {
        $version = $this->publish($this->figure());
        $key = $version->document->key;

        $image = $this->getJson("/api/embed/v1/artifacts/{$key}")->assertOk()->json('image');

        $this->assertSame("http://localhost/api/embed/v1/artifacts/{$key}/versions/1/image", $image['url']);
        $this->assertSame("http://localhost/api/embed/v1/artifacts/{$key}/versions/1/image/light", $image['light_url']);
        $this->assertSame("http://localhost/api/embed/v1/artifacts/{$key}/versions/1/image/dark", $image['dark_url']);
        $this->assertSame('image/svg+xml', $image['content_type']);
    }

    public function test_an_embed_without_copies_has_no_theme_urls(): void
    {
        $version = $this->publish($this->figure());
        Storage::disk('local')->delete($this->copyPath($version, 'figure.dark.svg'));
        DarkFigure::forget($version);

        $image = $this->getJson('/api/embed/v1/artifacts/'.$version->document->key)->assertOk()->json('image');

        $this->assertArrayNotHasKey('light_url', $image);
        $this->assertArrayNotHasKey('dark_url', $image);
        $this->getJson('/api/embed/v1/artifacts/'.$version->document->key.'/versions/1/image/dark')->assertNotFound();
    }

    public function test_a_described_figure_embeds_as_its_copies_by_default(): void
    {
        $version = $this->publish($this->figure(), 'prior-lines.svg', [
            'plot_description' => UploadedFile::fake()->createWithContent('figure.phiz.json', (string) file_get_contents(base_path('tests/fixtures/artifacts/r-ggplot.phiz.json'))),
        ]);

        $embed = $this->getJson('/api/embed/v1/artifacts/'.$version->document->key)->assertOk()->json();

        // No chart runtime on the page: the light and dark copies show instead
        $this->assertSame('image', $embed['kind']);
        $this->assertNull($embed['spec']);
        $this->assertStringEndsWith('/image/light', $embed['image']['light_url']);
        $this->assertStringEndsWith('/image/dark', $embed['image']['dark_url']);
    }

    public function test_a_live_chart_keeps_its_spec_and_its_fallback_gets_the_copies(): void
    {
        $version = $this->publish($this->figure(), 'prior-lines.svg', [
            'plot_description' => UploadedFile::fake()->createWithContent('figure.phiz.json', (string) file_get_contents(base_path('tests/fixtures/artifacts/r-ggplot.phiz.json'))),
            'display' => ['interactive' => true],
        ]);

        $embed = $this->getJson('/api/embed/v1/artifacts/'.$version->document->key)->assertOk()->json();

        $this->assertSame('vega-lite', $embed['kind']);
        $this->assertNotNull($embed['spec']);
        $this->assertStringEndsWith('/image/dark', $embed['image']['dark_url']);
    }

    public function test_theme_images_redirect_to_signed_embed_links(): void
    {
        $this->withWorker();
        $version = $this->publish($this->figure());

        $response = $this->get('https://app.example.test/api/embed/v1/artifacts/'.$version->document->key.'/versions/1/image/dark')->assertRedirect();
        $claims = $this->claims($response->headers->get('Location'));

        $this->assertSame($this->copyPath($version, 'figure.dark.svg'), $claims['k']);
        $this->assertSame('image/svg+xml', $claims['t']);
        $this->assertSame('embed', $claims['c']);
        $this->assertSame('prior-lines.dark.svg', $claims['path']);
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('max-age=300', $response->headers->get('Cache-Control'));
    }

    public function test_without_the_worker_theme_images_are_sent_by_the_app(): void
    {
        $version = $this->publish($this->figure());

        $response = $this->get('/api/embed/v1/artifacts/'.$version->document->key.'/versions/1/image/light')->assertOk();

        $this->assertSame('image/svg+xml', $response->headers->get('Content-Type'));
        $this->assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
        $this->assertStringContainsString('sandbox', $response->headers->get('Content-Security-Policy'));
        $this->assertSame(Storage::disk('local')->get($this->copyPath($version, 'figure.light.svg')), $response->streamedContent());
        $this->get('/api/embed/v1/artifacts/'.$version->document->key.'/versions/1/image/sepia')->assertNotFound();
    }

    public function test_a_png_has_no_theme_images(): void
    {
        $png = $this->publish(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='), 'dot.png');

        $this->assertArrayNotHasKey('dark_url', $this->getJson('/api/embed/v1/artifacts/'.$png->document->key)->assertOk()->json('image'));
        $this->getJson('/api/embed/v1/artifacts/'.$png->document->key.'/versions/1/image/dark')->assertNotFound();
    }

    // ---- Backfill ----

    public function test_the_backfill_writes_missing_copies_and_skips_the_rest(): void
    {
        $old = $this->publish($this->figure(), 'old.svg');
        $current = $this->publish($this->figure('stata-06.svg'), 'current.svg');
        $this->publish(base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='), 'dot.png');
        // As if published before copies existed
        Storage::disk('local')->delete([$this->copyPath($old, 'figure.light.svg'), $this->copyPath($old, 'figure.dark.svg')]);
        Cache::flush();
        $before = Storage::disk('local')->lastModified($this->copyPath($current, 'figure.dark.svg'));

        $this->artisan('fw:figure-copies', ['--dry-run' => true])
            ->expectsOutputToContain('old v1')
            ->expectsOutputToContain('Would write copies for 1 figure(s). Skipped 1.')
            ->assertSuccessful();
        $this->assertFalse(Storage::disk('local')->exists($this->copyPath($old, 'figure.dark.svg')));

        $this->artisan('fw:figure-copies', ['--chunk' => 1])->expectsOutputToContain('Wrote copies for 1 figure(s). Skipped 1.')->assertSuccessful();
        $this->assertTrue(Storage::disk('local')->exists($this->copyPath($old, 'figure.light.svg')));
        $this->assertTrue(Storage::disk('local')->exists($this->copyPath($old, 'figure.dark.svg')));
        $this->assertTrue(DarkFigure::has($old));
        $this->assertSame($before, Storage::disk('local')->lastModified($this->copyPath($current, 'figure.dark.svg')));

        // Running again changes nothing
        $this->artisan('fw:figure-copies')->expectsOutputToContain('Wrote copies for 0 figure(s). Skipped 2.')->assertSuccessful();
        // --force rewrites them all
        $this->artisan('fw:figure-copies', ['--force' => true])->expectsOutputToContain('Wrote copies for 2 figure(s).')->assertSuccessful();
    }

    public function test_the_backfill_clears_a_remembered_absence(): void
    {
        $version = $this->publish($this->figure());
        Storage::disk('local')->delete([$this->copyPath($version, 'figure.light.svg'), $this->copyPath($version, 'figure.dark.svg')]);
        DarkFigure::forget($version);
        $this->assertFalse(DarkFigure::has($version));

        $this->artisan('fw:figure-copies')->assertSuccessful();

        $this->assertTrue(DarkFigure::has($version));
        $this->assertArrayHasKey('dark_url', $this->getJson('/api/embed/v1/artifacts/'.$version->document->key)->json('image'));
    }

    public function test_the_backfill_reports_figures_it_cannot_read(): void
    {
        $this->publish('<svg xmlns="http://www.w3.org/2000/svg"><rect', 'broken.svg');

        $this->artisan('fw:figure-copies')->expectsOutputToContain('broken v1: no copies')->expectsOutputToContain('1 without copies.')->assertSuccessful();
    }
}
