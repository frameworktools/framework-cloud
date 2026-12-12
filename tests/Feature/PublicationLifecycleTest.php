<?php

namespace Tests\Feature;

use App\Http\Controllers\Api\V1\ProjectDataController;
use App\Http\Controllers\Api\V1\ProjectSetupController;
use App\Jobs\UpdateOnGitHub;
use App\Models\Blueprint;
use App\Models\Collection;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Project;
use App\Models\User;
use App\Services\GitHub\SetupUpdate;
use App\Support\ArtifactFlattener;
use App\Support\ArtifactPublisher;
use App\Support\ProjectData;
use App\Support\ProjectSetup;
use App\Support\ReportPublisher;
use App\Support\TrashPurge;
use Database\Seeders\BlueprintSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\TransientToken;
use Tests\TestCase;

class PublicationLifecycleTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private Project $project;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
        $this->user = User::factory()->create(['email_verified_at' => now()]);
        $this->project = Project::factory()->for($this->user)->create();
    }

    private function publish(int $n): DocumentVersion
    {
        return app(ArtifactPublisher::class)->publish($this->project, ['slug' => 'foo', 'visibility' => 'public', 'file' => UploadedFile::fake()->createWithContent('table.csv', "a,b\n$n,2\n")]);
    }

    public function test_deleted_post_flatten_version_does_not_redirect(): void
    {
        $this->publish(1);
        $doc = $this->publish(2)->document;
        app(ArtifactFlattener::class)->flatten($doc);
        $v = $this->publish(3);
        $this->publish(4);
        $this->actingAs($this->user)->delete("/published/$doc->id/versions/3")->assertRedirect();
        $this->assertTrue($v->fresh()->trashed());
        $this->get("/d/$doc->key/versions/3")->assertNotFound();
    }

    public function test_edits_during_a_github_build_still_need_an_update(): void
    {
        $p = $this->project;
        $p->update(['github_repo' => 'test/test', 'scaffold_status' => 'done', 'setup_updated_at' => now()->subMinutes(2)]);
        $job = new UpdateOnGitHub($p);
        $service = \Mockery::mock(SetupUpdate::class);
        $service->shouldReceive('run')->once()->andReturnUsing(function ($snapshot) {
            $snapshot->fresh()->update(['setup_updated_at' => now()->subMinute()]);

            return ['status' => 'done'];
        });
        $job->handle($service);
        $this->assertTrue($p->fresh()->githubUpdateAvailable());
    }

    public function test_same_second_setup_edits_are_not_marked_applied(): void
    {
        $this->project->update(['github_repo' => 'test/test', 'scaffold_status' => 'done', 'setup_updated_at' => now()]);
        $service = \Mockery::mock(SetupUpdate::class);
        $service->shouldReceive('run')->once()->andReturnUsing(function (Project $snapshot) {
            $snapshot->fresh()->update(['choices' => ['customized' => true]]);

            return ['status' => 'done'];
        });
        (new UpdateOnGitHub($this->project))->handle($service);
        $this->assertTrue($this->project->fresh()->githubUpdateAvailable());
    }

    public function test_editing_a_deleted_collection_artifact_returns_validation_errors(): void
    {
        $doc = $this->publish(1)->document;
        $c = Collection::create(['project_id' => $doc->project_id, 'title' => 'C', 'slug' => 'c', 'key' => 'c', 'visibility' => 'private']);
        $i = $c->items()->create(['document_id' => $doc->id, 'position' => 0]);
        $doc->delete();
        $this->actingAs($this->user)->patchJson("/collections/$c->id/items/$i->id", ['caption' => 'updated', 'share_unlisted' => false])->assertStatus(422);
    }

    public function test_failed_publication_does_not_reserve_a_report_slug(): void
    {
        $doc = $this->publish(1)->document;
        $doc->update(['visibility' => 'private']);
        $this->withToken($this->project->issuePullToken())->postJson('/api/v1/projects/'.$this->project->slug.'/reports', ['slug' => 'notes', 'title' => 'Notes', 'visibility' => 'public', 'publish' => true, 'blocks' => [['type' => 'artifact', 'document_id' => $doc->id]]])->assertStatus(422);
        $this->assertDatabaseMissing('reports', ['slug' => 'notes']);
    }

    public function test_a_missing_file_fails_the_move(): void
    {
        Storage::fake('r2');
        $v = $this->publish(1);
        Storage::disk('local')->delete($v->disk_path);
        $this->artisan('fw:move-artifacts', ['--to' => 'r2'])->expectsOutputToContain('missing')->assertFailed();
    }

    public function test_an_empty_bundle_stays_on_its_source_disk(): void
    {
        Storage::fake('r2');
        $v = $this->publish(1);
        $v->update(['entrypoint' => 'index.html', 'disk_path' => 'empty-bundle']);
        $this->artisan('fw:move-artifacts', ['--to' => 'r2'])->assertFailed();
        $this->assertSame('local', $v->fresh()->storage_disk);
    }

    public function test_restoring_a_purge_candidate_keeps_it(): void
    {
        $a = $this->publish(1)->document;
        $a->delete();
        $a->update(['deleted_at' => now()->subDays(45)]);
        $ran = false;
        Document::retrieved(function ($row) use (&$ran, $a) {
            if (! $ran && $row->is($a) && $row->trashed()) {
                $ran = true;
                $a->restore();
            }
        });
        TrashPurge::run($this->user->id);
        $this->assertTrue($ran);
        $this->assertDatabaseHas('documents', ['id' => $a->id, 'deleted_at' => null]);
    }

    public function test_concurrent_registry_edit_rechecks_the_revision(): void
    {
        $this->seed(BlueprintSeeder::class);
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();
        $this->actingAs($this->user)->post('/projects', ['name' => 'Survey Study', 'blueprint_id' => $blueprint->id, 'language' => 'r'])->assertRedirect();
        $p = Project::whereSlug('survey-study')->firstOrFail();
        $rev = ProjectData::for($p)['revision'];
        $push = function ($p, $path) use ($rev) {
            $p->withAccessToken(new TransientToken);
            $r = Request::create('/api/v1/projects/data', 'POST', ['base_revision' => $rev, 'entries' => [['name' => 'survey', 'path' => $path]]]);
            $r->setUserResolver(fn () => $p);

            return app(ProjectDataController::class)->update($r);
        };
        $other = $p->fresh();
        $this->assertSame(200, $push($p, 'first.csv')->status());
        $res = $push($other, 'second.csv');
        $this->assertSame(409, $res->status(), json_encode(ProjectData::for($p->fresh())));
    }

    public function test_concurrent_package_edit_rechecks_the_revision(): void
    {
        $this->seed(BlueprintSeeder::class);
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();
        $this->actingAs($this->user)->post('/projects', ['name' => 'Survey Study', 'blueprint_id' => $blueprint->id, 'language' => 'r'])->assertRedirect();
        $p = Project::whereSlug('survey-study')->firstOrFail();
        $rev = ProjectSetup::for($p)['revision'];
        $push = function ($p, $path) use ($rev) {
            $p->withAccessToken(new TransientToken);
            $r = Request::create('/api/v1/projects/setup/packages', 'POST', ['base_revision' => $rev, 'packages' => [['name' => 'dplyr', 'version' => $path]]]);
            $r->setUserResolver(fn () => $p);

            return app(ProjectSetupController::class)->packages($r);
        };
        $other = $p->fresh();
        $this->assertSame(200, $push($p, '1.1.3')->status());
        $res = $push($other, '1.1.4');
        $this->assertSame(409, $res->status(), json_encode($p->fresh()->choices['package_definitions']));
    }

    public function test_unfiled_report_rejects_ambiguous_artifact_slugs(): void
    {
        $this->publish(1);
        $this->project = Project::factory()->for($this->user)->create();
        $this->publish(2);
        $res = $this->withToken($this->user->createToken('test')->plainTextToken)->postJson('/api/v1/reports', ['title' => 'Study', 'blocks' => [['type' => 'artifact', 'artifact' => 'foo']]]);
        $this->assertSame(409, $res->status(), json_encode($res->json('blocks')));
    }

    public function test_usage_includes_unfiled_reports(): void
    {
        $doc = $this->publish(1)->document;
        app(ReportPublisher::class)->create($this->user->artifactHome(), ['title' => 'Study', 'blocks' => [['id' => 'a', 'type' => 'artifact', 'document_id' => $doc->id]]]);
        $this->actingAs($this->user)->get(route('artifacts.show', $doc->id))->assertOk()->assertInertia(fn ($page) => $page->has('usedIn', 1));
    }

    public function test_revoking_a_download_removes_the_local_copy(): void
    {
        $this->project->setPublicDownload(true);
        $path = storage_path('app/public-downloads/'.$this->project->public_download_key.'.zip');
        File::ensureDirectoryExists(dirname($path));
        file_put_contents($path, 'test');
        try {
            $this->project->setPublicDownload(false);
            $this->assertFileDoesNotExist($path);
        } finally {
            if (is_file($path)) {
                unlink($path);
            }
        }
    }

    public function test_transliterated_project_and_artifact_slugs_must_fit_the_database(): void
    {
        $name = str_repeat('щ', 90);
        $this->withToken($this->user->createToken('test')->plainTextToken)
            ->postJson('/api/v1/projects', ['name' => $name, 'project_type' => 'project'])->assertUnprocessable();
        $this->expectException(ValidationException::class);
        app(ArtifactPublisher::class)->publish($this->project, [
            'slug' => $name, 'file' => UploadedFile::fake()->createWithContent('table.csv', "a,b\n1,2\n"),
        ]);
    }
}
