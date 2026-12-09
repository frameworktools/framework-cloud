<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\BlueprintVersion;
use App\Models\Facet;
use App\Models\FacetVersion;
use App\Models\User;
use App\Support\ProjectDefaults;
use App\Support\ProjectLayers;
use Database\Seeders\BlueprintSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class BlueprintCatalogTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BlueprintSeeder::class);
    }

    private function system(string $key): Blueprint
    {
        return Blueprint::whereNull('user_id')->where('key', $key)->firstOrFail();
    }

    public function test_a_new_server_address_makes_no_new_versions_and_layers_name_the_current_one(): void
    {
        $count = fn () => [BlueprintVersion::count(), FacetVersion::count()];
        $before = $count();

        URL::forceRootUrl('https://moved.example.org');
        $this->seed(BlueprintSeeder::class);
        $this->assertSame($before, $count());

        $set = Facet::whereNull('user_id')->where('kind', 'skill_set')->get()
            ->first(fn (Facet $f) => collect($f->latestVersion->language_layers['r']['skills'] ?? [])->contains(fn ($e) => isset($e['sync'])));
        $this->assertNotNull($set);
        $entries = ProjectLayers::entries($set->latestVersion, 'r');
        $synced = collect(end($entries)['layer']['skills'])->filter(fn ($e) => isset($e['sync']));
        $this->assertNotEmpty($synced);
        $this->assertStringEndsWith('://moved.example.org', url('/'));
        $this->assertSame([url('/')], $synced->pluck('sync.server')->unique()->values()->all());
    }

    public function test_the_catalog_lists_what_each_blueprint_supports_and_where_browsing_starts(): void
    {
        $user = User::factory()->create(['email_verified_at' => now(), 'project_defaults' => ['language' => 'python']]);

        $this->actingAs($user)->get('/blueprints')->assertInertia(fn (Assert $page) => $page
            ->component('Blueprints/Index')
            ->where('language', 'python')
            ->where('workflows.python', 'jupyter')
            ->where('default_blueprint', 'framework/project')
            // Short names, Bare last
            ->where('blueprints.0.name', 'Standard')
            ->where('blueprints.8.name', 'Bare')
            // Course is Quarto only and has no Stata; Standard has Scripts only for Stata
            ->where('blueprints.3.combinations', ['r' => ['quarto'], 'python' => ['quarto']])
            ->where('blueprints.0.combinations.stata', ['scripts'])
            ->where('blueprints.0.can_be_default', true));
    }

    public function test_the_preview_resolves_the_blueprint_language_and_workflow_with_saved_defaults(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $standard = $this->system('project');
        $paths = fn (array $body) => collect($this->actingAs($user)->postJson("/blueprints/{$standard->id}/preview", $body)->assertOk()->json('tree'))->pluck('path');

        $this->assertContains('_quarto.yml', $paths(['language' => 'r', 'workflow' => 'quarto']));
        $this->assertNotContains('_quarto.yml', $paths(['language' => 'r', 'workflow' => 'scripts']));

        // Python gets no R packages
        $python = $this->actingAs($user)->postJson("/blueprints/{$standard->id}/preview", ['language' => 'python', 'workflow' => 'jupyter'])->assertOk();
        $this->assertSame('jupyter', $python->json('workflow'));
        $this->assertNotContains('dplyr', collect($python->json('packages'))->pluck('name'));

        // A combination the blueprint doesn't support says so
        $course = $this->actingAs($user)->postJson("/blueprints/{$this->system('course')->id}/preview", ['language' => 'stata', 'workflow' => 'scripts'])->assertOk();
        $this->assertFalse($course->json('available'));
    }

    public function test_set_as_default_changes_only_the_blueprint_and_that_languages_workflow(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $setting = $user->globalSettings();
        $doc = $setting->document;
        $doc['defaults'] = ['project_type' => 'project', 'ide' => 'vscode', 'workflows' => ['r' => 'quarto', 'python' => 'jupyter'], 'notebook_format' => 'rmarkdown'] + $doc['defaults'];
        $setting->replaceDocument($doc);

        // A Python default doesn't touch R's, or the R project type the packages read offline
        $this->actingAs($user)->post("/blueprints/{$this->system('project_sensitive')->id}/default", ['language' => 'python', 'workflow' => 'scripts'])
            ->assertSessionHas('status', 'blueprint-default');
        $this->assertSame('framework/project_sensitive', ProjectDefaults::blueprint($user->fresh(), 'python')->handle);
        $this->assertSame('framework/project', ProjectDefaults::blueprint($user->fresh(), 'r')->handle);
        $doc = $user->fresh()->globalSettings()->document;
        $this->assertSame('project', $doc['defaults']['project_type']);
        // The list marks each language's own default
        $this->actingAs($user)->get('/blueprints')->assertInertia(fn ($page) => $page
            ->where('default_blueprint', 'framework/project')
            ->where('default_blueprints.python', 'framework/project_sensitive')
            ->where('default_blueprints.r', 'framework/project'));

        // Only supported combinations
        $this->actingAs($user)->post("/blueprints/{$this->system('course')->id}/default", ['language' => 'r', 'workflow' => 'jupyter'])->assertSessionHasErrors('workflow');

        // Your own blueprint can be the default. The packages get its structure's type for offline use
        $mine = $this->forkOf($user, 'project');
        $this->actingAs($user)->post("/blueprints/{$mine->id}/default", ['language' => 'r', 'workflow' => 'quarto'])->assertSessionHas('status', 'blueprint-default');
        $this->assertSame($mine->fresh()->handle, ProjectDefaults::for($user->fresh())['blueprint']);
        $this->assertSame('project', $user->fresh()->globalSettings()->document['defaults']['project_type']);

        // Choosing a Framework blueprint again clears it, and deleting it falls back to the type
        $this->actingAs($user)->post("/blueprints/{$this->system('project_sensitive')->id}/default", ['language' => 'r', 'workflow' => 'quarto']);
        $this->assertSame('framework/project_sensitive', ProjectDefaults::for($user->fresh())['blueprint']);
        $this->actingAs($user)->post("/blueprints/{$mine->id}/default", ['language' => 'r', 'workflow' => 'quarto']);
        $mine->delete();
        $this->assertSame('framework/project', ProjectDefaults::for($user->fresh())['blueprint']);

        // Someone else's blueprint can't be
        $other = User::factory()->create(['email_verified_at' => now()]);
        $theirs = $this->forkOf($other, 'project');
        $this->actingAs($user)->post("/blueprints/{$theirs->id}/default", ['language' => 'r', 'workflow' => 'quarto'])->assertNotFound();
    }

    private function forkOf(User $user, string $key): Blueprint
    {
        $this->actingAs($user)->post("/blueprints/{$this->system($key)->id}/fork");

        return Blueprint::where('user_id', $user->id)->latest('id')->firstOrFail();
    }

    public function test_copy_and_edit_carries_the_browsed_language_and_workflow(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->post("/blueprints/{$this->system('project')->id}/fork", ['language' => 'python', 'workflow' => 'scripts'])->assertRedirect();
        $copy = Blueprint::where('user_id', $user->id)->sole();
        $this->assertSame('python', $copy->language);
        $this->assertSame(['python' => 'scripts'], $copy->latestVersion->default_workflow);
        $this->assertSame(['python'], $copy->latestVersion->languages);
        $this->assertSame(['scripts'], $copy->latestVersion->workflows);

        // Narrowing the copy drops a default workflow it no longer has
        $this->actingAs($user)->put("/blueprints/{$copy->id}", ['name' => 'Notebooks', 'visibility' => 'private', 'language' => 'python', 'structure' => 'framework/project', 'tools' => [], 'package_sets' => [], 'skill_sets' => [], 'skills' => [],
            'settings' => ['sensitive' => false, 'ai' => true, 'git' => true], 'languages' => ['python'], 'workflows' => ['jupyter']])->assertSessionHasNoErrors();
        $this->assertSame(['python' => 'jupyter'], $copy->fresh()->latestVersion->default_workflow);
        $copy->fresh()->latestVersion->update(['default_workflow' => ['python' => 'scripts']]);

        $this->actingAs($user)->get("/blueprints/{$copy->id}/edit")->assertInertia(fn (Assert $page) => $page
            ->where('start.language', 'python')->where('start.default_workflow.python', 'jupyter'));
    }

    public function test_new_project_opens_with_the_destination_the_homepage_links_pass(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);

        $this->actingAs($user)->get('/projects/create?destination=github')->assertInertia(fn (Assert $page) => $page->where('start.destination', 'github'));
        $this->actingAs($user)->get('/projects/create?destination=download')->assertInertia(fn (Assert $page) => $page->where('start.destination', 'download'));
        $this->actingAs($user)->get('/projects/create?destination=elsewhere')->assertInertia(fn (Assert $page) => $page->where('start.destination', null));
    }

    public function test_new_project_opens_with_the_language_and_workflow_and_creates_with_them(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $standard = $this->system('project');

        $this->actingAs($user)->get("/projects/create?blueprint={$standard->id}&language=python&workflow=scripts")->assertInertia(fn (Assert $page) => $page
            ->where('selected', $standard->id)->where('start.language', 'python')->where('start.workflow', 'scripts'));

        $this->actingAs($user)->postJson('/projects/preview', ['blueprint_id' => $standard->id, 'language' => 'python', 'workflow' => 'scripts'])
            ->assertOk()->assertJsonPath('workflow.key', 'scripts');

        $this->actingAs($user)->post('/projects', ['name' => 'Survey', 'blueprint_id' => $standard->id, 'language' => 'python', 'workflow' => 'scripts'])->assertSessionHasNoErrors();
        $resolved = $user->projects()->sole()->resolved;
        $layers = collect((is_string($resolved) ? json_decode($resolved, true) : $resolved)['layers']);
        $this->assertTrue($layers->contains(fn (array $l) => str_contains((string) ($l['key'] ?? ''), 'workflow-scripts')));
        $this->assertFalse($layers->contains(fn (array $l) => str_contains((string) ($l['key'] ?? ''), 'workflow-jupyter')));
    }
}
