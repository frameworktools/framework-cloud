<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Project;
use App\Models\User;
use App\Support\ArtifactPublisher;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** Every /d/{key} route answers 404 for a private artifact to anyone but its owner. */
class PrivateArtifactLooksMissingTest extends TestCase
{
    use RefreshDatabase;

    private function privateArtifact(array $data = []): Document
    {
        Storage::fake('local');
        $project = Project::factory()->for(User::factory()->create(['email_verified_at' => now()]))->create();

        return app(ArtifactPublisher::class)->publish($project, $data + ['visibility' => 'private', 'password' => 'artifact-secret',
            'file' => UploadedFile::fake()->createWithContent('figure.html', '<html>FIGURE</html>')])->document;
    }

    public function test_strangers_get_404_from_every_route(): void
    {
        $document = $this->privateArtifact();
        $key = $document->key;
        $stranger = User::factory()->create(['email_verified_at' => now()]);

        foreach ([null, $stranger] as $viewer) {
            $viewer ? $this->actingAs($viewer) : $this->app['auth']->forgetGuards();
            $this->get("/d/{$key}")->assertNotFound();
            $this->get("/d/{$key}/raw")->assertNotFound();
            $this->get("/d/{$key}/download")->assertNotFound();
            $this->get("/d/{$key}/versions/1")->assertNotFound();
            $this->get("/d/{$key}/versions/1/raw")->assertNotFound();
            $this->get("/d/{$key}/versions/1/download")->assertNotFound();
            $this->get("/d/{$key}/versions/1/figure_files/a.js")->assertNotFound();
            $this->get("/d/{$key}/figure_files/a.js")->assertNotFound();
            $this->post("/d/{$key}/unlock", ['password' => 'artifact-secret'])->assertNotFound();
            $this->post("/d/{$key}/unlock", ['password' => 'wrong-guess'])->assertNotFound();
        }
    }

    public function test_the_owner_still_opens_it(): void
    {
        $document = $this->privateArtifact();

        $this->actingAs($document->project->user)->get("/d/{$document->key}")->assertOk();
        $this->get("/d/{$document->key}/download")->assertOk();
    }
}
