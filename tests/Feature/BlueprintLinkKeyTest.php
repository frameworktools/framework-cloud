<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * A blueprint's link key is set once and never replaced, since its link
 * may already be shared.
 */
class BlueprintLinkKeyTest extends TestCase
{
    use RefreshDatabase;

    private function blueprint(string $key = 'linked'): Blueprint
    {
        $owner = User::factory()->create();

        return Blueprint::create(['user_id' => $owner->id, 'key' => $key, 'name' => 'Linked blueprint', 'visibility' => 'unlisted']);
    }

    public function test_a_blueprint_has_its_link_key_from_creation(): void
    {
        $blueprint = $this->blueprint();

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{16}$/', (string) DB::table('blueprints')->where('id', $blueprint->id)->value('public_key'));
    }

    public function test_stale_copies_of_a_keyless_blueprint_share_one_link(): void
    {
        $blueprint = $this->blueprint();
        DB::table('blueprints')->where('id', $blueprint->id)->update(['public_key' => null]);
        $first = Blueprint::find($blueprint->id);
        $second = Blueprint::find($blueprint->id);

        $url = $first->publicUrl();

        $this->assertSame($url, $second->publicUrl());
        $this->assertSame(basename($url), DB::table('blueprints')->where('id', $blueprint->id)->value('public_key'));
    }

    public function test_the_migration_backfills_missing_keys_and_keeps_existing_ones(): void
    {
        $shared = $this->blueprint('shared');
        $keyless = $this->blueprint('keyless');
        DB::table('blueprints')->where('id', $keyless->id)->update(['public_key' => null]);

        (require database_path('migrations/2026_12_09_120100_backfill_blueprint_public_keys.php'))->up();

        $this->assertSame($shared->public_key, DB::table('blueprints')->where('id', $shared->id)->value('public_key'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9]{16}$/', (string) DB::table('blueprints')->where('id', $keyless->id)->value('public_key'));
    }

    public function test_the_link_key_stays_out_of_serialized_blueprints(): void
    {
        $this->assertArrayNotHasKey('public_key', $this->blueprint()->toArray());
    }
}
