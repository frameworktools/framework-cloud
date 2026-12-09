<?php

namespace Tests\Feature\Api\V1;

use App\Models\GitHubAccount;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Linking a repository another project holds: trashed ones count, and only your own project is named. */
class RepositoryLinkConflictTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.github.client_id' => 'Iv1.test', 'services.github.app_slug' => 'framework-pub']);
        Http::fake(['api.github.com/repos/lab/course' => Http::response(['id' => 7, 'full_name' => 'lab/course', 'private' => false, 'default_branch' => 'main', 'html_url' => 'https://github.com/lab/course', 'permissions' => ['push' => true]])]);
    }

    private function connected(): User
    {
        $user = User::factory()->create();
        (new GitHubAccount(['user_id' => $user->id, 'github_id' => 42, 'login' => 'ada']))
            ->fillTokens('ghu_access', 'ghr_refresh', 28800, 15897600)->save();

        return $user->fresh();
    }

    private function link(User $user, Project $project)
    {
        return $this->withToken($user->createToken('t')->plainTextToken)->postJson("/api/v1/projects/{$project->slug}/github", ['repository' => 'lab/course']);
    }

    public function test_another_accounts_project_is_not_named(): void
    {
        Project::factory()->create(['slug' => 'secret-study', 'github_repo' => 'lab/course', 'github_repo_id' => 7]);
        $user = $this->connected();

        $response = $this->link($user, Project::factory()->for($user)->create())->assertUnprocessable()->assertJsonValidationErrors('repository');
        $this->assertStringNotContainsString('secret-study', $response->getContent());
    }

    public function test_a_trashed_project_still_holds_its_repository(): void
    {
        $user = $this->connected();
        $trashed = Project::factory()->for($user)->create(['slug' => 'old-study', 'github_repo' => 'lab/course', 'github_repo_id' => 7]);
        $trashed->delete();
        $project = Project::factory()->for($user)->create();

        $this->link($user, $project)->assertUnprocessable()->assertJsonValidationErrors('repository')->assertSee('old-study');
        $this->assertNull($project->fresh()->github_repo);
    }

    public function test_your_own_project_is_named(): void
    {
        $user = $this->connected();
        Project::factory()->for($user)->create(['slug' => 'first-study', 'github_repo' => 'lab/course', 'github_repo_id' => 7]);

        $this->link($user, Project::factory()->for($user)->create())->assertUnprocessable()->assertSee('first-study');
    }
}
