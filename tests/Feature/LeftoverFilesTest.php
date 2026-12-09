<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Models\User;
use App\Support\ArtifactPublisher;
use App\Support\ShareImage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Files kept beside an artifact or project go when it does. */
class LeftoverFilesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
    }

    private function project(): Project
    {
        return Project::factory()->for(User::factory()->create(['email_verified_at' => now()]))->create();
    }

    public function test_deleting_a_version_removes_its_share_image(): void
    {
        $document = app(ArtifactPublisher::class)->publish($this->project(), ['slug' => 'dag', 'visibility' => 'unlisted',
            'file' => UploadedFile::fake()->createWithContent('dag.dagitty', 'dag { a -> b }')])->document;
        $version = $document->latestVersion();
        $this->get(ShareImage::url($version))->assertOk();
        $image = 'share-images/'.$version->id.'-'.ShareImage::VERSION.'.png';
        Storage::disk('local')->assertExists($image);

        $document->forceDelete();

        Storage::disk('local')->assertMissing($image);
    }

    private function publicDownload(Project $project): string
    {
        config(['framework.content_url' => 'https://content.example.test', 'framework.content_signing_key' => 'test-signing-key',
            'framework.content_worker_disk' => 'local']);
        $project->forceFill(['public_download_key' => str_repeat('k', 32)])->save();
        $zip = Project::publicDownloadFolder($project->public_download_key).'/latest.zip';
        Storage::disk('local')->put($zip, 'zip');

        return $zip;
    }

    public function test_deleting_a_project_forever_removes_its_public_download_zips(): void
    {
        $project = $this->project();
        $zip = $this->publicDownload($project);

        $project->forceDelete();

        Storage::disk('local')->assertMissing($zip);
    }

    public function test_deleting_an_account_removes_its_projects_public_download_zips(): void
    {
        $project = $this->project();
        $zip = $this->publicDownload($project);

        $this->actingAs($project->user)->delete('/account/account', ['confirm_email' => $project->user->email])->assertRedirect('/');

        Storage::disk('local')->assertMissing($zip);
    }

    public function test_moving_artifacts_takes_their_chart_pages(): void
    {
        Storage::fake('r2');
        config(['framework.artifacts_disk' => 'local']);
        $spec = json_encode(['$schema' => 'https://vega.github.io/schema/vega-lite/v5.json', 'mark' => 'bar',
            'data' => ['values' => [['a' => 1]]], 'encoding' => ['x' => ['field' => 'a', 'type' => 'quantitative']]]);
        $version = app(ArtifactPublisher::class)->publish($this->project(), ['slug' => 'chart', 'visibility' => 'unlisted',
            'file' => UploadedFile::fake()->createWithContent('figure.vl.json', $spec)]);
        $page = dirname($version->disk_path).'/chart.html';
        Storage::disk('local')->assertExists($page);

        $this->artisan('fw:move-artifacts', ['--to' => 'r2', '--delete-source' => true])->assertSuccessful();

        Storage::disk('local')->assertMissing($page);
        Storage::disk('r2')->assertExists($page);
    }
}
