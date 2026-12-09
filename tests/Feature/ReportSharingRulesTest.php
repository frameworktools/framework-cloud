<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Project;
use App\Models\Report;
use App\Models\User;
use App\Support\ArtifactPublisher;
use App\Support\ReportPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * A shared report never shows private artifacts: publishing refuses them,
 * opening a report to more readers checks its published version, and a
 * reader never sees an unavailable artifact's title or caption.
 */
class ReportSharingRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
    }

    private function project(): Project
    {
        return Project::factory()->for(User::factory()->create(['email_verified_at' => now()]))->create();
    }

    private function artifact(Project $project, string $visibility): Document
    {
        return app(ArtifactPublisher::class)->publish($project, ['title' => 'Secret figure title', 'visibility' => $visibility, 'slug' => "figure-{$visibility}",
            'file' => UploadedFile::fake()->createWithContent('figure.html', '<html>FIGURE</html>')])->document;
    }

    private function block(Document $document): array
    {
        return ['id' => 'figure', 'type' => 'artifact', 'document_id' => $document->id, 'caption' => 'Secret caption', 'share_unlisted' => true];
    }

    public function test_an_unlisted_report_refuses_a_private_artifact_at_publish(): void
    {
        $project = $this->project();
        $document = $this->artifact($project, 'private');
        $report = app(ReportPublisher::class)->create($project, ['title' => 'Notes', 'blocks' => [$this->block($document)]]);

        $this->actingAs($project->user)->post("/reports/{$report->id}/publish", ['visibility' => 'unlisted'])->assertSessionHasErrors('blocks.0.document_id');
        $this->assertSame(0, $report->versions()->count());
        $this->assertSame('private', $report->fresh()->visibility);
    }

    public function test_opening_a_report_checks_its_published_version(): void
    {
        $project = $this->project();
        $private = $this->artifact($project, 'private');
        $unlisted = $this->artifact($project, 'unlisted');
        $service = app(ReportPublisher::class);

        $report = $service->create($project, ['title' => 'Private one', 'blocks' => [$this->block($private)]]);
        $service->publish($report);
        $this->actingAs($project->user)->patch("/reports/{$report->id}", ['visibility' => 'unlisted'])->assertSessionHasErrors('visibility');
        $this->assertSame('private', $report->fresh()->visibility);
        $this->postJson("/share/report/{$report->id}", ['visibility' => 'unlisted'])->assertStatus(422)->assertJsonValidationErrors('visibility');
        $this->assertSame('private', $report->fresh()->visibility);

        $other = $service->create($project, ['title' => 'Unlisted one', 'blocks' => [$this->block($unlisted)]]);
        $service->publish($other);
        $this->patch("/reports/{$other->id}", ['visibility' => 'public'])->assertSessionHasErrors('visibility');
        $this->postJson("/share/report/{$other->id}", ['visibility' => 'public'])->assertStatus(422);
        $this->assertSame('private', $other->fresh()->visibility);

        // What the version can show, it may
        $this->postJson("/share/report/{$other->id}", ['visibility' => 'unlisted'])->assertOk()->assertJsonPath('visibility', 'unlisted');
    }

    public function test_publishing_with_a_new_visibility_over_the_api_checks_the_new_version(): void
    {
        $project = $this->project();
        $private = $this->artifact($project, 'private');
        $public = $this->artifact($project, 'public');
        $service = app(ReportPublisher::class);
        $report = $service->create($project, ['title' => 'Notes', 'blocks' => [$this->block($private)]]);
        $service->publish($report);

        // The old version had a private artifact; the new one replaces it
        $this->withToken($project->user->createToken('t')->plainTextToken)
            ->patchJson("/api/v1/projects/{$project->slug}/reports/{$report->key}", ['visibility' => 'public', 'publish' => true,
                'blocks' => [['type' => 'artifact', 'artifact' => $public->slug]]])->assertOk();
        $this->assertSame('public', $report->fresh()->visibility);
        $this->assertSame(2, $report->versions()->count());

        // Without publishing, the last version decides
        $other = $service->create($project, ['title' => 'Other', 'blocks' => [$this->block($private)]]);
        $service->publish($other);
        $this->patchJson("/api/v1/projects/{$project->slug}/reports/{$other->key}", ['visibility' => 'unlisted'])->assertStatus(422)->assertJsonValidationErrors('visibility');
    }

    public function test_readers_never_see_an_unavailable_artifacts_title_or_caption(): void
    {
        $project = $this->project();
        $document = $this->artifact($project, 'unlisted');
        $service = app(ReportPublisher::class);
        $report = $service->create($project, ['title' => 'Shared notes', 'visibility' => 'unlisted', 'blocks' => [$this->block($document)]]);
        $service->publish($report);

        $this->get($report->shareUrl())->assertOk()->assertSee('Secret figure title')->assertSee('Secret caption');

        $document->update(['visibility' => 'private']);
        $this->get($report->shareUrl())->assertOk()
            ->assertSee('Artifact unavailable')
            ->assertDontSee('Secret figure title')
            ->assertDontSee('Secret caption');

        // The owner still sees what they placed
        $this->actingAs($project->user)->get($report->shareUrl())->assertOk()->assertSee('Secret figure title');
    }
}
