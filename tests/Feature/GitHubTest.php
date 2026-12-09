<?php

namespace Tests\Feature;

use App\Models\Blueprint;
use App\Models\Facet;
use App\Models\GitHubAccount;
use App\Models\Project;
use App\Models\Skill;
use App\Models\User;
use App\Services\GitHub\Scaffolder;
use App\Support\Layer;
use App\Support\ProjectLayers;
use Database\Seeders\BlueprintSeeder;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use GuzzleHttp\Psr7\Response;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\Http;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\GithubProvider;
use Laravel\Socialite\Two\User as SocialiteUser;
use Mockery;
use Symfony\Component\Yaml\Yaml;
use Tests\TestCase;

class GitHubTest extends TestCase
{
    use RefreshDatabase;

    private const SHA = '28e0ca338ed329d9711fdb106348a666a68f7c6e';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'services.github.client_id' => 'Iv1.test',
            'services.github.client_secret' => 'secret',
            'services.github.app_slug' => 'framework-pub',
            'services.github.webhook_secret' => 'hook-secret',
            'services.github.framework_sha' => self::SHA,
        ]);

        $this->seed(BlueprintSeeder::class);
    }

    private function fakeSocialite(int $id, string $login, ?string $email): void
    {
        $github = (new SocialiteUser)->map(['id' => $id, 'nickname' => $login, 'name' => 'Ada Lovelace', 'email' => $email]);
        $github->setToken('ghu_access')->setRefreshToken('ghr_refresh')->setExpiresIn(28800);

        $provider = Mockery::mock(GithubProvider::class);
        $provider->shouldReceive('user')->andReturn($github);
        Socialite::shouldReceive('driver')->with('github')->andReturn($provider);
    }

    private function connected(array $attributes = []): User
    {
        $user = User::factory()->create($attributes);
        (new GitHubAccount(['user_id' => $user->id, 'github_id' => 42, 'login' => 'ada']))
            ->fillTokens('ghu_access', 'ghr_refresh', 28800, 15897600)->save();

        return $user->fresh();
    }

    private function fakeGitHub(string $ownerType = 'User'): void
    {
        Http::fake([
            'api.github.com/user/installations*' => Http::response(['installations' => [
                ['id' => 1, 'account' => ['login' => $ownerType === 'User' ? 'ada' : 'lab', 'type' => $ownerType], 'repository_selection' => 'all'],
            ]]),
            'api.github.com/user/repos' => Http::response(['id' => 900, 'full_name' => 'ada/nhanes-study', 'private' => true, 'default_branch' => 'main'], 201),
            'api.github.com/orgs/lab/repos' => Http::response(['id' => 901, 'full_name' => 'lab/nhanes-study', 'private' => true, 'default_branch' => 'main'], 201),
            'api.github.com/repos/*/contents/*' => function (HttpRequest $request) {
                return $request->method() === 'GET'
                    ? Http::response(['message' => 'Not Found'], 404)
                    : Http::response(['content' => ['sha' => 'abc']], 201);
            },
        ]);
    }

    private function loginApp(): void
    {
        config([
            'services.github_login' => ['client_id' => 'Ov23.login', 'client_secret' => 'login-secret', 'redirect' => 'http://localhost/auth/github/login/callback'],
            'framework.github_login' => true,
        ]);
    }

    private function fakeLogin(int $id, string $login, ?string $email): void
    {
        $github = (new SocialiteUser)->map(['id' => $id, 'nickname' => $login, 'name' => 'Ada Lovelace', 'email' => $email]);
        $github->setToken('gho_login');

        $provider = Mockery::mock(GithubProvider::class);
        $provider->shouldReceive('user')->andReturn($github);
        Socialite::shouldReceive('driver')->with('github-login')->andReturn($provider);
    }

    public function test_signing_in_with_github_creates_a_verified_account_without_connecting_github(): void
    {
        $this->loginApp();
        $this->fakeLogin(42, 'ada', 'Ada@Example.org');

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');

        $user = User::where('email', 'ada@example.org')->firstOrFail();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->email_verified_at);
        // The login app reads only email; repositories need the GitHub App, connected separately
        $this->assertNull($user->githubAccount);
    }

    public function test_github_sign_in_asks_the_login_app_for_email_only(): void
    {
        $this->loginApp();

        $location = $this->get('/auth/github/login?remember=1')->assertRedirect()->headers->get('Location');

        $this->assertStringContainsString('client_id=Ov23.login', $location);
        $this->assertStringContainsString('scope=user%3Aemail', $location);
        $this->assertStringContainsString(urlencode('http://localhost/auth/github/login/callback'), $location);
    }

    public function test_a_private_github_email_comes_from_the_emails_endpoint_and_creates_the_account(): void
    {
        $this->loginApp();
        // Socialite's own GitHub provider, with GitHub's answers canned: /user hides the
        // address (private), and /user/emails, which the user:email scope opens, lists
        // it as primary and verified
        $requests = [];
        $mock = new MockHandler([
            new Response(200, [], json_encode(['access_token' => 'gho_private', 'token_type' => 'bearer', 'scope' => 'user:email'])),
            new Response(200, [], json_encode(['id' => 77, 'node_id' => 'U_kgDOgrace', 'login' => 'grace', 'name' => 'Grace Hopper', 'email' => null, 'avatar_url' => null])),
            new Response(200, [], json_encode([
                ['email' => 'old@example.org', 'primary' => false, 'verified' => true],
                ['email' => 'Grace@Example.org', 'primary' => true, 'verified' => true],
            ])),
        ]);
        $stack = HandlerStack::create($mock);
        $stack->push(Middleware::history($requests));
        $provider = Socialite::driver('github-login')->stateless()->setHttpClient(new Client(['handler' => $stack]));
        Socialite::shouldReceive('driver')->with('github-login')->andReturn($provider);

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');

        $this->assertSame('https://api.github.com/user/emails', (string) $requests[2]['request']->getUri());
        $user = User::where('email', 'grace@example.org')->sole();
        $this->assertAuthenticatedAs($user);
        $this->assertNotNull($user->email_verified_at);
    }

    public function test_github_sign_in_is_off_without_the_login_app(): void
    {
        config(['framework.github_login' => false]);
        $this->get('/login')->assertInertia(fn ($page) => $page->where('githubLogin', false));
        $this->get('/auth/github/login')->assertNotFound();
        $this->get('/auth/github/login/callback?code=x&state=y')->assertNotFound();
        // The GitHub App is only for connecting, never for signing in
        $this->get('/auth/github/redirect')->assertRedirect('/login');
        $this->get('/auth/github/callback?code=x&state=y')->assertRedirect('/login');
        $this->assertGuest();
        $this->assertSame(0, User::count());
    }

    public function test_github_sign_in_matches_an_existing_account_by_email(): void
    {
        $this->loginApp();
        $user = User::factory()->create(['email' => 'ada@example.org']);
        $this->fakeLogin(42, 'ada', 'ada@example.org');

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::count());
    }

    public function test_github_sign_in_matches_a_connected_github_account_first(): void
    {
        $this->loginApp();
        $user = $this->connected(['email' => 'work@example.org']);
        $this->fakeLogin(42, 'ada', 'personal@example.org');

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');

        $this->assertAuthenticatedAs($user);
        $this->assertSame(1, User::count());
        // The GitHub App's tokens stay as they were
        $this->assertSame('ghu_access', $user->fresh()->githubAccount->access_token);
    }

    public function test_github_sign_in_verifies_only_the_email_github_reports(): void
    {
        $this->loginApp();
        // A released account: a placeholder email, its address pending
        $released = $this->connected(['email' => 'unconfirmed-1-abc@unconfirmed.invalid', 'pending_email' => 'ada@example.org', 'email_verified_at' => null]);
        $this->fakeLogin(42, 'ada', 'Ada@Example.org');

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');

        $released->refresh();
        $this->assertSame('ada@example.org', $released->email);
        $this->assertNull($released->pending_email);
        $this->assertNotNull($released->email_verified_at);
    }

    public function test_github_sign_in_leaves_another_email_unverified(): void
    {
        $this->loginApp();
        $placeholder = $this->connected(['email' => 'unconfirmed-1-abc@unconfirmed.invalid', 'pending_email' => 'taken@example.org', 'email_verified_at' => null]);
        User::factory()->create(['email' => 'taken@example.org']);
        $this->fakeLogin(42, 'ada', 'taken@example.org');

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');

        // Someone else holds the pending address, and GitHub's email isn't the account's
        $this->assertAuthenticatedAs($placeholder);
        $placeholder->refresh();
        $this->assertSame('unconfirmed-1-abc@unconfirmed.invalid', $placeholder->email);
        $this->assertNull($placeholder->email_verified_at);
        $this->assertSame('taken@example.org', $placeholder->pending_email);

        auth()->logout();
        $other = User::factory()->unverified()->create(['email' => 'other@example.org']);
        (new GitHubAccount(['user_id' => $other->id, 'github_id' => 43, 'login' => 'other']))->fillTokens('ghu_x', 'ghr_x', 28800, 15897600)->save();
        $this->fakeLogin(43, 'other', 'personal@example.org');
        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/dashboard');
        $this->assertNull($other->fresh()->email_verified_at);
    }

    public function test_github_sign_in_without_a_verified_email_is_refused(): void
    {
        $this->loginApp();
        $this->fakeLogin(42, 'ada', null);

        $this->get('/auth/github/login/callback?code=x&state=y')->assertRedirect('/login')->assertSessionHasErrors('email');
        $this->assertSame(0, User::count());
        $this->assertGuest();
    }

    public function test_connecting_github_stores_the_github_app_tokens(): void
    {
        $user = User::factory()->create();
        $this->fakeSocialite(42, 'ada', 'ada@example.org');

        $this->actingAs($user)->get('/auth/github/callback?code=x&state=y')->assertRedirect('/account/github');

        $this->assertSame('ada', $user->fresh()->githubAccount->login);
        $this->assertSame('ghu_access', $user->fresh()->githubAccount->access_token);
        $this->assertNotSame('ghu_access', GitHubAccount::query()->toBase()->value('access_token'), 'tokens are encrypted at rest');
    }

    public function test_returning_from_installing_the_app_says_it_was_installed(): void
    {
        $user = $this->connected();
        Socialite::shouldReceive('driver')->never();

        $this->actingAs($user)->get('/auth/github/callback?installation_id=123&setup_action=install')
            ->assertRedirect('/account/github')
            ->assertSessionHasNoErrors()
            ->assertSessionHas('status', 'github-installed');
    }

    public function test_a_github_account_connects_to_only_one_framework_account(): void
    {
        $this->connected(['email' => 'ada@example.org']);
        $other = User::factory()->create();
        $this->fakeSocialite(42, 'ada', 'ada@example.org');

        $this->actingAs($other)->get('/auth/github/callback?code=x&state=y')
            ->assertRedirect('/account/github')->assertSessionHasErrors('github');
        $this->assertNull($other->fresh()->githubAccount);
    }

    public function test_the_layers_envelope_matches_the_pinned_schema(): void
    {
        $user = User::factory()->create(['name' => 'Ada Lovelace', 'email' => 'ada@example.org']);
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();
        $project = $user->projects()->create([
            'name' => 'NHANES Study', 'slug' => 'nhanes-study', 'project_type' => 'project',
            'blueprint_version_id' => $blueprint->latestVersion->id,
        ]);

        $envelope = ProjectLayers::for($project);

        $this->assertSame([], Layer::envelopeProblems($envelope));
        // The structure, the packages older R clients drop, the skill sets with their R layers, Quarto and the workflow, Framework's settings, the blueprint, and the project
        $this->assertSame(['base', 'settings', 'facet', 'facet', 'facet', 'facet', 'facet', 'facet', 'facet', 'facet', 'settings', 'blueprint', 'project'], array_column($envelope['layers'], 'kind'));
        $this->assertSame([
            'framework/project', 'framework package defaults',
            'framework/framework', 'framework/framework-r',
            'framework/visualization', 'framework/visualization-r',
            'framework/writing', 'framework/writing-r',
            'framework/quarto', 'framework/workflow-quarto',
        ], array_slice(array_column($envelope['layers'], 'key'), 0, 10));
        $this->assertSame('framework/project', $envelope['source']['blueprint']['key']);
        // The sign-in email stays private: only a public email the person entered goes in
        $this->assertSame(['name' => 'Ada Lovelace', 'email' => '', 'affiliation' => ''], $envelope['author']);

        // Empty maps stay objects in the committed JSON
        $this->assertStringContainsString('"layer": {}', ProjectLayers::toJson($envelope));
    }

    public function test_sensitive_projects_leave_provenance_out(): void
    {
        $user = User::factory()->create();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project_sensitive')->firstOrFail();
        $project = $user->projects()->create([
            'name' => 'Clinic', 'slug' => 'clinic', 'project_type' => 'project_sensitive',
            'blueprint_version_id' => $blueprint->latestVersion->id,
        ]);

        $this->assertArrayNotHasKey('source', ProjectLayers::for($project));
    }

    public function test_the_envelope_check_rejects_a_secret_in_any_layer(): void
    {
        $envelope = [
            'spec_version' => 1,
            'name' => 'X',
            'layers' => [['kind' => 'project', 'layer' => ['env' => ['API_TOKEN' => 'abc123']]]],
        ];

        $this->assertNotEmpty(Layer::envelopeProblems($envelope));
    }

    public function test_creating_a_project_on_github_commits_layers_then_the_workflow(): void
    {
        $user = $this->connected();
        $this->fakeGitHub();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'github' => ['enabled' => true, 'owner' => 'ada', 'name' => 'nhanes-study', 'private' => true],
        ])->assertRedirect('/projects/nhanes-study')->assertSessionHasNoErrors();

        $project = Project::firstOrFail();
        $this->assertSame('ada/nhanes-study', $project->github_repo);
        $this->assertSame('running', $project->scaffold_status);

        $puts = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => $r->method() === 'PUT')->values();
        $this->assertCount(2, $puts);
        $this->assertStringEndsWith('/contents/.framework/layers.json', $puts[0]->url());
        $this->assertStringEndsWith('/contents/.github/workflows/framework-scaffold.yml', $puts[1]->url());

        $workflow = base64_decode($puts[1]['content']);
        $this->assertStringContainsString('frameworktools/framework@'.self::SHA, $workflow);
        $this->assertStringContainsString('project_create_from_layers(".framework/layers.json"', $workflow);

        $layers = json_decode(base64_decode($puts[0]['content']), true);
        $this->assertSame('NHANES Study', $layers['name']);

        Http::assertSent(fn ($r) => $r->url() === 'https://api.github.com/user/repos'
            && $r['private'] === true && $r['auto_init'] === true
            && $r->hasHeader('Authorization', 'Bearer ghu_access'));
    }

    public function test_stata_projects_scaffold_with_a_pinned_fw_release(): void
    {
        config(['services.github.fw_version' => 'v0.1.0', 'services.github.fw_sha256' => str_repeat('ab', 32)]);
        $user = $this->connected();
        $this->fakeGitHub();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'language' => 'stata',
            'github' => ['enabled' => true, 'owner' => 'ada', 'name' => 'nhanes-study', 'private' => true],
        ])->assertRedirect('/projects/nhanes-study')->assertSessionHasNoErrors();

        $this->assertSame('stata', Project::firstOrFail()->language);

        $puts = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => $r->method() === 'PUT')->values();
        $workflow = base64_decode($puts[1]['content']);
        $this->assertStringContainsString('FW_VERSION: "0.1.0"', $workflow);
        $this->assertStringContainsString('FW_SHA256: "'.str_repeat('ab', 32).'"', $workflow);
        $this->assertStringContainsString('fw new --from .framework/layers.json --dir . --headless', $workflow);
        $this->assertStringNotContainsString('Rscript', $workflow);

        $layers = json_decode(base64_decode($puts[0]['content']), true);
        $this->assertSame('stata', end($layers['layers'])['layer']['language']);
    }

    public function test_stata_projects_need_an_fw_release_to_scaffold_on_github(): void
    {
        config(['services.github.fw_version' => null]);
        $user = $this->connected();
        $this->fakeGitHub();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'language' => 'stata',
            'github' => ['enabled' => true, 'owner' => 'ada', 'name' => 'nhanes-study', 'private' => true],
        ])->assertSessionHasErrors('github.enabled');

        $this->assertSame(0, Project::count());
        Http::assertNothingSent();
    }

    public function test_the_r_workflow_is_unchanged_for_r_projects(): void
    {
        $this->assertStringContainsString('frameworktools/framework@'.self::SHA, Scaffolder::workflow('r'));
        $this->assertNull(Scaffolder::unavailableFor('r'));
    }

    public function test_python_projects_scaffold_with_a_pinned_framework_py_commit(): void
    {
        $sha = str_repeat('c', 40);
        config(['services.github.framework_py_sha' => $sha]);
        $user = $this->connected();
        $this->fakeGitHub();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'language' => 'python',
            'github' => ['enabled' => true, 'owner' => 'ada', 'name' => 'nhanes-study', 'private' => true],
        ])->assertRedirect('/projects/nhanes-study')->assertSessionHasNoErrors();

        $puts = collect(Http::recorded())->map(fn ($pair) => $pair[0])->filter(fn ($r) => $r->method() === 'PUT')->values();
        $workflow = base64_decode($puts[1]['content']);
        $this->assertStringContainsString("framework-py @ git+https://github.com/frameworktools/framework-py@{$sha}", $workflow);
        $this->assertStringContainsString('python -m framework create --from-layers .framework/layers.json --path .', $workflow);
        $this->assertStringNotContainsString('Rscript', $workflow);
        $this->assertStringNotContainsString('{{', $workflow);

        $layers = json_decode(base64_decode($puts[0]['content']), true);
        $this->assertSame('python', end($layers['layers'])['layer']['language']);
    }

    public function test_python_projects_need_a_framework_py_commit_to_scaffold_on_github(): void
    {
        config(['services.github.framework_py_sha' => 'main']);
        $user = $this->connected();
        $this->fakeGitHub();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'language' => 'python',
            'github' => ['enabled' => true, 'owner' => 'ada', 'name' => 'nhanes-study', 'private' => true],
        ])->assertSessionHasErrors('github.enabled');

        $this->assertSame(0, Project::count());
    }

    public function test_organization_repositories_go_to_the_org_endpoint(): void
    {
        $user = $this->connected();
        $this->fakeGitHub('Organization');
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'github' => ['enabled' => true, 'owner' => 'lab', 'name' => 'nhanes-study', 'private' => true],
        ])->assertSessionHasNoErrors();

        $this->assertSame('lab/nhanes-study', Project::firstOrFail()->github_repo);
    }

    public function test_sensitive_projects_cannot_get_public_repositories(): void
    {
        $user = $this->connected();
        $this->fakeGitHub();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project_sensitive')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'Clinic',
            'blueprint_id' => $blueprint->id,
            'github' => ['enabled' => true, 'owner' => 'ada', 'name' => 'clinic', 'private' => false],
        ])->assertSessionHasErrors('github.private');

        $this->assertSame(0, Project::count());
        Http::assertNotSent(fn ($r) => str_ends_with($r->url(), '/user/repos'));
    }

    public function test_owners_must_have_the_app_installed(): void
    {
        $user = $this->connected();
        $this->fakeGitHub();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'github' => ['enabled' => true, 'owner' => 'someone-else', 'name' => 'x', 'private' => true],
        ])->assertSessionHasErrors(['github.owner' => 'The Framework app is not installed on someone-else. Install it there first: https://github.com/apps/framework-pub/installations/select_target']);
    }

    public function test_github_scaffolding_is_off_without_a_pinned_framework_commit(): void
    {
        config(['services.github.framework_sha' => null]);
        $user = $this->connected();
        $blueprint = Blueprint::whereNull('user_id')->where('key', 'project')->firstOrFail();

        $this->assertFalse(Scaffolder::enabled());
        $this->actingAs($user)->post('/projects', [
            'name' => 'NHANES Study',
            'blueprint_id' => $blueprint->id,
            'github' => ['enabled' => true, 'owner' => 'ada', 'name' => 'x', 'private' => true],
        ])->assertSessionHasErrors('github.enabled');
    }

    public function test_the_webhook_records_success_and_removes_the_workflow(): void
    {
        $user = $this->connected();
        $project = $user->projects()->create([
            'name' => 'S', 'slug' => 's', 'github_repo' => 'ada/s', 'github_repo_id' => 900, 'scaffold_status' => 'running',
        ]);

        Http::fake([
            'api.github.com/repos/ada/s/contents/*' => function (HttpRequest $request) {
                return $request->method() === 'GET'
                    ? Http::response(['type' => 'file', 'sha' => 'wf-sha', 'size' => 10, 'content' => ''])
                    : Http::response([], 200);
            },
        ]);

        $payload = json_encode([
            'action' => 'completed',
            'workflow_run' => ['path' => Scaffolder::WORKFLOW_PATH, 'conclusion' => 'success', 'html_url' => 'https://github.com/ada/s/actions/runs/1'],
            'repository' => ['id' => 900],
        ]);

        // Unsigned deliveries are rejected
        $this->call('POST', '/api/github/webhook', [], [], [], ['HTTP_X_GITHUB_EVENT' => 'workflow_run', 'CONTENT_TYPE' => 'application/json'], $payload)
            ->assertUnauthorized();

        $this->call('POST', '/api/github/webhook', [], [], [], [
            'HTTP_X_GITHUB_EVENT' => 'workflow_run',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'hook-secret'),
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertNoContent();

        $project->refresh();
        $this->assertSame('done', $project->scaffold_status);
        $this->assertSame('https://github.com/ada/s/actions/runs/1', $project->scaffold_run_url);
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/contents/.github/workflows/framework-scaffold.yml') && $r['sha'] === 'wf-sha');
    }

    public function test_a_successful_scaffold_leaves_one_commit_above_the_initial_one(): void
    {
        $user = $this->connected();
        $project = $user->projects()->create([
            'name' => 'S', 'slug' => 's', 'github_repo' => 'ada/s', 'github_repo_id' => 900, 'scaffold_status' => 'running',
        ]);
        $commits = [
            'c4' => ['message' => "Scaffold with Framework\n", 'parents' => ['c3']],
            'c3' => ['message' => 'Add Framework scaffold workflow', 'parents' => ['c2']],
            'c2' => ['message' => 'Add Framework project layers', 'parents' => ['c1']],
            'c1' => ['message' => 'Initial commit', 'parents' => []],
        ];
        $person = ['name' => 'Framework Cloud', 'email' => 'bot@example.com', 'date' => '2026-11-20T12:00:00Z'];
        Http::fake([
            'api.github.com/repos/ada/s' => Http::response(['default_branch' => 'main']),
            'api.github.com/repos/ada/s/git/ref/heads/main' => Http::response(['object' => ['sha' => 'c4']]),
            'api.github.com/repos/ada/s/git/commits/*' => fn (HttpRequest $r) => Http::response([
                'sha' => $sha = basename($r->url()), 'message' => $commits[$sha]['message'], 'tree' => ['sha' => "tree-{$sha}"],
                'parents' => array_map(fn ($p) => ['sha' => $p], $commits[$sha]['parents']), 'author' => $person, 'committer' => $person,
            ]),
            'api.github.com/repos/ada/s/git/trees' => Http::response(['sha' => 'tree-new'], 201),
            'api.github.com/repos/ada/s/git/commits' => Http::response(['sha' => 'c5'], 201),
            'api.github.com/repos/ada/s/git/refs/heads/main' => Http::response(['object' => ['sha' => 'c5']]),
        ]);

        app(Scaffolder::class)->finish($project, 'success', 'https://github.com/ada/s/actions/runs/1');

        Http::assertSent(fn ($r) => str_ends_with($r->url(), '/git/trees') && $r['base_tree'] === 'tree-c4'
            && $r['tree'] === [['path' => Scaffolder::WORKFLOW_PATH, 'mode' => '100644', 'type' => 'blob', 'sha' => null]]);
        Http::assertSent(fn ($r) => $r->method() === 'POST' && str_ends_with($r->url(), '/git/commits')
            && $r['parents'] === ['c1'] && $r['tree'] === 'tree-new' && $r['message'] === 'Scaffold with Framework' && $r['author'] === $person);
        Http::assertSent(fn ($r) => $r->method() === 'PATCH' && $r['sha'] === 'c5' && $r['force'] === true);
        Http::assertNotSent(fn ($r) => $r->method() === 'DELETE');
        $this->assertSame('done', $project->fresh()->scaffold_status);
    }

    public function test_a_scaffold_with_a_commit_on_top_keeps_its_history(): void
    {
        $user = $this->connected();
        $project = $user->projects()->create([
            'name' => 'S', 'slug' => 's', 'github_repo' => 'ada/s', 'github_repo_id' => 900, 'scaffold_status' => 'running',
        ]);
        Http::fake([
            'api.github.com/repos/ada/s' => Http::response(['default_branch' => 'main']),
            'api.github.com/repos/ada/s/git/ref/heads/main' => Http::response(['object' => ['sha' => 'c5']]),
            'api.github.com/repos/ada/s/git/commits/c5' => Http::response(['sha' => 'c5', 'message' => 'Add analysis', 'parents' => [['sha' => 'c4']]]),
            'api.github.com/repos/ada/s/contents/*' => fn (HttpRequest $r) => $r->method() === 'GET'
                ? Http::response(['type' => 'file', 'sha' => 'wf-sha', 'size' => 10, 'content' => ''])
                : Http::response([], 200),
        ]);

        app(Scaffolder::class)->finish($project, 'success', 'https://github.com/ada/s/actions/runs/1');

        Http::assertNotSent(fn ($r) => $r->method() === 'PATCH');
        Http::assertSent(fn ($r) => $r->method() === 'DELETE' && str_ends_with($r->url(), '/contents/'.Scaffolder::WORKFLOW_PATH));
    }

    public function test_revoking_the_app_forgets_the_tokens(): void
    {
        $user = $this->connected();
        $payload = json_encode(['action' => 'revoked', 'sender' => ['id' => 42]]);

        $this->call('POST', '/api/github/webhook', [], [], [], [
            'HTTP_X_GITHUB_EVENT' => 'github_app_authorization',
            'HTTP_X_HUB_SIGNATURE_256' => 'sha256='.hash_hmac('sha256', $payload, 'hook-secret'),
            'CONTENT_TYPE' => 'application/json',
        ], $payload)->assertNoContent();

        $this->assertNull($user->fresh()->githubAccount);
    }

    public function test_expired_tokens_are_refreshed_before_use(): void
    {
        $user = $this->connected();
        $user->githubAccount->update(['token_expires_at' => now()->subMinute()]);

        Http::fake([
            'github.com/login/oauth/access_token' => Http::response([
                'access_token' => 'ghu_new', 'refresh_token' => 'ghr_new', 'expires_in' => 28800, 'refresh_token_expires_in' => 15897600,
            ]),
            'api.github.com/user/installations*' => Http::response(['installations' => []]),
        ]);

        $this->actingAs($user)->get('/account/github')->assertOk();

        $this->assertSame('ghu_new', $user->githubAccount->fresh()->access_token);
        Http::assertSent(fn ($r) => str_contains($r->url(), '/user/installations') && $r->hasHeader('Authorization', 'Bearer ghu_new'));
    }

    public function test_a_public_skill_folder_imports_without_a_connection(): void
    {
        $user = User::factory()->create();
        $skill = "---\nname: tidy-tables\ndescription: Use when cleaning tables\n---\n\n# Tidy tables\n";

        Http::fake([
            'api.github.com/repos/someone/skills/contents/skills/tidy-tables/SKILL.md*' => Http::response(['type' => 'file', 'sha' => 's', 'size' => strlen($skill), 'content' => base64_encode($skill)]),
            'api.github.com/repos/someone/skills/contents/skills/tidy-tables/notes.md*' => Http::response(['type' => 'file', 'sha' => 'n', 'size' => 5, 'content' => base64_encode('notes')]),
            'api.github.com/repos/someone/skills/contents/skills/tidy-tables/logo.png*' => Http::response(['type' => 'file', 'sha' => 'p', 'size' => 4, 'content' => base64_encode("\x89PNG\xff")]),
            'api.github.com/repos/someone/skills/contents/skills/tidy-tables*' => Http::response([
                ['name' => 'SKILL.md', 'path' => 'skills/tidy-tables/SKILL.md', 'type' => 'file', 'size' => strlen($skill)],
                ['name' => 'notes.md', 'path' => 'skills/tidy-tables/notes.md', 'type' => 'file', 'size' => 5],
                ['name' => 'logo.png', 'path' => 'skills/tidy-tables/logo.png', 'type' => 'file', 'size' => 4],
            ]),
        ]);

        $url = 'https://github.com/someone/skills/tree/main/skills/tidy-tables';
        $this->actingAs($user)->post('/skills/import', ['url' => $url])->assertSessionHasNoErrors()->assertRedirect();

        $imported = $user->hasMany(Skill::class)->firstOrFail();
        $this->assertSame('tidy-tables', $imported->key);
        $this->assertSame('private', $imported->visibility);
        $this->assertSame($url, $imported->source_url);
        $this->assertSame(['notes.md' => 'notes'], $imported->latestVersion->files);
        $this->assertStringContainsString('skipped logo.png', $imported->latestVersion->notes);
        Http::assertSent(fn ($r) => str_contains($r->url(), 'ref=main') && ! $r->hasHeader('Authorization'));
    }

    public function test_an_imported_facet_goes_through_layer_validation(): void
    {
        $user = User::factory()->create();
        $bad = "framework_facet: 1\nname: Leaky\nlayer:\n  env:\n    API_TOKEN: abc123\n";
        $good = "framework_facet: 1\nname: Lab folders\ncategory: data\nlayer:\n  extra_directories:\n    lab:\n      path: lab\n";

        Http::fake([
            'api.github.com/repos/lab/library/contents/facets/leaky.facet.yml*' => Http::response(['type' => 'file', 'sha' => 'a', 'size' => 1, 'content' => base64_encode($bad)]),
            'api.github.com/repos/lab/library/contents/facets/lab.facet.yml*' => Http::response(['type' => 'file', 'sha' => 'b', 'size' => 1, 'content' => base64_encode($good)]),
        ]);

        $this->actingAs($user)->post('/facets/import', ['url' => 'https://github.com/lab/library/blob/main/facets/leaky.facet.yml'])
            ->assertSessionHasErrors('url');

        $this->actingAs($user)->post('/facets/import', ['url' => 'https://github.com/lab/library/blob/main/facets/lab.facet.yml'])
            ->assertSessionHasNoErrors();

        $facet = Facet::where('user_id', $user->id)->firstOrFail();
        $this->assertSame('Lab folders', $facet->name);
        $this->assertSame('package_set', $facet->kind);
        $this->assertSame(['lab' => ['path' => 'lab']], $facet->latestVersion->layer['extra_directories']);
    }

    public function test_publishing_a_facet_writes_a_facet_file_that_imports_back(): void
    {
        $user = $this->connected();
        $facet = Facet::whereNull('user_id')->where('key', 'renv')->firstOrFail();
        $written = null;

        Http::fake([
            'api.github.com/repos/ada/library/contents/*' => function (HttpRequest $request) use (&$written) {
                if ($request->method() === 'PUT') {
                    $written = base64_decode($request['content']);

                    return Http::response(['content' => ['sha' => 'x']], 201);
                }

                return Http::response(['message' => 'Not Found'], 404);
            },
        ]);

        $this->actingAs($user)->post("/facets/{$facet->id}/publish", ['repo' => 'ada/library'])
            ->assertSessionHasNoErrors()->assertSessionHas('url', 'https://github.com/ada/library/blob/HEAD/facets/renv.facet.yml');

        $this->assertStringContainsString('framework_facet: 1', $written);
        $this->assertSame(['packages' => ['use_renv' => true]], Yaml::parse($written)['layer']);
    }

    public function test_publishing_requires_a_github_connection(): void
    {
        $user = User::factory()->create();
        $skill = Skill::whereNull('user_id')->firstOrFail();

        $this->actingAs($user)->post("/skills/{$skill->id}/publish", ['repo' => 'ada/library'])->assertSessionHasErrors('github');
    }
}
