<?php

namespace Tests\Feature;

use App\Models\Facet;
use App\Models\Skill;
use App\Models\User;
use Database\Seeders\BlueprintSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * Unlisted skills and pieces share by link, as blueprints do: a random link
 * key opens their public page (/s/{key}, /p/{key}) and their app pages,
 * while their sequential ids stay closed to everyone but their owner.
 */
class SkillAndPieceLinkKeyTest extends TestCase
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

    private function skill(string $visibility = 'unlisted'): Skill
    {
        $skill = Skill::create(['user_id' => $this->owner->id, 'key' => "linked-{$visibility}", 'name' => 'Linked skill', 'description' => 'Linked.', 'visibility' => $visibility]);
        $skill->publishVersion(['content' => "---\nname: linked-{$visibility}\ndescription: Linked.\n---\n\nShared steps.\n", 'files' => []]);

        return $skill;
    }

    private function facet(string $kind, string $visibility = 'unlisted'): Facet
    {
        $facet = Facet::create(['user_id' => $this->owner->id, 'kind' => $kind, 'key' => "linked-{$kind}", 'name' => "Linked {$kind}", 'visibility' => $visibility]);
        $facet->publishVersion(['layer' => $kind === 'structure' ? ['type' => 'project', 'directories' => ['notebooks' => 'notebooks']] : []]);

        return $facet;
    }

    public function test_the_migration_gives_existing_skills_and_pieces_a_link_key(): void
    {
        $skill = $this->skill();
        $facet = $this->facet('structure');
        $migration = require database_path('migrations/2026_12_09_120000_add_public_key_to_skills_and_facets.php');

        $migration->down();
        $migration->up();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{16}$/', (string) DB::table('skills')->where('id', $skill->id)->value('public_key'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{16}$/', (string) DB::table('facets')->where('id', $facet->id)->value('public_key'));
        $this->assertSame(0, DB::table('skills')->whereNull('public_key')->count() + DB::table('facets')->whereNull('public_key')->count());
    }

    public function test_an_unlisted_skill_opens_by_its_link_key_not_its_id(): void
    {
        $skill = $this->skill();
        $url = $skill->publicUrl();
        $key = $skill->fresh()->public_key;
        $this->assertSame(url("/s/{$key}"), $url);

        $this->actingAs($this->viewer)->get("/skills/{$skill->id}")->assertNotFound();
        $this->actingAs($this->viewer)->get("/skills/{$skill->id}?key=wrong")->assertNotFound();
        $this->actingAs($this->viewer)->post("/skills/{$skill->id}/fork", ['key' => 'wrong'])->assertNotFound();

        // Its link opens it, and Copy and edit keeps the key
        $this->actingAs($this->viewer)->get("/skills/{$skill->id}?key={$key}")
            ->assertInertia(fn (Assert $page) => $page->component('Skills/Show')->where('link_key', $key)->where('skill.public_url', $url));
        $this->actingAs($this->viewer)->get("/skills/{$skill->id}/edit?key={$key}")->assertRedirect("/skills/{$skill->id}?key={$key}");
        $this->actingAs($this->viewer)->post("/skills/{$skill->id}/fork", ['key' => $key])->assertRedirect();
        $this->assertSame(1, Skill::where('user_id', $this->viewer->id)->count());
        // The copy is private and has its own key
        $copy = Skill::where('user_id', $this->viewer->id)->first();
        $this->assertSame('private', $copy->visibility);
        $this->assertNull($copy->publicUrl());

        // The owner opens it by id and gets its link and QR code
        $this->actingAs($this->owner)->get("/skills/{$skill->id}")
            ->assertInertia(fn (Assert $page) => $page->where('link_key', null)->where('share.url', $url)->where('share.code', null));
    }

    public function test_a_skills_public_page_opens_for_anyone_with_the_link(): void
    {
        $skill = $this->skill();
        $key = basename($skill->publicUrl());

        $this->get("/s/{$key}")->assertOk()
            ->assertSee('Linked skill')->assertSee('Shared steps.')
            // Unlisted pages stay out of search engines, and the app link carries the key
            ->assertSee('noindex', false)
            ->assertSee("/skills/{$skill->id}?key={$key}", false);
        $this->get('/s/AAAAAAAAAAAAAAAA')->assertNotFound();

        // A private skill keeps its key but its page closes
        $skill->update(['visibility' => 'private']);
        $this->get("/s/{$key}")->assertNotFound();
        $this->actingAs($this->viewer)->get("/skills/{$skill->id}?key={$key}")->assertNotFound();

        // A public skill's page links to its plain address
        $skill->update(['visibility' => 'public']);
        $this->get("/s/{$key}")->assertOk()->assertSee("/skills/{$skill->id}\"", false);
        $this->actingAs($this->viewer)->get("/skills/{$skill->id}")->assertOk();
    }

    public function test_an_unlisted_piece_has_a_public_page_and_copies_by_its_link_key(): void
    {
        foreach (['structure' => 'structures', 'package_set' => 'package-sets', 'skill_set' => 'skill-sets'] as $kind => $path) {
            $this->app['auth']->forgetGuards();
            $facet = $this->facet($kind);
            $url = $facet->publicUrl();
            $key = $facet->fresh()->public_key;
            $this->assertSame(url("/p/{$key}"), $url);

            $this->get("/p/{$key}")->assertOk()->assertSee("Linked {$kind}")->assertSee('Sign in to copy');
            $this->actingAs($this->viewer)->get("/p/{$key}")->assertOk()
                ->assertSee("/{$path}/{$facet->id}/fork", false)->assertSee("name=\"key\" value=\"{$key}\"", false);

            $this->actingAs($this->viewer)->post("/{$path}/{$facet->id}/fork")->assertNotFound();
            $this->actingAs($this->viewer)->post("/{$path}/{$facet->id}/fork", ['key' => 'wrong'])->assertNotFound();
            $this->actingAs($this->viewer)->post("/{$path}/{$facet->id}/fork", ['key' => $key])->assertRedirect();
            $this->assertSame(1, Facet::where('user_id', $this->viewer->id)->where('kind', $kind)->count());

            $facet->update(['visibility' => 'private']);
            $this->get("/p/{$key}")->assertNotFound();
        }
    }

    public function test_a_structures_page_lists_what_it_adds(): void
    {
        $facet = $this->facet('structure');

        $this->get(parse_url($facet->publicUrl(), PHP_URL_PATH))->assertOk()->assertSee('Folders')->assertSee('notebooks');
    }

    public function test_the_api_gives_a_skill_its_public_url_and_share(): void
    {
        $skill = $this->skill();
        $token = $this->owner->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/skills/linked-unlisted')->assertOk()
            ->assertJsonPath('public_url', $skill->publicUrl())
            ->assertJsonPath('share.url', $skill->publicUrl())
            ->assertJsonPath('share.code', null);

        // Another account reaches it by handle, and its app link carries the key
        $this->app['auth']->forgetGuards();
        $theirs = $this->viewer->createToken('t')->plainTextToken;
        $this->withToken($theirs)->getJson('/api/v1/skills/@owner/linked-unlisted')->assertOk()
            ->assertJsonPath('url', url("/skills/{$skill->id}?key=".$skill->fresh()->public_key));

        $skill->update(['visibility' => 'private']);
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->getJson('/api/v1/skills/linked-unlisted')->assertOk()
            ->assertJsonPath('public_url', null)->assertJsonPath('share', null);
    }

    public function test_the_api_lists_a_pieces_public_url(): void
    {
        $facet = $this->facet('structure');
        $token = $this->owner->createToken('t')->plainTextToken;

        $this->withToken($token)->getJson('/api/v1/structures')->assertOk()->assertJsonFragment(['public_url' => $facet->publicUrl()]);
    }

    public function test_the_share_dialog_shares_skills_and_pieces(): void
    {
        $skill = $this->skill('private');
        $facet = $this->facet('package_set', 'private');

        $this->actingAs($this->owner)->getJson("/share/skill/{$skill->id}")->assertOk()->assertJsonPath('share', null);
        $this->actingAs($this->owner)->postJson("/share/skill/{$skill->id}", ['visibility' => 'unlisted'])->assertOk()
            ->assertJsonPath('share.url', $skill->fresh()->publicUrl())->assertJsonPath('share.code', null);
        $this->actingAs($this->owner)->postJson("/share/piece/{$facet->id}", ['visibility' => 'public'])->assertOk()
            ->assertJsonPath('visibility', 'public')->assertJsonPath('share.url', $facet->fresh()->publicUrl());
        $this->assertNotNull($this->actingAs($this->owner)->getJson("/share/piece/{$facet->id}")->json('share.code'));

        // Only the owner shares them
        $this->actingAs($this->viewer)->getJson("/share/skill/{$skill->id}")->assertNotFound();
        $this->actingAs($this->viewer)->getJson("/share/piece/{$facet->id}")->assertNotFound();
    }

    public function test_listings_give_owners_their_items_public_url(): void
    {
        $skill = $this->skill();

        $this->actingAs($this->owner)->get('/skills')
            ->assertInertia(fn (Assert $page) => $page->where('skills', fn ($skills) => collect($skills)->firstWhere('id', $skill->id)['public_url'] === $skill->publicUrl()));
    }

    public function test_link_keys_stay_out_of_serialized_models(): void
    {
        $skill = $this->skill();
        $skill->publicUrl();

        $this->assertArrayNotHasKey('public_key', $skill->fresh()->toArray());
        $this->assertArrayNotHasKey('public_key', $this->facet('structure')->toArray());
    }
}
