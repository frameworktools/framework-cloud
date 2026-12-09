<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\User;
use App\Support\ProjectLayers;
use Database\Seeders\BlueprintSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/** The New project page's steps: start from a blueprint, change its choices, review, and create. */
class ProjectCreationFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BlueprintSeeder::class);
    }

    private function blueprint(string $key): Blueprint
    {
        return Blueprint::whereNull('user_id')->where('key', $key)->firstOrFail();
    }

    /** @return array<string, mixed> */
    private function choices(): array
    {
        return [
            'blueprint_id' => $this->blueprint('project')->id, 'language' => 'r', 'workflow' => 'quarto', 'customized' => true,
            'structure' => 'framework/project', 'notebook_format' => 'rmarkdown', 'tools' => ['quarto' => true, 'renv' => true],
            'package_sets' => [], 'skill_sets' => [], 'skills' => [], 'excluded_skills' => [],
            'settings' => ['sensitive' => false, 'git' => true, 'hooks' => ['data_security'], 'ai' => ['enabled' => true, 'assistants' => ['claude' => true]]],
        ];
    }

    public function test_the_page_opens_on_the_step_in_the_link(): void
    {
        $user = User::factory()->create();
        $project = $this->blueprint('project')->id;

        $this->actingAs($user)->get('/projects/create')->assertInertia(fn (Assert $page) => $page->where('stage', 'start')->where('tab', null));
        // A blueprint link opens on the project's choices
        $this->actingAs($user)->get("/projects/create?blueprint={$project}")->assertInertia(fn (Assert $page) => $page->where('stage', 'project'));
        $this->actingAs($user)->get("/projects/create?blueprint={$project}&stage=start")->assertInertia(fn (Assert $page) => $page->where('stage', 'start'));
        $this->actingAs($user)->get('/projects/create?stage=project&tab=packages')->assertInertia(fn (Assert $page) => $page->where('stage', 'project')->where('tab', 'packages'));
        $this->actingAs($user)->get('/projects/create?stage=elsewhere')->assertInertia(fn (Assert $page) => $page->where('stage', 'start'));
    }

    public function test_a_changed_project_keeps_its_notebook_format_and_commit_hooks(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->postJson('/projects/preview', $this->choices())->assertOk();
        $this->actingAs($user)->post('/projects', $this->choices() + ['name' => 'Survey'])->assertSessionHasNoErrors();

        $layers = ProjectLayers::for($user->projects()->sole())['layers'];
        $choices = collect($layers)->firstWhere('kind', 'project')['layer'];
        $this->assertSame('rmarkdown', $choices['scaffold']['notebook_format']);
        $this->assertTrue($choices['git']['hooks']['data_security']);
        $this->assertFalse($choices['git']['hooks']['check_notebook_outputs']);
    }

    public function test_the_preview_resolves_git_sensitivity_and_agents_as_creating_would(): void
    {
        $user = User::factory()->create();
        $choices = $this->choices();
        $choices['structure'] = 'framework/project_sensitive';
        $choices['settings'] = ['sensitive' => true, 'git' => false, 'hooks' => [], 'ai' => ['enabled' => false, 'assistants' => []]];

        $this->actingAs($user)->postJson('/projects/preview', $choices)->assertOk()
            ->assertJsonPath('settings.git', false)
            ->assertJsonPath('settings.sensitive', true)
            ->assertJsonPath('agents.enabled', false);
    }

    public function test_a_project_and_a_blueprint_can_use_scripts_with_no_notebooks(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $scripts = ['workflow' => 'scripts', 'notebook_format' => null, 'tools' => ['renv' => false]] + $this->choices();

        $this->actingAs($user)->postJson('/projects/preview', $scripts)->assertOk();
        $this->actingAs($user)->post('/projects', $scripts + ['name' => 'Pipeline'])->assertSessionHasNoErrors();
        $layers = collect(ProjectLayers::for($user->projects()->sole())['layers']);
        $this->assertTrue($layers->contains('key', 'framework/workflow-scripts'));
        // No Quarto at all: no documents, manuscript, or slides
        $tools = $layers->last()['layer']['tools'];
        $this->assertFalse($tools['quarto'] || $tools['quarto_manuscript'] || $tools['quarto_slides']);

        $this->actingAs($user)->post('/blueprints', [
            'name' => 'Script pipeline', 'visibility' => 'private', 'language' => 'python', 'workflow' => 'scripts', 'notebook_format' => null,
            'structure' => 'framework/project', 'tools' => [], 'package_sets' => [], 'skill_sets' => [], 'skills' => [],
            'settings' => ['sensitive' => false, 'ai' => true, 'git' => true],
        ])->assertSessionHasNoErrors();
        $version = Blueprint::where('user_id', $user->id)->sole()->latestVersion;
        $this->assertSame(['scripts'], $version->compatibility()['workflows']);
    }

    public function test_a_scripts_project_stores_no_notebook_format_and_saves_again_without_one(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        // As the page sends it: a scripts project leaves the format out
        $scripts = ['workflow' => 'scripts', 'tools' => ['renv' => false]] + $this->choices();
        unset($scripts['notebook_format']);
        $this->actingAs($user)->post('/projects', $scripts + ['name' => 'Pipeline'])->assertSessionHasNoErrors();
        $project = $user->projects()->sole();

        // The edit page gets no format to replace the blueprint's quarto with, so the page sets it from the workflow
        $this->get("/projects/{$project->slug}/edit")->assertInertia(fn (Assert $page) => $page
            ->where('editing.choices.workflow', 'scripts')->missing('editing.choices.notebook_format'));
        // The blueprint's format kept over the stored workflow is refused
        $this->put("/projects/{$project->id}", $scripts + ['name' => 'Pipeline', 'notebook_format' => 'quarto', 'update_setup' => true])
            ->assertSessionHasErrors('notebook_format');
        $this->put("/projects/{$project->id}", $scripts + ['name' => 'Pipeline', 'update_setup' => true])->assertSessionHasNoErrors();
    }

    public function test_a_stata_project_can_turn_off_project_packages(): void
    {
        // Stata packages reach the spec with spec parity on
        config(['framework.spec_parity' => true]);
        $user = User::factory()->create(['email_verified_at' => now()]);
        $stata = ['language' => 'stata', 'workflow' => 'scripts', 'notebook_format' => null, 'tools' => []] + $this->choices();
        $stata['settings']['project_ado'] = false;

        $this->actingAs($user)->postJson('/projects/preview', $stata)->assertOk()->assertJsonPath('settings.project_ado', false);
        $stata['settings']['project_ado'] = true;
        $this->actingAs($user)->postJson('/projects/preview', $stata)->assertOk()->assertJsonPath('settings.project_ado', true);
    }

    public function test_the_page_seeds_each_blueprints_settings(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->get('/projects/create')->assertInertia(fn (Assert $page) => $page
            ->where('blueprints.0.handle', 'framework/project')
            ->has('blueprints.0.choices.scaffold.seed')
            ->has('blueprints.0.choices.quarto.html.theme')
            ->has('blueprints.0.choices.quarto.revealjs.theme')
            ->has('blueprints.0.choices.ide')
            ->where('blueprints.0.choices.publish_destination', '')
            ->has('ggplotThemes')
            ->has('quartoChoices'));
    }

    public function test_a_changed_project_keeps_its_scaffold_quarto_editor_and_publishing_choices(): void
    {
        $user = User::factory()->create();
        $choices = $this->choices() + [
            'scaffold' => ['seed_on_scaffold' => true, 'seed' => '42', 'set_theme_on_scaffold' => true, 'ggplot_theme' => 'theme_bw', 'source_all_functions' => false],
            'quarto' => ['html' => ['theme' => 'flatly', 'toc' => false], 'revealjs' => ['theme' => 'moon']],
            'ide' => 'rstudio',
            'publish_destination' => 'github',
        ];

        $this->actingAs($user)->postJson('/projects/preview', $choices)->assertOk();
        $this->actingAs($user)->post('/projects', $choices + ['name' => 'Survey'])->assertSessionHasNoErrors();

        $layer = collect(ProjectLayers::for($user->projects()->sole())['layers'])->firstWhere('kind', 'project')['layer'];
        $this->assertSame('42', $layer['scaffold']['seed']);
        $this->assertSame('theme_bw', $layer['scaffold']['ggplot_theme']);
        $this->assertFalse($layer['scaffold']['source_all_functions']);
        $this->assertSame('rstudio', $layer['scaffold']['ide']);
        $this->assertSame('flatly', $layer['quarto']['html']['theme']);
        $this->assertFalse($layer['quarto']['html']['toc']);
        $this->assertSame('moon', $layer['quarto']['revealjs']['theme']);
        $this->assertSame('github', $layer['publish']['default']);
    }

    public function test_quarto_choices_are_checked(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', $this->choices() + ['name' => 'Survey', 'quarto' => ['html' => ['theme' => 'not-a-theme']]])
            ->assertSessionHasErrors('quarto.html.theme');
        $this->actingAs($user)->post('/projects', $this->choices() + ['name' => 'Survey', 'ide' => 'emacs'])->assertSessionHasErrors('ide');
        $this->assertSame(0, $user->projects()->count());
    }

    public function test_saving_as_a_blueprint_creates_a_private_blueprint_and_the_project(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', $this->choices() + [
            'name' => 'Survey',
            'new_blueprint' => [
                'name' => 'Survey setup', 'description' => 'Survey work', 'visibility' => 'private', 'language' => 'r',
                'agents' => ['claude'], 'workflow' => 'quarto', 'notebook_format' => 'rmarkdown', 'structure' => 'framework/project',
                'tools' => ['quarto' => true, 'renv' => true, 'targets' => false], 'package_sets' => [], 'skill_sets' => [], 'skills' => [], 'excluded_skills' => [],
                'settings' => ['git' => true, 'hooks' => ['data_security'], 'ai' => true],
                'scaffold' => ['seed_on_scaffold' => true, 'seed' => '7', 'set_theme_on_scaffold' => false, 'ggplot_theme' => 'theme_minimal', 'source_all_functions' => true],
                'quarto' => ['html' => ['theme' => 'flatly'], 'revealjs' => ['theme' => 'moon']],
                'ide' => 'rstudio', 'publish_destination' => 'cloud',
            ],
        ])->assertSessionHasNoErrors()->assertRedirect();

        $this->assertSame(1, $user->projects()->count());
        $saved = Blueprint::where('user_id', $user->id)->sole();
        $this->assertSame('Survey setup', $saved->name);
        $this->assertSame('private', $saved->visibility);
        $this->assertSame('r', $saved->language);
        $this->assertSame(['claude'], $saved->latestVersion->agent_defaults);
        $this->assertSame('rmarkdown', $saved->latestVersion->layer['scaffold']['notebook_format']);
        $this->assertTrue($saved->latestVersion->layer['git']['hooks']['data_security']);
        $this->assertSame('7', $saved->latestVersion->layer['scaffold']['seed']);
        $this->assertSame('flatly', $saved->latestVersion->layer['quarto']['html']['theme']);
        $this->assertSame('cloud', $saved->latestVersion->layer['publish']['default']);
        $this->assertSame('rstudio', $saved->latestVersion->ide);
    }

    public function test_a_blueprint_that_cant_be_saved_stops_the_project_too(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post('/projects', $this->choices() + [
            'name' => 'Survey',
            'new_blueprint' => ['name' => '', 'visibility' => 'private', 'language' => 'r', 'structure' => 'framework/project'],
        ])->assertSessionHasErrors('new_blueprint.name');

        $this->assertSame(0, $user->projects()->count());
        $this->assertSame(0, Blueprint::where('user_id', $user->id)->count());
    }
}
