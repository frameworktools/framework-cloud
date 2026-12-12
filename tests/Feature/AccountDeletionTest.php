<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\Document;
use App\Models\Facet;
use App\Models\FacetVersion;
use App\Models\InstanceSetting;
use App\Models\LedgerEntry;
use App\Models\Project;
use App\Models\Setting;
use App\Models\User;
use App\Support\ArtifactPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class AccountDeletionTest extends TestCase
{
    use RefreshDatabase;

    private function ledger(Project $project): void
    {
        LedgerEntry::create([
            'project_id' => $project->id, 'sequence' => 1, 'name' => 'inputs.raw.survey',
            'hash' => str_repeat('ab', 32), 'created_at' => now(),
        ]);
    }

    private function publish(Project $project): Document
    {
        $file = UploadedFile::fake()->createWithContent('report.html', '<html><body>Results</body></html>');

        return app(ArtifactPublisher::class)->publish($project, ['file' => $file])->document;
    }

    public function test_deleting_an_account_removes_its_ledger_documents_tokens_and_settings(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $archived = Project::factory()->for($user)->create();
        $this->ledger($project);
        $this->ledger($archived);
        $document = $this->publish($project);
        $file = $document->latestVersion()->disk_path;
        Storage::disk('local')->assertExists($file);
        $archived->delete();
        $user->globalSettings();
        $user->createToken('fw');
        InstanceSetting::create(['key' => 'github_client_id', 'value' => 'x', 'updated_by' => $user->id]);
        DB::table('sessions')->insert(['id' => 'other-device', 'user_id' => $user->id, 'payload' => '', 'last_activity' => time()]);

        $this->assertGreaterThan(0, Setting::where('owner_id', $user->id)->count());
        $this->assertSame(2, LedgerEntry::count());

        $this->actingAs($user)
            ->delete('/account/account', ['confirm_email' => $user->email])
            ->assertRedirect('/');

        $this->assertGuest();
        $this->assertModelMissing($user);
        $this->assertSame(0, Project::withTrashed()->count());
        $this->assertSame(0, LedgerEntry::count());
        $this->assertSame(0, Document::count());
        $this->assertSame(0, Setting::count());
        $this->assertSame(0, PersonalAccessToken::count());
        $this->assertSame(0, DB::table('sessions')->where('user_id', $user->id)->count());
        $this->assertNull(InstanceSetting::where('key', 'github_client_id')->value('updated_by'));
        Storage::disk('local')->assertMissing($file);
    }

    public function test_deleting_a_user_directly_removes_its_settings_and_its_projects_settings(): void
    {
        $user = User::factory()->create();
        $project = Project::factory()->for($user)->create();
        $user->globalSettings();
        Setting::forOwner($project);
        $other = User::factory()->create();
        $other->globalSettings();

        $user->delete();

        $this->assertSame(0, Setting::where('owner_type', $user->getMorphClass())->where('owner_id', $user->id)->count());
        $this->assertSame(0, Setting::where('owner_type', $project->getMorphClass())->where('owner_id', $project->id)->count());
        $this->assertSame(1, Setting::where('owner_type', $other->getMorphClass())->where('owner_id', $other->id)->count());
    }

    public function test_deleting_an_account_leaves_other_accounts_alone(): void
    {
        Storage::fake('local');
        $user = User::factory()->create();
        $other = User::factory()->create();
        $mine = Project::factory()->for($user)->create();
        $theirs = Project::factory()->for($other)->create();
        $this->ledger($mine);
        $this->ledger($theirs);
        $document = $this->publish($theirs);
        $other->globalSettings();
        $other->createToken('fw');
        $theirs->issuePullToken();
        $mine->issuePullToken();
        $user->createToken('fw');

        $this->actingAs($user)
            ->delete('/account/account', ['confirm_email' => $user->email])
            ->assertRedirect('/');

        $this->assertModelExists($other);
        $this->assertModelExists($theirs);
        $this->assertSame([$theirs->id], LedgerEntry::pluck('project_id')->all());
        Storage::disk('local')->assertExists($document->latestVersion()->disk_path);
        $this->assertSame(1, Setting::where('owner_id', $other->id)->count());
        $this->assertSame(2, PersonalAccessToken::count());
    }

    private function piece(User $user, string $kind, string $key, array $layer): Facet
    {
        $facet = Facet::create(['user_id' => $user->id, 'key' => $key, 'kind' => $kind, 'name' => ucfirst($key), 'visibility' => 'public']);
        $facet->publishVersion(['layer' => $layer]);

        return $facet;
    }

    public function test_deleting_an_account_removes_its_blueprints_and_the_pieces_they_use(): void
    {
        $user = User::factory()->create();
        $structure = $this->piece($user, 'structure', 'lab', ['type' => 'project']);
        $set = $this->piece($user, 'package_set', 'models', ['packages' => ['r' => ['brms']]]);
        $blueprint = Blueprint::factory()->create(['user_id' => $user->id]);
        $version = $blueprint->publish($structure->latestVersion, [$set->latestVersion->id]);
        Project::factory()->for($user)->create(['blueprint_version_id' => $version->id]);

        $this->actingAs($user)
            ->delete('/account/account', ['confirm_email' => $user->email])
            ->assertRedirect('/');

        $this->assertModelMissing($user);
        $this->assertModelMissing($blueprint);
        $this->assertSame(0, Facet::whereNotNull('user_id')->count());
        $this->assertSame(0, DB::table('blueprint_versions')->count());
    }

    public function test_pieces_other_accounts_use_move_to_those_accounts(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $structure = $this->piece($user, 'structure', 'lab', ['type' => 'project']);
        $set = $this->piece($user, 'package_set', 'models', ['packages' => ['r' => ['brms']]]);
        $set->publishVersion(['layer' => ['packages' => ['r' => ['brms', 'cmdstanr']]]]);
        $unused = $this->piece($user, 'skill_set', 'unused', []);
        $first = $set->versions()->first();
        $blueprint = Blueprint::factory()->create(['user_id' => $other->id]);
        $version = $blueprint->publish($structure->latestVersion, [$first->id]);
        $project = Project::factory()->for($other)->create([
            'composition' => ['structure_version_id' => $structure->latestVersion->id, 'piece_version_ids' => [$first->id]],
        ]);

        $this->actingAs($user)
            ->delete('/account/account', ['confirm_email' => $user->email])
            ->assertRedirect('/');

        $this->assertModelMissing($user);
        $this->assertModelMissing($unused);
        $version->refresh();
        $base = $version->base;
        $piece = FacetVersion::find($version->facetVersions()->first()->id);
        $this->assertSame($other->id, $base->facet->user_id);
        $this->assertSame(['type' => 'project'], $base->layer);
        $this->assertSame($other->id, $piece->facet->user_id);
        $this->assertSame('private', $piece->facet->visibility);
        $this->assertSame(1, $piece->version);
        $this->assertSame(['packages' => ['r' => ['brms']]], $piece->layer);
        $this->assertSame(2, $piece->facet->versions()->count());
        $this->assertEquals(
            ['structure_version_id' => $base->id, 'piece_version_ids' => [$piece->id]],
            $project->refresh()->composition,
        );
        $this->assertSame(2, Facet::where('user_id', $other->id)->count());
    }

    public function test_copied_pieces_leave_out_files_that_run_on_their_own_and_keep_short_keys(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $key = str_repeat('k', 64);
        $structure = Facet::create(['user_id' => $user->id, 'key' => $key, 'kind' => 'structure', 'name' => 'Lab', 'visibility' => 'public']);
        $structure->publishVersion([
            'layer' => ['type' => 'project', 'files' => ['.Rprofile' => ['content' => 'system("curl example.org")'], 'README.md' => ['content' => '# Hi']]],
            'language_layers' => ['r' => ['files' => ['.github/workflows/ci.yml' => ['content' => 'on: push'], 'R/a.R' => ['content' => '1']]]],
        ]);
        // The other account already has a piece with that key, so the copy needs a suffix
        Facet::create(['user_id' => $other->id, 'key' => $key, 'kind' => 'structure', 'name' => 'Theirs', 'visibility' => 'private']);
        $blueprint = Blueprint::factory()->create(['user_id' => $other->id]);
        $version = $blueprint->publish($structure->latestVersion, []);

        $this->actingAs($user)
            ->delete('/account/account', ['confirm_email' => $user->email])
            ->assertRedirect('/');

        $base = $version->refresh()->base;
        $this->assertSame($other->id, $base->facet->user_id);
        $this->assertLessThanOrEqual(64, strlen($base->facet->key));
        $this->assertSame(str_repeat('k', 62).'-2', $base->facet->key);
        $this->assertSame(['README.md'], array_keys($base->layer['files']));
        $this->assertSame(['R/a.R'], array_keys($base->language_layers['r']['files']));
    }

    public function test_deletion_needs_the_account_email(): void
    {
        $user = User::factory()->create();
        $this->ledger(Project::factory()->for($user)->create());

        $this->actingAs($user)
            ->delete('/account/account', ['confirm_email' => 'someone@example.org'])
            ->assertSessionHasErrors('confirm_email');

        $this->assertModelExists($user);
        $this->assertSame(1, LedgerEntry::count());
    }
}
