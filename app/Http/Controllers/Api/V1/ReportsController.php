<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Document;
use App\Models\Project;
use App\Models\Report;
use App\Models\User;
use App\Support\ReportPublisher;
use App\Support\Share;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Reports over the API: an ordered page of text and published artifacts, the same reports the web
 * editor builds. Text blocks are Markdown, or sanitized HTML with "format": "html". Artifact blocks
 * name a published artifact by "artifact" (its slug) or "document_id". A user token works on any of
 * the user's projects; a project token works on its own project.
 */
class ReportsController extends Controller
{
    public function index(Request $request, string $slug): JsonResponse
    {
        $project = $this->project($request, $slug);

        return response()->json(['reports' => Report::where('project_id', $project->id)->orderByDesc('updated_at')->get()->map(fn (Report $r) => $this->summary($r))]);
    }

    public function show(Request $request, string $slug, string $report): JsonResponse
    {
        return response()->json($this->detail($this->report($this->project($request, $slug), $report)));
    }

    /** GET /reports: every report in the account, or one project's with ?project= */
    public function indexAll(Request $request): JsonResponse
    {
        if (filled($slug = $request->query('project'))) {
            return $this->index($request, (string) $slug);
        }
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'This endpoint requires a user token.');

        return response()->json(['reports' => Report::whereIn('project_id', $actor->projects()->select('id'))->with('project:id,slug,is_home')
            ->orderByDesc('updated_at')->get()->map(fn (Report $r) => $this->summary($r))]);
    }

    /** POST /reports: create a report in the project named by "project", or with no project */
    public function storeAnywhere(Request $request): JsonResponse
    {
        $actor = $request->user();
        abort_unless($actor instanceof User, 403, 'This endpoint requires a user token.');
        $slug = $request->input('project');

        return $this->createIn($request, filled($slug) ? $this->project($request, (string) $slug) : $actor->artifactHome());
    }

    public function store(Request $request, string $slug): JsonResponse
    {
        return $this->createIn($request, $this->project($request, $slug));
    }

    private function createIn(Request $request, Project $project): JsonResponse
    {
        $data = $this->input($request, $project, creating: true);
        $publisher = app(ReportPublisher::class);
        $publish = $request->boolean('publish');
        if ($publish) {
            $this->mayPublish($project);
        }
        $report = DB::transaction(function () use ($project, $publisher, $data, $publish) {
            $report = $publisher->create($project, Arr::except($data, ['publish']));
            if ($publish) {
                $publisher->publish($report);
            }

            return $report;
        });

        return response()->json($this->detail($report->refresh()), 201);
    }

    public function update(Request $request, string $slug, string $report): JsonResponse
    {
        $project = $this->project($request, $slug);
        $report = $this->report($project, $report);
        $publisher = app(ReportPublisher::class);
        $input = Arr::except($this->input($request, $project), ['publish']);
        if ($request->boolean('publish')) {
            $this->mayPublish($project);
            // A new visibility is checked against the version being published, not the last one
            $publisher->publish($report, $input);
        } else {
            $publisher->saveDraft($report, $input);
        }

        return response()->json($this->detail($report->refresh()));
    }

    public function publish(Request $request, string $slug, string $report): JsonResponse
    {
        $project = $this->project($request, $slug);
        $report = $this->report($project, $report);
        $this->mayPublish($project);
        app(ReportPublisher::class)->publish($report, Arr::except($this->input($request, $project), ['publish']));

        return response()->json($this->detail($report->refresh()));
    }

    /** DELETE: move a report to the Trash. Its links stop opening until it is restored. */
    public function destroy(Request $request, string $slug, string $report): JsonResponse
    {
        // Deleting takes the account's own token, never a project token from a project's .env
        abort_unless($request->user() instanceof User, 403, 'Deleting a report needs your account token.');
        $project = $this->project($request, $slug);
        $report = $this->report($project, $report);
        $report->delete();

        return response()->json(['deleted' => $report->slug, 'restore' => route('trash')]);
    }

    /** The project, for a user token on one of its projects or a project token on its own. */
    private function project(Request $request, string $slug): Project
    {
        $actor = $request->user();
        if ($actor instanceof Project) {
            abort_unless($actor->slug === $slug && $actor->tokenCan(Project::PULL_ABILITY), 403);

            return $actor;
        }
        abort_unless($actor instanceof User, 403);

        return $actor->projects()->where('slug', $slug)->firstOrFail();
    }

    private function report(Project $project, string $report): Report
    {
        return Report::where('project_id', $project->id)
            ->where(fn ($query) => $query->where('slug', $report)->orWhere('key', $report))
            ->firstOrFail();
    }

    private function mayPublish(Project $project): void
    {
        abort_unless($project->user?->canPublish(), 402, 'Publishing reports is part of a paid plan.');
    }

    /**
     * The request as ReportPublisher takes it. "markdown" alone makes a one-block report; blocks
     * without an id get one; an artifact block may name its artifact by slug.
     */
    private function input(Request $request, Project $project, bool $creating = false): array
    {
        $data = $request->validate(ReportPublisher::rules($creating) + [
            'markdown' => ['sometimes', 'nullable', 'string', 'max:50000'],
            'publish' => ['sometimes', 'boolean'],
        ]);
        if (array_key_exists('markdown', $data)) {
            if (array_key_exists('blocks', $data)) {
                throw ValidationException::withMessages(['markdown' => 'Send markdown or blocks, not both.']);
            }
            $data['blocks'] = [['type' => 'text', 'text' => $data['markdown'] ?? '']];
            unset($data['markdown']);
        }
        if (isset($data['blocks'])) {
            $data['blocks'] = $this->blocks($project, $data['blocks']);
        }

        return $data;
    }

    private function blocks(Project $project, array $blocks): array
    {
        $used = collect($blocks)->pluck('id')->filter(fn ($id) => is_string($id))->flip();
        $next = 1;

        return collect($blocks)->values()->map(function ($block, int $index) use ($project, $used, &$next) {
            if (! is_array($block)) {
                return $block;
            }
            if (! isset($block['id'])) {
                while ($used->has('b'.$next)) {
                    $next++;
                }
                $block['id'] = 'b'.$next++;
            }
            if (($block['type'] ?? null) === 'artifact' && ! isset($block['document_id']) && is_string($block['artifact'] ?? null)) {
                // The project's own artifact first, then one linked to it
                $matches = Document::usableIn($project->id)->where('slug', $block['artifact'])
                    ->orderByRaw('case when project_id = ? then 0 else 1 end', [$project->id])->limit(2)->get();
                $document = $matches->first();
                abort_if($matches->count() > 1 && $document->project_id !== $project->id, 409,
                    'Several artifacts have this slug. Specify document_id.');
                if (! $document) {
                    throw ValidationException::withMessages(["blocks.$index.artifact" => 'No published artifact in this project has the slug “'.$block['artifact'].'”.']);
                }
                $block['document_id'] = $document->id;
            }

            return Arr::except($block, ['artifact']);
        })->all();
    }

    private function summary(Report $report): array
    {
        $latest = $report->versions()->max('number');

        return [
            'id' => $report->id, 'slug' => $report->slug, 'title' => $report->title, 'description' => $report->description,
            // The slug to use in /projects/{slug}/reports/...; a report with no project uses the account's home
            'project' => $report->project?->slug, 'has_project' => ! ($report->project?->is_home ?? false),
            'visibility' => $report->visibility, 'password' => $report->password_hash !== null,
            'url' => $report->shareUrl(), 'latest_version' => $latest ? (int) $latest : null,
            'version_url' => $latest ? route('reports.version', ['key' => $report->key, 'number' => $latest]) : null,
            'updated_at' => $report->updated_at?->toIso8601String(),
        ];
    }

    private function detail(Report $report): array
    {
        return $this->summary($report) + [
            // Short link and QR code (SVG, PNG) for slides; null while private
            'share' => Share::for($report),
            'blocks' => $report->draft_blocks,
            'versions' => $report->versions()->orderBy('number')->get()->map(fn ($version) => [
                'number' => $version->number, 'title' => $version->title,
                'url' => route('reports.version', ['key' => $report->key, 'number' => $version->number]),
                'published_at' => $version->created_at?->toIso8601String(),
            ]),
        ];
    }
}
