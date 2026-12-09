<?php

namespace Tests\Feature;

use App\Models\GitHubAccount;
use App\Models\Project;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * A public download link ends when the project turns sensitive without a
 * public repository, or gets a private repository. The download itself
 * refuses such a project too.
 */
class PublicDownloadRevocationTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'services.github.client_id' => 'Iv1.test',
            'services.github.app_slug' => 'framework-pub',
            'services.github.framework_sha' => str_repeat('a', 40),
        ]);
    }

    private function connected(): User
    {
        $user = User::factory()->create(['setup_completed_at' => now(), 'email_verified_at' => now()]);
        (new GitHubAccount(['user_id' => $user->id, 'github_id' => 42, 'login' => 'ada']))
            ->fillTokens('ghu_access', 'ghr_refresh', 28800, 15897600)->save();

        return $user->fresh();
    }

    private function sharing(User $user, array $attributes = []): Project
    {
        $project = Project::factory()->for($user)->create($attributes);
        $project->setPublicDownload(true);
        $this->assertNotNull($project->public_download_key);

        return $project;
    }

    private static function sensitive(): string
    {
        return json_encode(['layers' => [['kind' => 'project', 'key' => 'project', 'layer' => ['security' => ['sensitive' => true]]]]]);
    }

    public function test_turning_sensitive_ends_the_link(): void
    {
        $project = $this->sharing($this->connected());
        $key = $project->public_download_key;

        $project->update(['resolved' => self::sensitive()]);

        $this->assertNull($project->fresh()->public_download_key);
        $this->get("/downloads/{$key}")->assertNotFound();
    }

    public function test_turning_sensitive_keeps_the_link_of_a_public_repository(): void
    {
        $project = $this->sharing($this->connected(), ['github_repo' => 'lab/course', 'github_private' => false]);

        $project->update(['resolved' => self::sensitive()]);

        $this->assertNotNull($project->fresh()->public_download_key);
    }

    public function test_the_download_refuses_a_project_that_turned_sensitive_or_private(): void
    {
        $project = $this->sharing($this->connected());
        $key = $project->public_download_key;

        // Written around the model, as an older row or a raw update would be
        Project::whereKey($project->id)->toBase()->update(['resolved' => self::sensitive()]);
        $this->get("/downloads/{$key}")->assertNotFound();

        Project::whereKey($project->id)->toBase()->update(['resolved' => null, 'github_repo' => 'lab/course', 'github_private' => true]);
        $this->get("/downloads/{$key}")->assertNotFound();
        $this->assertSame(0, (int) $project->fresh()->public_downloads);
    }

    public function test_linking_a_private_repository_ends_the_link(): void
    {
        Http::fake(['api.github.com/repos/lab/secret' => Http::response(['id' => 9, 'full_name' => 'lab/secret', 'private' => true, 'default_branch' => 'main', 'html_url' => 'https://github.com/lab/secret', 'permissions' => ['push' => true]])]);
        $user = $this->connected();
        $project = $this->sharing($user);

        $this->withToken($user->createToken('t')->plainTextToken)->postJson("/api/v1/projects/{$project->slug}/github", ['repository' => 'lab/secret'])->assertOk();

        $this->assertNull($project->fresh()->public_download_key);
    }

    public function test_scaffolding_a_private_repository_ends_the_link(): void
    {
        Queue::fake();
        Http::fake(['api.github.com/user/installations*' => Http::response(['installations' => [
            ['id' => 2, 'account' => ['login' => 'lab', 'type' => 'Organization'], 'repository_selection' => 'all'],
        ]])]);
        $user = $this->connected();
        $viaApi = $this->sharing($user, ['language' => 'r']);
        $viaWeb = $this->sharing($user, ['language' => 'r']);

        $this->withToken($user->createToken('t')->plainTextToken)->postJson("/api/v1/projects/{$viaApi->slug}/scaffold", ['github' => ['owner' => 'lab', 'name' => 'one', 'private' => true]])->assertStatus(202);
        $this->app['auth']->forgetGuards();
        $this->actingAs($user)->post("/projects/{$viaWeb->id}/scaffold", ['github' => ['owner' => 'lab', 'name' => 'two', 'private' => true]])->assertSessionHasNoErrors();

        $this->assertNull($viaApi->fresh()->public_download_key);
        $this->assertNull($viaWeb->fresh()->public_download_key);
    }

    public function test_scaffolding_a_public_repository_keeps_the_link(): void
    {
        Queue::fake();
        Http::fake(['api.github.com/user/installations*' => Http::response(['installations' => [
            ['id' => 2, 'account' => ['login' => 'lab', 'type' => 'Organization'], 'repository_selection' => 'all'],
        ]])]);
        $user = $this->connected();
        $project = $this->sharing($user, ['language' => 'r']);

        $this->withToken($user->createToken('t')->plainTextToken)->postJson("/api/v1/projects/{$project->slug}/scaffold", ['github' => ['owner' => 'lab', 'name' => 'one', 'private' => false]])->assertStatus(202);

        $this->assertNotNull($project->fresh()->public_download_key);
    }
}
