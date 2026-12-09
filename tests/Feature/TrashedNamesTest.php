<?php

namespace Tests\Feature;

use App\Models\Document;
use App\Models\Project;
use App\Models\Skill;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** A name held by something in the Trash is still taken: new things get a clear error or bring it back, never a 500. */
class TrashedNamesTest extends TestCase
{
    use RefreshDatabase;

    private function skill(?User $owner, string $key, string $visibility = 'public'): Skill
    {
        $skill = Skill::create(['user_id' => $owner?->id, 'key' => $key, 'name' => 'Tidy tables', 'description' => 'x', 'visibility' => $visibility]);
        $skill->publishVersion(['content' => "---\nname: {$key}\ndescription: x\n---\nOne.", 'files' => []]);

        return $skill;
    }

    public function test_forking_a_skill_named_like_a_deleted_one_says_so(): void
    {
        $source = $this->skill(User::factory()->create(), 'tidy-tables');
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->skill($user, 'tidy-tables', 'private')->delete();

        $this->actingAs($user)->post("/skills/{$source->id}/fork")
            ->assertSessionHasErrors(['skill' => 'A deleted skill is named tidy-tables. Restore it from the Trash, or choose another name.']);
        $this->assertSame(1, Skill::withTrashed()->where('user_id', $user->id)->count());
    }

    public function test_importing_a_skill_named_like_a_deleted_one_says_so(): void
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $this->skill($user, 'tidy-tables', 'private')->delete();
        $content = "---\nname: tidy-tables\ndescription: Use when cleaning tables\n---\n\n# Tidy tables\n";
        Http::fake([
            'api.github.com/repos/someone/skills/contents/skills/tidy-tables/SKILL.md*' => Http::response(['type' => 'file', 'sha' => 's', 'size' => strlen($content), 'content' => base64_encode($content)]),
            'api.github.com/repos/someone/skills/contents/skills/tidy-tables*' => Http::response([
                ['name' => 'SKILL.md', 'path' => 'skills/tidy-tables/SKILL.md', 'type' => 'file', 'size' => strlen($content)],
            ]),
        ]);

        $this->actingAs($user)->post('/skills/import', ['url' => 'https://github.com/someone/skills/tree/main/skills/tidy-tables'])
            ->assertSessionHasErrors(['url' => 'A deleted skill is named tidy-tables. Restore it from the Trash, or choose another name.']);
        $this->assertSame(1, Skill::withTrashed()->where('user_id', $user->id)->count());
    }

    public function test_an_external_receipt_brings_a_deleted_artifact_back_from_the_trash(): void
    {
        $project = Project::factory()->create();
        $url = '/api/v1/projects/'.$project->slug.'/artifacts/external';
        $receipt = ['slug' => 'test-model', 'title' => 'Test model', 'kind' => 'model', 'driver' => 'folder', 'version' => 1, 'size_bytes' => 42, 'sha256' => str_repeat('a', 64), 'visibility' => 'private'];
        $this->withToken($project->issuePullToken())->postJson($url, $receipt)->assertOk();
        Document::sole()->delete();

        $this->postJson($url, ['version' => 2, 'sha256' => str_repeat('b', 64)] + $receipt)->assertOk()->assertJsonPath('version', 2);
        $document = Document::sole();
        $this->assertFalse($document->trashed());
        $this->assertSame([2, 1], $document->versions()->reorder()->orderByDesc('number')->pluck('number')->all());

        // The same delivery again, after another trip to the Trash, is idempotent
        $document->delete();
        $this->postJson($url, ['version' => 2, 'sha256' => str_repeat('b', 64)] + $receipt)->assertOk()->assertJsonPath('version', 2);
        $this->assertFalse(Document::sole()->trashed());

        // A deleted Cloud artifact's slug is not a folder publication's
        Document::sole()->forceDelete();
        Document::create(['project_id' => $project->id, 'slug' => 'test-model', 'key' => Document::newKey(), 'title' => 'Cloud', 'content_type' => 'text/csv', 'disk_path' => 'x', 'size_bytes' => 1, 'visibility' => 'private'])->delete();
        $this->postJson($url, $receipt)->assertConflict();
        $this->assertTrue(Document::withTrashed()->sole()->trashed());
    }
}
