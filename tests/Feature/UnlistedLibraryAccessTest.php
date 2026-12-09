<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\Facet;
use App\Models\Skill;
use App\Models\User;
use App\Support\Catalog;
use App\Support\Resolver;
use Database\Seeders\BlueprintSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia as Assert;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Another account's unlisted blueprints, structures, package sets, skill
 * sets, and skills open only by their link. They never show in listings or
 * catalogs, and a sequential id alone doesn't open them.
 */
class UnlistedLibraryAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $owner;

    private User $viewer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(BlueprintSeeder::class);
        $this->owner = User::factory()->create(['email_verified_at' => now(), 'handle' => 'owner']);
        $this->viewer = User::factory()->create(['email_verified_at' => now()]);
    }

    private function blueprint(string $visibility = 'unlisted'): Blueprint
    {
        $blueprint = Blueprint::create(['user_id' => $this->owner->id, 'key' => "hidden-{$visibility}", 'name' => 'Hidden blueprint', 'visibility' => $visibility]);
        $blueprint->publish(Facet::whereNull('user_id')->where('key', 'project')->firstOrFail()->latestVersion, []);

        return $blueprint;
    }

    private function facet(string $kind): Facet
    {
        $facet = Facet::create(['user_id' => $this->owner->id, 'kind' => $kind, 'key' => "hidden-{$kind}", 'name' => "Hidden {$kind}", 'visibility' => 'unlisted']);
        $facet->publishVersion(['layer' => $kind === 'structure' ? ['type' => 'project'] : []]);

        return $facet;
    }

    private function skill(): Skill
    {
        $skill = Skill::create(['user_id' => $this->owner->id, 'key' => 'hidden-skill', 'name' => 'Hidden skill', 'description' => 'Hidden.', 'visibility' => 'unlisted']);
        $skill->publishVersion(['content' => "---\nname: hidden-skill\ndescription: Hidden.\n---\n\nSecret steps.\n", 'files' => []]);

        return $skill;
    }

    public function test_api_listings_leave_out_other_accounts_unlisted_items(): void
    {
        $this->blueprint();
        foreach (['structure', 'package_set', 'skill_set'] as $kind) {
            $this->facet($kind);
        }
        $this->skill();
        $token = $this->viewer->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/blueprints')->assertOk()->assertJsonMissing(['name' => 'Hidden blueprint']);
        $this->withToken($token)->getJson('/api/v1/structures')->assertOk()->assertJsonMissing(['name' => 'Hidden structure']);
        $this->withToken($token)->getJson('/api/v1/package-sets')->assertOk()->assertJsonMissing(['name' => 'Hidden package_set']);
        $this->withToken($token)->getJson('/api/v1/skill-sets')->assertOk()->assertJsonMissing(['name' => 'Hidden skill_set']);
        $this->withToken($token)->getJson('/api/v1/skills')->assertOk()->assertJsonMissing(['name' => 'Hidden skill']);

        // The owner still lists their own
        $this->app['auth']->forgetGuards();
        $mine = $this->owner->createToken('t')->plainTextToken;
        $this->withToken($mine)->getJson('/api/v1/blueprints')->assertOk()->assertJsonFragment(['name' => 'Hidden blueprint']);
        $this->withToken($mine)->getJson('/api/v1/skills')->assertOk()->assertJsonFragment(['name' => 'Hidden skill']);
    }

    public function test_catalogs_leave_out_other_accounts_unlisted_items(): void
    {
        foreach (['structure', 'package_set', 'skill_set'] as $kind) {
            $this->facet($kind);
        }
        $this->skill();

        $names = fn (User $user) => collect(Catalog::for($user))->only(['structures', 'package_sets', 'skill_sets', 'skills'])->flatten(1)->pluck('name')->all();
        $this->assertEmpty(array_intersect(['Hidden structure', 'Hidden package_set', 'Hidden skill_set', 'Hidden skill'], $names($this->viewer)));
        $this->assertCount(4, array_intersect(['Hidden structure', 'Hidden package_set', 'Hidden skill_set', 'Hidden skill'], $names($this->owner)));

        $this->assertEmpty(array_filter(Catalog::packageOptions($this->viewer, 'r'), fn ($option) => in_array('@owner/hidden-package_set', $option['sets'] ?? [], true)));
    }

    public function test_an_unlisted_blueprint_opens_by_its_link_key_not_its_id(): void
    {
        $blueprint = $this->blueprint();
        $blueprint->publicUrl();
        $key = $blueprint->fresh()->public_key;

        $this->actingAs($this->viewer)->get("/blueprints/{$blueprint->id}")->assertNotFound();
        $this->actingAs($this->viewer)->get("/blueprints/{$blueprint->id}?key=wrong")->assertNotFound();
        $this->actingAs($this->viewer)->post("/blueprints/{$blueprint->id}/fork")->assertNotFound();
        $this->actingAs($this->viewer)->postJson("/blueprints/{$blueprint->id}/preview", ['language' => 'r'])->assertNotFound();
        $this->actingAs($this->viewer)->get("/blueprints/create?from={$blueprint->id}")
            ->assertInertia(fn (Assert $page) => $page->missing('start.structure'));
        $this->actingAs($this->viewer)->postJson('/projects/preview', ['blueprint_id' => $blueprint->id, 'language' => 'r'])->assertNotFound();

        // Its link opens it, and copying it keeps the key
        $this->actingAs($this->viewer)->get("/blueprints/{$blueprint->id}?key={$key}")
            ->assertInertia(fn (Assert $page) => $page->component('Blueprints/Show')->where('link_key', $key));
        $this->actingAs($this->viewer)->post("/blueprints/{$blueprint->id}/fork", ['key' => $key])->assertRedirect();
        $this->assertSame(1, Blueprint::where('user_id', $this->viewer->id)->count());

        // The public page's app link carries the key
        $this->get("/b/{$key}")->assertOk()->assertSee("/blueprints/{$blueprint->id}?key={$key}", false);

        // The owner opens it by id
        $this->actingAs($this->owner)->get("/blueprints/{$blueprint->id}")->assertOk();
        $this->actingAs($this->owner)->postJson('/projects/preview', ['blueprint_id' => $blueprint->id, 'language' => 'r'])->assertOk();
    }

    public function test_other_accounts_unlisted_skills_and_facets_do_not_open_by_id(): void
    {
        $skill = $this->skill();
        $structure = $this->facet('structure');
        $packageSet = $this->facet('package_set');
        $skillSet = $this->facet('skill_set');

        $this->actingAs($this->viewer)->get("/skills/{$skill->id}")->assertNotFound();
        $this->actingAs($this->viewer)->get("/skills/{$skill->id}/edit")->assertNotFound();
        $this->actingAs($this->viewer)->post("/skills/{$skill->id}/fork")->assertNotFound();
        $this->actingAs($this->viewer)->post("/skills/{$skill->id}/publish", ['repo' => 'someone/repo'])->assertNotFound();
        $this->actingAs($this->viewer)->post("/structures/{$structure->id}/fork")->assertNotFound();
        $this->actingAs($this->viewer)->post("/package-sets/{$packageSet->id}/fork")->assertNotFound();
        $this->actingAs($this->viewer)->post("/skill-sets/{$skillSet->id}/fork")->assertNotFound();
        $this->actingAs($this->viewer)->post("/facets/{$structure->id}/publish", ['repo' => 'someone/repo'])->assertNotFound();
        $this->assertSame(0, Skill::where('user_id', $this->viewer->id)->count() + Facet::where('user_id', $this->viewer->id)->count());

        // The owner keeps using them
        $this->actingAs($this->owner)->get("/skills/{$skill->id}")->assertOk();
        $this->actingAs($this->owner)->get("/structures/{$structure->id}/edit")->assertOk();
    }

    public function test_a_bare_key_names_only_your_own_or_public_items_of_owners_without_handles(): void
    {
        // An owner without a handle: their items' handles are bare keys
        $owner = User::factory()->create(['email_verified_at' => now(), 'handle' => null]);
        $skill = Skill::create(['user_id' => $owner->id, 'key' => 'secret-steps', 'name' => 'Secret steps', 'description' => 'Hidden.', 'visibility' => 'unlisted']);
        $skill->publishVersion(['content' => "---\nname: secret-steps\ndescription: Hidden.\n---\n\nSecret steps.\n", 'files' => []]);
        $blueprint = Blueprint::create(['user_id' => $owner->id, 'key' => 'secret-plan', 'name' => 'Secret plan', 'visibility' => 'unlisted']);
        $blueprint->publish(Facet::whereNull('user_id')->where('key', 'project')->firstOrFail()->latestVersion, []);
        $set = Facet::create(['user_id' => $owner->id, 'kind' => 'package_set', 'key' => 'secret-set', 'name' => 'Secret set', 'visibility' => 'unlisted']);
        $set->publishVersion(['layer' => ['packages' => ['default_packages' => ['brms' => ['source' => 'cran']]]]]);
        $this->assertSame('secret-steps', $skill->fresh()->handle);

        Sanctum::actingAs($this->viewer, ['*']);
        $this->getJson('/api/v1/skills/secret-steps')->assertNotFound();
        $this->getJson('/api/v1/blueprints/secret-plan')->assertNotFound();
        foreach ([['blueprint' => 'secret-plan'], ['skills' => ['secret-steps']], ['package_sets' => ['secret-set']]] as $choices) {
            try {
                (new Resolver($this->viewer))->resolve(['name' => 'Mine', 'language' => 'r'] + $choices);
                $this->fail('A bare key named someone else\'s unlisted item: '.json_encode($choices));
            } catch (ValidationException) {
            }
        }

        // Their own items still open by bare key, and a public one opens for anyone
        Sanctum::actingAs($owner, ['*']);
        $this->getJson('/api/v1/skills/secret-steps')->assertOk()->assertJsonPath('key', 'secret-steps');
        $this->assertNotNull((new Resolver($owner))->resolve(['name' => 'Mine', 'language' => 'r', 'blueprint' => 'secret-plan'])['blueprint']);
        $skill->update(['visibility' => 'public']);
        Sanctum::actingAs($this->viewer, ['*']);
        $this->getJson('/api/v1/skills/secret-steps')->assertOk();
    }

    public function test_a_skills_snapshot_leaves_out_an_unlisted_parent(): void
    {
        $parent = $this->skill();
        $copy = Skill::create(['user_id' => $this->viewer->id, 'key' => 'my-copy', 'name' => 'My copy', 'visibility' => 'public', 'forked_from_id' => $parent->latestVersion->id]);
        $copy->publishVersion(['content' => "---\nname: my-copy\ndescription: Mine.\n---\n\nSteps.\n", 'files' => []]);

        // The copy's owner had the parent's link, so keeps its id
        Sanctum::actingAs($this->viewer, ['*']);
        $this->getJson('/api/v1/skills/sync/'.$copy->sync_id)->assertOk()->assertJsonPath('parent.skill_id', $parent->sync_id);

        // Anyone else reading the public copy doesn't learn it
        Sanctum::actingAs(User::factory()->create(['email_verified_at' => now()]), ['*']);
        $this->getJson('/api/v1/skills/sync/'.$copy->sync_id)->assertOk()->assertJsonPath('parent', null);
    }

    public function test_an_unlisted_blueprint_opened_by_its_link_starts_a_project(): void
    {
        foreach ([$this->owner, User::factory()->create(['email_verified_at' => now(), 'handle' => null])] as $owner) {
            $blueprint = Blueprint::create(['user_id' => $owner->id, 'key' => 'linked', 'name' => 'Linked blueprint', 'language' => 'r', 'visibility' => 'unlisted']);
            $blueprint->publish(Facet::whereNull('user_id')->where('key', 'project')->firstOrFail()->latestVersion, []);
            $key = $blueprint->fresh()->linkKey();

            // Without its key, the form neither lists nor takes it
            $this->actingAs($this->viewer)->get("/projects/create?blueprint={$blueprint->id}")
                ->assertInertia(fn (Assert $page) => $page->where('blueprints', fn ($rows) => collect($rows)->doesntContain('id', $blueprint->id)));
            $this->actingAs($this->viewer)->post('/projects', ['name' => 'No key', 'blueprint_id' => $blueprint->id, 'language' => 'r'])->assertSessionHasErrors('blueprint_id');

            // With it, the form lists it, previews it, and creates a project from it
            $this->actingAs($this->viewer)->get("/projects/create?blueprint={$blueprint->id}&key={$key}")
                ->assertInertia(fn (Assert $page) => $page->where('selected', $blueprint->id)
                    ->where('blueprints', fn ($rows) => collect($rows)->contains(fn ($row) => $row['id'] === $blueprint->id && $row['link_key'] === $key)));
            $this->actingAs($this->viewer)->postJson('/projects/preview', ['blueprint_id' => $blueprint->id, 'blueprint_key' => $key, 'language' => 'r'])->assertOk();
            $this->actingAs($this->viewer)->post('/projects', ['name' => "From {$owner->id}", 'blueprint_id' => $blueprint->id, 'blueprint_key' => $key, 'language' => 'r'])
                ->assertSessionHasNoErrors()->assertRedirect();
            $this->assertSame($blueprint->latestVersion->id, $this->viewer->projects()->latest('id')->first()->blueprint_version_id);
        }
    }

    public function test_an_unlisted_blueprints_present_dialog_has_no_short_code(): void
    {
        $blueprint = $this->blueprint();
        $this->get('/b/'.$blueprint->fresh()->linkKey())->assertOk()
            ->assertSee('Scan the code, or type the address.')
            ->assertDontSee(', enter', false);
    }

    public function test_public_items_still_open_by_id(): void
    {
        $blueprint = $this->blueprint('public');
        $skill = tap($this->skill())->update(['visibility' => 'public']);

        $this->actingAs($this->viewer)->get("/blueprints/{$blueprint->id}")->assertOk();
        $this->actingAs($this->viewer)->get("/skills/{$skill->id}")->assertOk();
    }
}
