<?php

use App\Http\Controllers\Admin\SetupController;
use App\Http\Controllers\Admin\UsersController;
use App\Http\Controllers\Api\EmbedController;
use App\Http\Controllers\App\AgentsController;
use App\Http\Controllers\App\BlueprintsController;
use App\Http\Controllers\App\CollectionsController;
use App\Http\Controllers\App\DeviceController;
use App\Http\Controllers\App\DocumentsController;
use App\Http\Controllers\App\FacetsController;
use App\Http\Controllers\App\GitHubLibraryController;
use App\Http\Controllers\App\ProjectsController;
use App\Http\Controllers\App\ReportsController;
use App\Http\Controllers\App\ShareController;
use App\Http\Controllers\App\SkillsController;
use App\Http\Controllers\App\SkillTagsController;
use App\Http\Controllers\App\TokensController;
use App\Http\Controllers\App\TrashController;
use App\Http\Controllers\App\UiPreferencesController;
use App\Http\Controllers\App\WelcomeController;
use App\Http\Controllers\Auth\PasskeyPromptController;
use App\Http\Controllers\CollectionViewController;
use App\Http\Controllers\DocsController;
use App\Http\Controllers\DocumentViewController;
use App\Http\Controllers\GoController;
use App\Http\Controllers\GuideController;
use App\Http\Controllers\HomeController;
use App\Http\Controllers\PublicBlueprintController;
use App\Http\Controllers\PublicPieceController;
use App\Http\Controllers\PublicProjectDownloadController;
use App\Http\Controllers\PublicSkillController;
use App\Http\Controllers\ReportViewController;
use App\Http\Controllers\Settings\AccountController;
use App\Http\Controllers\Settings\AuthorController;
use App\Http\Controllers\Settings\DefaultBlueprintController;
use App\Http\Controllers\Settings\DefaultsController;
use App\Http\Controllers\Settings\GitHubController;
use App\Http\Controllers\Settings\PackageSearchController;
use App\Http\Controllers\Settings\PasskeysController;
use App\Http\Controllers\SitemapController;
use App\Http\Middleware\EnsureAgentsEnabled;
use App\Models\Document;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Inertia\Inertia;

// r., py., cli., and stata.framework.pub: the docs sites, domain-routed on the same app.
// Domain groups must precede host-less routes: a host-less route matches any host.
foreach (array_unique(array_filter(config('framework.docs_hosts', []))) as $docsProduct => $docsHost) {
    Route::domain($docsHost)->name("docs.{$docsProduct}.")->group(function () use ($docsProduct) {
        Route::get('/', [DocsController::class, 'home'])->defaults('product', $docsProduct)->name('home');
        Route::get('/guides/{id}', [DocsController::class, 'guide'])->defaults('product', $docsProduct)->name('guide');
        Route::get('/reference', [DocsController::class, 'reference'])->defaults('product', $docsProduct)->name('reference');
        Route::get('/reference/{id}', [DocsController::class, 'entry'])->defaults('product', $docsProduct)->name('entry');
        Route::get('/search', [DocsController::class, 'search'])->defaults('product', $docsProduct)->name('search');
        Route::get('/search.json', [DocsController::class, 'searchIndex'])->defaults('product', $docsProduct)->name('search-index');
        Route::get('/sitemap.xml', [SitemapController::class, 'docs'])->defaults('product', $docsProduct)->name('sitemap');
        Route::get('/images/{path}', [DocsController::class, 'image'])->defaults('product', $docsProduct)
            ->where('path', '[A-Za-z0-9_./-]+')->name('image');
    });
}

// Embed discovery for other sites. Without the web group, so it sets no cookies.
Route::get('/.well-known/framework.json', [EmbedController::class, 'discovery'])
    ->withoutMiddleware('web')->middleware('throttle:embed')->name('embed.discovery');

// robots.txt names each host's own sitemap. Without the web group, so they set no cookies.
Route::get('/robots.txt', [SitemapController::class, 'robots'])->withoutMiddleware('web')->name('robots');
Route::get('/sitemap.xml', [SitemapController::class, 'index'])->withoutMiddleware('web')->name('sitemap');

Route::get('/', HomeController::class)->name('home');

Route::view('self-hosting', 'self-hosting')->name('self-hosting');

// The approval page for a computer's sign-in request. Signed-out visitors see
// the request and a way to sign in or create an account; approving needs an
// account (routes in the auth group).
Route::get('device', [DeviceController::class, 'show'])->middleware('throttle:30,1')->name('device');

// Framework Cloud guide, rendered from docs/guide
Route::get('docs/search.json', [GuideController::class, 'searchIndex'])->name('guide.search-index');
Route::get('docs/{page?}', [GuideController::class, 'show'])
    ->where('page', '[a-z0-9-]+')
    ->name('guide');

// Public profiles: /@{handle} (opt-in; 404 unless profile_public with a handle)
Route::get('/@{handle}', function (string $handle) {
    $user = User::where('handle', $handle)->where('profile_public', true)->firstOrFail();

    $affiliation = Arr::get(
        $user->globalSettings()->document, 'author.affiliation', '',
    );

    // Public work only: public artifacts without a password, newest first
    $artifacts = Document::whereHas('project', fn ($q) => $q->where('user_id', $user->id))
        ->where('visibility', 'public')->whereNull('password_hash')->whereNull('merged_into_id')
        ->where(fn ($q) => $q->whereNull('driver')->orWhere('driver', 'cloud'))
        ->with('project.user')->latest('updated_at')->limit(50)->get();

    return view('profile', ['user' => $user, 'affiliation' => $affiliation, 'artifacts' => $artifacts]);
})->where('handle', '[a-z0-9][a-z0-9-]*')->name('profile');

Route::view('terms', 'legal.terms')->name('terms');
Route::view('privacy', 'legal.privacy')->name('privacy');

// Published documents. Private links use the key; versions are kept until
// their owner deletes them.
// A public or unlisted blueprint's page
Route::get('b/{key}', PublicBlueprintController::class)->where('key', '[A-Za-z0-9]{16}')->middleware('throttle:60,1')->name('blueprints.public');
// A public or unlisted skill's page, and a structure's, package set's, or skill set's
Route::get('s/{key}', PublicSkillController::class)->where('key', '[A-Za-z0-9]{16}')->middleware('throttle:60,1')->name('skills.public');
Route::get('p/{key}', PublicPieceController::class)->where('key', '[A-Za-z0-9]{16}')->middleware('throttle:60,1')->name('pieces.public');
// Short links for slides and projectors: framework.pub/go/{code}
Route::get('go', [GoController::class, 'index'])->middleware('throttle:60,1')->name('go');
Route::get('go/{code}/qr.{format}', [GoController::class, 'qr'])->where('code', '[A-Za-z0-9-]{1,80}')->whereIn('format', ['svg', 'png'])->middleware('throttle:120,1')->name('go.qr');
Route::get('qr', [GoController::class, 'qrFor'])->middleware(['signed', 'throttle:120,1'])->name('share.qr');
Route::get('go/{code}', [GoController::class, 'show'])->where('code', '[A-Za-z0-9 -]{1,80}')->middleware('throttle:60,1')->name('go.show');
Route::get('d/{key}', [DocumentViewController::class, 'show'])->name('documents.show');
Route::post('d/{key}/unlock', [DocumentViewController::class, 'unlock'])->middleware('throttle:10,1')->name('documents.unlock');
Route::get('d/{key}/download', [DocumentViewController::class, 'download'])->name('documents.download');
// A project's public download link, for students and others without an account
Route::get('downloads/{key}', PublicProjectDownloadController::class)
    ->where('key', '[A-Za-z0-9]{32}')->middleware('throttle:60,1')->name('projects.public-download');
Route::get('d/{key}/raw', [DocumentViewController::class, 'raw'])->name('documents.raw');
Route::get('d/{key}/versions/{number}', [DocumentViewController::class, 'showVersion'])
    ->whereNumber('number')->name('documents.version');
Route::get('d/{key}/versions/{number}/raw', [DocumentViewController::class, 'versionRaw'])
    ->whereNumber('number')->name('documents.version.raw');
Route::get('d/{key}/versions/{number}/download', [DocumentViewController::class, 'versionDownload'])
    ->whereNumber('number')->name('documents.version.download');
// The picture link previews show, before the asset route below claims the path
Route::get('d/{key}/versions/{number}/share.png', [DocumentViewController::class, 'shareImage'])
    ->whereNumber('number')->middleware('throttle:120,1')->name('documents.share-image');
Route::get('d/{key}/content/{number}/{access}/{path?}', [DocumentViewController::class, 'content'])
    ->whereNumber('number')->where('path', '.*')->name('documents.content');
Route::get('d/{key}/figure/{number}/{access}/{theme}.svg', [DocumentViewController::class, 'figure'])
    ->whereNumber('number')->whereIn('theme', ['light', 'dark'])->name('documents.figure');
Route::get('d/{key}/chart/{number}/{access}', [DocumentViewController::class, 'chart'])
    ->whereNumber('number')->name('documents.chart');
Route::get('d/{key}/versions/{number}/{path}', [DocumentViewController::class, 'versionAsset'])
    ->whereNumber('number')->where('path', '.*')->name('documents.version.asset');
Route::get('d/{key}/{path}', [DocumentViewController::class, 'asset'])
    ->where('path', '.*')->name('documents.asset');

Route::get('c/{key}', [CollectionViewController::class, 'show'])->name('collections.show');
Route::post('c/{key}/unlock', [CollectionViewController::class, 'unlock'])->middleware('throttle:10,1')->name('collections.unlock');
Route::get('r/{key}', [ReportViewController::class, 'show'])->name('reports.show');
Route::get('r/{key}/versions/{number}', [ReportViewController::class, 'showVersion'])->whereNumber('number')->name('reports.version');
Route::post('r/{key}/unlock', [ReportViewController::class, 'unlock'])->middleware('throttle:10,1')->name('reports.unlock');

// Readable links for public documents: /@{handle}/{project}/{slug}
Route::get('/@{handle}/{project}/{slug}', [DocumentViewController::class, 'readable'])
    ->where(['handle' => '[a-z0-9][a-z0-9-]*', 'project' => '[A-Za-z0-9_-]+', 'slug' => '[A-Za-z0-9_-]+'])
    ->name('documents.readable');
Route::get('/@{handle}/{project}/{slug}/versions/{number}', [DocumentViewController::class, 'readableVersion'])
    ->where(['handle' => '[a-z0-9][a-z0-9-]*', 'project' => '[A-Za-z0-9_-]+', 'slug' => '[A-Za-z0-9_-]+'])
    ->whereNumber('number')->name('documents.readable.version');

// The app (Inertia + Vue)
Route::middleware(['auth', 'verified'])->group(function () {
    Route::get('dashboard', [ProjectsController::class, 'dashboard'])->name('dashboard');

    Route::get('welcome', [WelcomeController::class, 'show'])->name('welcome');
    Route::post('welcome', [WelcomeController::class, 'store']);
    Route::get('welcome/blueprint', [WelcomeController::class, 'blueprint'])->name('welcome.blueprint');
    Route::patch('welcome/progress', [WelcomeController::class, 'progress']);
    Route::post('welcome/complete', [WelcomeController::class, 'complete']);
    Route::get('welcome/ready', [WelcomeController::class, 'ready'])->name('welcome.ready');
    Route::post('welcome/skip', [WelcomeController::class, 'skip'])->name('welcome.skip');
    Route::get('projects', [ProjectsController::class, 'index'])->name('projects');
    Route::get('published', [DocumentsController::class, 'index'])->name('published');
    Route::get('artifacts/{document}', [DocumentsController::class, 'show'])->whereNumber('document')->name('artifacts.show');
    Route::post('artifacts/{document}/projects', [DocumentsController::class, 'link'])->whereNumber('document');
    Route::delete('artifacts/{document}/projects/{project}', [DocumentsController::class, 'unlink'])->whereNumber(['document', 'project']);
    Route::delete('published/{document}', [DocumentsController::class, 'destroy']);
    Route::patch('published/{document}', [DocumentsController::class, 'update']);
    Route::post('published/{document}/merge', [DocumentsController::class, 'merge']);
    Route::post('published/{document}/flatten', [DocumentsController::class, 'flatten']);
    Route::delete('published/{document}/versions/{number}', [DocumentsController::class, 'destroyVersion'])->whereNumber('number');
    Route::post('projects/{project}/artifacts', [DocumentsController::class, 'store'])->whereNumber('project')->middleware('throttle:20,1');
    Route::get('collections', [CollectionsController::class, 'index'])->name('collections.all');
    Route::get('reports', [ReportsController::class, 'index'])->name('reports.all');
    Route::get('projects/{project}/collections', [CollectionsController::class, 'index'])->whereNumber('project')->name('collections.index');
    // The same lists at the project's slug, as its other tabs use
    Route::get('projects/{slug}/collections', [CollectionsController::class, 'indexForSlug'])->where('slug', '[A-Za-z0-9_-]*[A-Za-z_-][A-Za-z0-9_-]*');
    Route::get('projects/{slug}/reports', [ReportsController::class, 'indexForSlug'])->where('slug', '[A-Za-z0-9_-]*[A-Za-z_-][A-Za-z0-9_-]*');
    Route::post('projects/{project}/collections', [CollectionsController::class, 'store'])->whereNumber('project')->name('collections.store');
    Route::post('collections', [CollectionsController::class, 'store'])->name('collections.store.unfiled');
    Route::get('collections/{collection}/edit', [CollectionsController::class, 'edit'])->name('collections.edit');
    Route::patch('collections/{collection}', [CollectionsController::class, 'update'])->name('collections.update');
    Route::delete('collections/{collection}', [CollectionsController::class, 'destroy'])->name('collections.destroy');
    Route::post('collections/{collection}/items', [CollectionsController::class, 'storeItem'])->name('collections.items.store');
    Route::patch('collections/{collection}/items/{item}', [CollectionsController::class, 'updateItem'])->name('collections.items.update');
    Route::delete('collections/{collection}/items/{item}', [CollectionsController::class, 'destroyItem'])->name('collections.items.destroy');
    Route::put('collections/{collection}/order', [CollectionsController::class, 'reorder'])->name('collections.order');
    Route::get('projects/{project}/reports', [ReportsController::class, 'index'])->whereNumber('project')->name('reports.index');
    Route::post('projects/{project}/reports', [ReportsController::class, 'store'])->whereNumber('project')->name('reports.store');
    Route::post('reports', [ReportsController::class, 'store'])->name('reports.store.unfiled');
    Route::get('reports/{report}/edit', [ReportsController::class, 'edit'])->name('reports.edit');
    Route::get('reports/{report}/preview', [ReportViewController::class, 'preview'])->name('reports.preview');
    Route::patch('reports/{report}', [ReportsController::class, 'update'])->name('reports.update');
    Route::post('reports/{report}/publish', [ReportsController::class, 'publish'])->name('reports.publish');
    Route::delete('reports/{report}', [ReportsController::class, 'destroy'])->name('reports.destroy');
    Route::get('projects/create', [ProjectsController::class, 'create'])->name('projects.create');
    Route::post('projects', [ProjectsController::class, 'store']);
    Route::post('projects/preview', [ProjectsController::class, 'preview'])->name('projects.preview');
    Route::get('projects/{slug}/edit', [ProjectsController::class, 'edit'])->where('slug', '[A-Za-z0-9_-]+')->name('projects.edit');
    Route::put('projects/{project}', [ProjectsController::class, 'update'])->whereNumber('project');
    Route::get('projects/{slug}', [ProjectsController::class, 'show'])->where('slug', '[A-Za-z0-9_-]+')->name('projects.show');
    Route::get('projects/{slug}/{section}', [ProjectsController::class, 'show'])->where('slug', '[A-Za-z0-9_-]+')
        ->whereIn('section', array_slice(ProjectsController::SECTIONS, 1))->name('projects.section');
    Route::get('projects/{project}/download', [ProjectsController::class, 'download'])->whereNumber('project')->middleware('throttle:10,1')->name('projects.download');
    Route::post('projects/{project}/token', [ProjectsController::class, 'issueToken']);
    // Collapsed sections, remembered on the account
    Route::post('preferences/ui', UiPreferencesController::class)->middleware('throttle:60,1');
    Route::delete('projects/{project}/tokens/{token}', [ProjectsController::class, 'revokeToken']);
    Route::delete('projects/{project}', [ProjectsController::class, 'destroy']);
    Route::put('projects/{project}/status', [ProjectsController::class, 'setStatus'])->whereNumber('project');
    // A thing's short link and QR code, for the share dialog in lists
    Route::get('share/{type}/{id}', ShareController::class)->whereIn('type', ['artifact', 'report', 'collection', 'blueprint', 'skill', 'piece', 'project'])->whereNumber('id');
    Route::post('share/{type}/{id}', [ShareController::class, 'open'])->whereIn('type', ['artifact', 'report', 'collection', 'blueprint', 'skill', 'piece', 'project'])->whereNumber('id')->middleware('throttle:30,1');
    Route::put('projects/{project}/public-download', [ProjectsController::class, 'setPublicDownload'])->whereNumber('project');
    Route::post('projects/{project}/scaffold', [ProjectsController::class, 'scaffold'])->whereNumber('project')->middleware('throttle:10,1');
    Route::post('projects/{project}/github/update', [ProjectsController::class, 'updateGitHub'])->whereNumber('project')->middleware('throttle:10,1');
    Route::post('projects/{project}/scaffold/refresh', [ProjectsController::class, 'refreshScaffold']);
    Route::post('projects/{project}/scaffold/retry', [ProjectsController::class, 'retryScaffold']);
    Route::post('projects/{project}/pages', [ProjectsController::class, 'enablePages'])->middleware('throttle:10,1');
    Route::delete('projects/{project}/pages', [ProjectsController::class, 'disablePages'])->middleware('throttle:10,1');

    // Blueprints stack a project structure with tools, package sets, and skill sets
    foreach (FacetsController::PATHS as $kind => $path) {
        Route::get($path, [FacetsController::class, 'index'])->defaults('kind', $kind)->name("{$path}.index");
        Route::get("{$path}/create", [FacetsController::class, 'create'])->defaults('kind', $kind)->name("{$path}.create");
        Route::post($path, [FacetsController::class, 'store'])->defaults('kind', $kind)->name("{$path}.store");
        Route::get("{$path}/{facet}/edit", [FacetsController::class, 'edit'])->defaults('kind', $kind)->name("{$path}.edit");
        Route::put("{$path}/{facet}", [FacetsController::class, 'update'])->defaults('kind', $kind)->name("{$path}.update");
        Route::delete("{$path}/{facet}", [FacetsController::class, 'destroy'])->defaults('kind', $kind)->name("{$path}.destroy");
        Route::post("{$path}/{facet}/fork", [FacetsController::class, 'fork'])->defaults('kind', $kind)->name("{$path}.fork");
    }
    Route::redirect('facets', 'structures');

    foreach ([
        'blueprints' => BlueprintsController::class,
        'skills' => SkillsController::class,
    ] as $name => $controller) {
        Route::post("{$name}/{".str($name)->singular().'}/fork', [$controller, 'fork'])->name("{$name}.fork");
    }
    Route::post('skills/import', [GitHubLibraryController::class, 'importSkill'])->middleware('throttle:20,1');
    Route::post('facets/import', [GitHubLibraryController::class, 'importFacet'])->middleware('throttle:20,1');
    Route::post('skills/{skill}/publish', [GitHubLibraryController::class, 'publishSkill'])->middleware('throttle:20,1');
    Route::post('facets/{facet}/publish', [GitHubLibraryController::class, 'publishFacet'])->middleware('throttle:20,1');
    Route::post('blueprints/preview', [BlueprintsController::class, 'preview'])->name('blueprints.preview');
    Route::post('blueprints/{blueprint}/preview', [BlueprintsController::class, 'previewBlueprint'])->middleware('throttle:120,1')->name('blueprints.preview-one');
    Route::post('blueprints/{blueprint}/default', [BlueprintsController::class, 'makeDefault'])->name('blueprints.default');
    Route::resource('blueprints', BlueprintsController::class);
    Route::post('skills/{skill}/restore', [SkillsController::class, 'restore']);
    Route::resource('skills', SkillsController::class);

    // Deleted projects, reports, and skills, until restored
    Route::get('trash', [TrashController::class, 'index'])->name('trash');
    Route::post('trash/{type}/{id}/restore', [TrashController::class, 'restore'])->whereIn('type', ['project', 'artifact', 'version', 'report', 'skill'])->whereNumber('id');
    Route::delete('trash/{type}/{id}', [TrashController::class, 'destroy'])->whereIn('type', ['artifact', 'version'])->whereNumber('id');

    Route::get('tokens', [TokensController::class, 'index'])->name('tokens');
    Route::post('tokens', [TokensController::class, 'store']);
    Route::delete('tokens/{tokenId}', [TokensController::class, 'destroy']);

    // AI agents connected over MCP; the server and its OAuth sign-in are in routes/ai.php
    Route::middleware(EnsureAgentsEnabled::class)->group(function () {
        Route::get('agents', [AgentsController::class, 'index'])->name('agents');
        Route::get('agents/connections', [AgentsController::class, 'connections'])->name('agents.connections');
        Route::get('agents/permissions', [AgentsController::class, 'permissions'])->name('agents.permissions');
        Route::patch('agents/permissions', [AgentsController::class, 'updatePermissions']);
        Route::get('agents/history', [AgentsController::class, 'history'])->name('agents.history');
        Route::delete('agents/{connection}', [AgentsController::class, 'destroy'])->whereNumber('connection');
        Route::patch('agents/apps/{app}', [AgentsController::class, 'updateApp'])->whereNumber('app');
        Route::delete('agents/apps/{app}', [AgentsController::class, 'forgetApp'])->whereNumber('app');
    });

    // fw login, fw_login, and cloud_login() approve here; see routes/api.php
    // for the computer's half. The page itself is public (below).
    Route::post('device/approve', [DeviceController::class, 'approve'])->middleware('throttle:30,1');
    Route::post('device/deny', [DeviceController::class, 'deny'])->middleware('throttle:30,1');

    // Your account: how you sign in and what's connected. Author details are Settings' personal data
    Route::redirect('account', 'account/account');
    Route::redirect('account/profile', '/settings/personal-data');
    Route::get('account/account', [AccountController::class, 'edit'])->name('account.account');
    Route::patch('account/account', [AccountController::class, 'update']);
    Route::delete('account/account', [AccountController::class, 'destroy']);

    Route::get('account/github', [GitHubController::class, 'show'])->name('account.github');
    Route::delete('account/github', [App\Http\Controllers\Auth\GitHubController::class, 'destroy']);

    Route::get('account/security', [PasskeysController::class, 'index'])->name('account.security');
    Route::redirect('account/passkeys', '/account/security');
    Route::post('account/sign-out-other-devices', function (Request $request) {
        // A new remember token ends every other remembered sign-in; signing in
        // again here gives this browser a cookie that matches it
        $user = $request->user();
        $user->forceFill(['remember_token' => Str::random(60)])->save();
        Auth::guard('web')->login($user, remember: true);
        $request->session()->regenerate();

        return back()->with('status', 'other-devices-signed-out');
    })->middleware('throttle:6,1');
    Route::post('account/passkeys/options', [PasskeysController::class, 'options']);
    Route::post('account/passkeys', [PasskeysController::class, 'store']);
    Route::delete('account/passkeys/{passkeyId}', [PasskeysController::class, 'destroy']);

    // Offered once after an email link or password sign-in
    Route::get('welcome/passkey', [PasskeyPromptController::class, 'show'])->name('passkey.prompt');
    Route::post('welcome/passkey/skip', [PasskeyPromptController::class, 'skip']);

    // Settings: the default blueprint for each language, and personal data
    // (author details). Everything else about a project is its blueprint's,
    // so the old default settings pages lead to the default blueprint.
    Route::redirect('settings', '/settings/blueprint');
    Route::get('settings/blueprint', [DefaultBlueprintController::class, 'edit'])->name('settings');
    Route::patch('settings/blueprint', [DefaultBlueprintController::class, 'update']);
    Route::get('settings/personal-data', [AuthorController::class, 'edit'])->name('settings.personal-data');
    Route::patch('settings/personal-data', [AuthorController::class, 'update']);
    foreach (['defaults', 'basics', 'language', 'publishing', 'editor', 'packages', 'scaffold', 'git', 'hooks', 'data', 'agents', 'notebooks', 'quarto', 'jupyter'] as $gone) {
        Route::redirect("settings/{$gone}", '/settings/blueprint');
    }
    Route::redirect('settings/profile', '/settings/personal-data');
    foreach (['account', 'github', 'passkeys'] as $moved) {
        Route::redirect("settings/{$moved}", $moved === 'passkeys' ? '/account/security' : "/account/{$moved}");
    }
    // Package names for the package lists
    Route::get('packages/search', PackageSearchController::class)->middleware('throttle:120,1');
    // What a Framework blueprint creates, for guided setup
    Route::post('settings/blueprint/preview', [DefaultsController::class, 'preview'])->middleware('throttle:120,1');

    // This server's own credentials (GitHub App, storage, mail)
    Route::middleware('admin')->group(function () {
        Route::get('admin/skill-tags', [SkillTagsController::class, 'index']);
        Route::post('admin/skill-tags', [SkillTagsController::class, 'store']);
        Route::put('admin/skill-tags/{tag}', [SkillTagsController::class, 'update']);
        Route::get('admin/users', [UsersController::class, 'index'])->name('admin.users');
        Route::get('admin/setup', [SetupController::class, 'show'])->name('admin.setup');
        Route::get('admin/setup/github/callback', [SetupController::class, 'githubCallback'])->name('admin.setup.github.callback');
        Route::post('admin/setup/storage/test', [SetupController::class, 'testStorage'])->middleware('throttle:10,1');
        Route::post('admin/setup/mail/test', [SetupController::class, 'testMail'])->middleware('throttle:5,1');
        Route::put('admin/setup/{group}', [SetupController::class, 'update']);
        Route::delete('admin/setup/{group}', [SetupController::class, 'destroy']);
    });
});

require __DIR__.'/auth.php';
