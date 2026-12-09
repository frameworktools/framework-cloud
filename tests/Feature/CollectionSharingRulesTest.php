<?php

namespace Tests\Feature;

use App\Models\Collection;
use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/** Unlisted collections never hold private artifacts, and generated slugs fit their column. */
class CollectionSharingRulesTest extends TestCase
{
    use RefreshDatabase;

    private function project(): Project
    {
        return Project::factory()->for(User::factory()->create(['email_verified_at' => now()]))->create();
    }

    private function collection(Project $project, string $visibility): Collection
    {
        return Collection::create(['project_id' => $project->id, 'title' => 'Review', 'slug' => Str::random(10), 'key' => Str::random(24), 'visibility' => $visibility]);
    }

    private function artifact(Project $project, string $visibility): Document
    {
        return Document::create(['project_id' => $project->id, 'title' => 'Hidden estimates', 'slug' => Str::random(12), 'key' => Str::random(24),
            'content_type' => 'text/html', 'disk_path' => 'example.html', 'size_bytes' => 32, 'visibility' => $visibility]);
    }

    public function test_an_unlisted_collection_refuses_a_private_artifact(): void
    {
        $project = $this->project();
        $collection = $this->collection($project, 'unlisted');
        $private = $this->artifact($project, 'private');

        $this->actingAs($project->user)->post("/collections/{$collection->id}/items", ['document_id' => $private->id, 'share_unlisted' => true])->assertSessionHasErrors('document_id');
        $this->app['auth']->forgetGuards();
        $this->withToken($project->issuePullToken())->postJson("/api/v1/collections/{$collection->id}/items", ['document_id' => $private->id, 'share_unlisted' => true])
            ->assertUnprocessable()->assertJsonValidationErrors('document_id');
        $this->assertSame(0, $collection->items()->count());
    }

    public function test_an_item_cannot_stay_in_an_unlisted_collection_once_edited_while_private(): void
    {
        $project = $this->project();
        $collection = $this->collection($project, 'unlisted');
        $item = $collection->items()->create(['document_id' => $this->artifact($project, 'private')->id, 'share_unlisted' => true, 'position' => 0]);

        $this->actingAs($project->user)->patch("/collections/{$collection->id}/items/{$item->id}", ['caption' => 'Updated', 'share_unlisted' => true])->assertSessionHasErrors('document_id');
    }

    public function test_a_private_collection_with_private_artifacts_cannot_become_unlisted(): void
    {
        $project = $this->project();
        $collection = $this->collection($project, 'private');
        $collection->items()->create(['document_id' => $this->artifact($project, 'private')->id, 'share_unlisted' => true, 'position' => 0]);

        $this->actingAs($project->user)->patch("/collections/{$collection->id}", ['visibility' => 'unlisted'])->assertSessionHasErrors('visibility');
        $this->assertSame('private', $collection->fresh()->visibility);
        $this->postJson("/share/collection/{$collection->id}", ['visibility' => 'unlisted'])->assertUnprocessable()->assertJsonValidationErrors('visibility');
        $this->assertSame('private', $collection->fresh()->visibility);

        // Unlisted artifacts may go along
        $ok = $this->collection($project, 'private');
        $ok->items()->create(['document_id' => $this->artifact($project, 'unlisted')->id, 'share_unlisted' => true, 'position' => 0]);
        $this->patch("/collections/{$ok->id}", ['visibility' => 'unlisted'])->assertSessionHasNoErrors();
        $this->assertSame('unlisted', $ok->fresh()->visibility);
    }

    public function test_generated_slugs_fit_the_column(): void
    {
        $project = $this->project();
        $title = str_repeat('Longitudinal outcomes ', 12);

        $this->actingAs($project->user)->post("/projects/{$project->id}/collections", ['title' => mb_substr($title, 0, 255)])->assertRedirect();
        $this->app['auth']->forgetGuards();
        $this->withToken($project->issuePullToken())->postJson('/api/v1/collections', ['title' => mb_substr($title, 0, 255)])->assertCreated();

        foreach (Collection::where('project_id', $project->id)->pluck('slug') as $slug) {
            $this->assertLessThanOrEqual(120, strlen($slug));
            $this->assertMatchesRegularExpression('/^longitudinal-outcomes-.*-[a-z0-9]{8}$/', $slug);
        }
    }
}
