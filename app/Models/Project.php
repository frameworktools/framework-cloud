<?php

namespace App\Models;

use App\Support\ContentWorker;
use App\Support\ProjectLayers;
use Database\Factories\ProjectFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Laravel\Sanctum\HasApiTokens;

class Project extends Model
{
    /** @use HasFactory<ProjectFactory> */
    use HasApiTokens, HasFactory, SoftDeletes;

    /**
     * Valid project types. Mirrors the framework R package's types, the
     * app types (Shiny and Plumber for R, Shiny and FastAPI for Python),
     * and "bare" (a near-empty project).
     */
    public const TYPES = [
        'project',
        'project_sensitive',
        'course',
        'presentation',
        'shiny',
        'plumber',
        'shiny_python',
        'fastapi',
        'bare',
    ];

    /** App types that only one language's package can build */
    public const LANGUAGE_TYPES = ['shiny' => 'r', 'plumber' => 'r', 'shiny_python' => 'python', 'fastapi' => 'python'];

    /**
     * Languages a project can use. The R package scaffolds r, the Python
     * package scaffolds python, and fw scaffolds stata.
     */
    public const LANGUAGES = ['r', 'python', 'stata'];

    public const LANGUAGE_NAMES = ['r' => 'R', 'python' => 'Python', 'stata' => 'Stata'];

    /** Project types fw can scaffold for Stata. It refuses course and presentation. */
    public const STATA_TYPES = ['project', 'project_sensitive', 'bare'];

    /** Why a project type can't be used with a language, or null when it can. */
    public static function typeProblem(string $language, string $type): ?string
    {
        if ($language === 'stata' && ! in_array($type, self::STATA_TYPES, true)) {
            return 'Stata projects can use the standard, privacy-sensitive, or bare structure. This one uses the '.str_replace('_', ' ', $type).' structure.';
        }
        $only = self::LANGUAGE_TYPES[$type] ?? null;
        if ($only !== null && $only !== $language) {
            return 'The '.str_replace('_', ' ', $type).' structure is for '.self::LANGUAGE_NAMES[$only].' projects.';
        }

        return null;
    }

    public const PULL_ABILITY = 'project:pull';

    public const SCAFFOLD_STATUSES = ['pending', 'running', 'done', 'failed'];

    protected $guarded = [];

    /**
     * Deleted forever: its artifacts go through their own models first, so their files are
     * removed (the database would otherwise drop their rows and leave the files). Its tokens go
     * too. Reports, collections, and ledger entries go with the row.
     */
    protected static function booted(): void
    {
        static::forceDeleting(function (Project $project) {
            Document::withTrashed()->where('project_id', $project->id)->get()->each->forceDelete();
            $project->tokens()->delete();
            if ($project->public_download_key) {
                self::deletePublicDownloads($project->public_download_key);
            }
        });
        // A project that turns sensitive, or gets a private repository, loses its public download link
        static::saved(function (Project $project) {
            if ($project->public_download_key && $project->wasChanged(self::PUBLIC_DOWNLOAD_INPUTS) && $project->publicDownloadProblem()) {
                $project->setPublicDownload(false);
            }
        });
    }

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'composition' => 'array',
            'choices' => 'array',
            'github_update' => 'array',
            'setup_updated_at' => 'datetime',
            'github_setup_applied_at' => 'datetime',
            'github_private' => 'boolean',
            'is_home' => 'boolean',
            // spec stays raw JSON text so empty maps stay {}
            'spec_received_at' => 'datetime',
            'adopted_at' => 'datetime',
        ];
    }

    /** The blueprint version this project was made from, when it came from one. */
    public function blueprintVersion(): BelongsTo
    {
        return $this->belongsTo(BlueprintVersion::class);
    }

    public function githubUrl(): ?string
    {
        return $this->github_repo ? "https://github.com/{$this->github_repo}" : null;
    }

    /** Update on GitHub is offered: the setup changed after it last went to the repository. */
    public function githubUpdateAvailable(): bool
    {
        return $this->github_repo && in_array($this->scaffold_status, ['done', null], true) && $this->setup_updated_at
            && (! $this->github_setup_applied_at || $this->github_setup_applied_at->lt($this->setup_updated_at));
    }

    public function documents(): HasMany
    {
        return $this->hasMany(Document::class);
    }

    /** Artifacts from elsewhere in the account that this project lists and may use in reports. */
    public function linkedDocuments(): BelongsToMany
    {
        return $this->belongsToMany(Document::class)->withPivot('created_at');
    }

    /** Projects people made, leaving out the account's automatic home for artifacts. */
    /**
     * Turn the public download link on or off. A project whose repository
     * is private never gets one, and a sensitive one only with a public repository.
     */
    public function setPublicDownload(bool $on): void
    {
        if (! $on) {
            // A kept zip goes too, so links already handed out stop working
            if ($this->public_download_key) {
                self::deletePublicDownloads($this->public_download_key);
            }
            $this->forceFill(['public_download_key' => null])->save();

            return;
        }
        if ($problem = $this->publicDownloadProblem()) {
            throw ValidationException::withMessages(['public_download' => $problem]);
        }

        $this->public_download_key ??= Str::random(32);
        $this->save();
    }

    /** Columns whose change can end a public download: the repository and what makes a project sensitive. */
    private const PUBLIC_DOWNLOAD_INPUTS = ['github_repo', 'github_private', 'resolved', 'composition', 'choices', 'blueprint_version_id', 'language'];

    /** Why the project can't have a public download link, or null when it can. */
    public function publicDownloadProblem(): ?string
    {
        // A sensitive project may share only a public repository, which is
        // public already; its private/ folders never reach the zip
        if (! ($this->github_repo && ! $this->github_private) && ProjectLayers::isSensitive(ProjectLayers::for($this)['layers'] ?? [])) {
            return 'This project handles restricted data. It can have a public download link only through a public GitHub repository.';
        }
        if ($this->github_repo && $this->github_private) {
            return 'The project\'s repository is private. Make it public first.';
        }

        return null;
    }

    /** Remove the zips kept for a public download link. */
    public static function deletePublicDownloads(string $key): void
    {
        File::delete(storage_path("app/public-downloads/{$key}.zip"));
        if (ContentWorker::on()) {
            Storage::disk(ContentWorker::disk())->deleteDirectory(self::publicDownloadFolder($key));
        }
    }

    /** Where the content Worker's bucket keeps a public download's zips, one per commit. */
    public static function publicDownloadFolder(string $key): string
    {
        return "project-downloads/{$key}";
    }

    /** Where a project stands. Active ones make the main Projects list. */
    public const STATUSES = ['active', 'triaged', 'completed', 'inactive'];

    public const STATUS_NAMES = ['active' => 'Active', 'triaged' => 'Triaged', 'completed' => 'Completed', 'inactive' => 'Inactive'];

    /** True for active projects (the old flag; API clients still read it). */
    public function getActiveAttribute(): bool
    {
        return ($this->status ?? 'active') === 'active';
    }

    /** Where a short link to it goes: its public download, while it has one. */
    public function shareUrl(): ?string
    {
        return $this->publicDownloadUrl();
    }

    public function publicDownloadUrl(): ?string
    {
        return $this->public_download_key ? route('projects.public-download', $this->public_download_key) : null;
    }

    public function scopeListed(Builder $query): void
    {
        $query->where('is_home', false);
    }

    /** The home's name and link name, and the link name used when a project already has it. */
    public const HOME_NAME = 'Artifacts';

    public const HOME_SLUG = 'artifacts';

    /** Words the app's own /projects/… routes use. */
    public const RESERVED_SLUGS = ['create', 'preview', 'pull', 'setup', 'data'];

    /** Whether a project may take this slug: not empty, not all digits (those are project ids), and not a route word. */
    public static function slugAllowed(string $slug): bool
    {
        return $slug !== '' && strlen($slug) <= 255 && ! ctype_digit($slug) && ! in_array($slug, self::RESERVED_SLUGS, true);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Issue a read-only pull token for this project. Returns the plain-text
     * token — shown once, stored hashed by Sanctum.
     */
    public function issuePullToken(string $name = 'pull'): string
    {
        return $this->createToken($name, [self::PULL_ABILITY])->plainTextToken;
    }
}
