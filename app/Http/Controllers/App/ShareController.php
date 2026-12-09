<?php

namespace App\Http\Controllers\App;

use App\Http\Controllers\Controller;
use App\Models\Blueprint;
use App\Models\Collection;
use App\Models\Document;
use App\Models\Facet;
use App\Models\Project;
use App\Models\Report;
use App\Models\Skill;
use App\Support\ArtifactEmbed;
use App\Support\ReportPublisher;
use App\Support\Share;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * GET /share/{type}/{id}: one of your things' short link and QR code, for
 * the share dialog lists open from their "…" menus. Private things say so.
 * An artifact also gets its embed links, or the reason it has none.
 */
class ShareController extends Controller
{
    public function __invoke(Request $request, string $type, int $id): JsonResponse
    {
        return $this->respond($type, $this->find($request, $type, $id));
    }

    /**
     * POST /share/{type}/{id}: make a private thing shareable from the share
     * dialog, by the same rules as its settings, then return its share. A
     * project gets its public download link; the rest become public, or
     * unlisted (anyone with the link).
     */
    public function open(Request $request, string $type, int $id): JsonResponse
    {
        $model = $this->find($request, $type, $id);
        $visibility = $request->validate(['visibility' => ['required', Rule::in(['public', 'unlisted'])]])['visibility'];

        match (true) {
            $model instanceof Project => $model->setPublicDownload(true),
            $model instanceof Document => $this->openDocument($model, $visibility),
            $model instanceof Collection => $this->openCollection($model, $visibility),
            $model instanceof Report => app(ReportPublisher::class)->share($model, $visibility),
            default => $model->update(['visibility' => $visibility]),
        };

        return $this->respond($type, $model->fresh());
    }

    private function openDocument(Document $document, string $visibility): void
    {
        if (($document->driver ?? 'cloud') !== 'cloud') {
            throw ValidationException::withMessages(['visibility' => 'Access is managed at the publishing destination.']);
        }
        $document->update(['visibility' => Document::visibilityFor($document->visibility, ['visibility' => $visibility])]);
    }

    private function openCollection(Collection $collection, string $visibility): void
    {
        if ($problem = $collection->visibilityProblem($visibility)) {
            throw ValidationException::withMessages(['visibility' => $problem]);
        }
        $collection->update(['visibility' => $visibility]);
    }

    private function respond(string $type, Model $model): JsonResponse
    {
        return response()->json([
            ...($model instanceof Document ? $this->embed($model) : []),
            'share' => Share::for($model),
            'visibility' => $model instanceof Project ? null : $model->visibility,
            'reason' => Share::shareable($model) ? null : match ($type) {
                'project' => 'Sharing a project gives it a public download link: anyone with it can download the project as a zip.',
                'blueprint' => 'The blueprint is private. To share it, make it public or open it to anyone with the link.',
                'skill' => 'The skill is private. To share it, make it public or open it to anyone with the link.',
                default => 'It\'s private. To share it, make it public or open it to anyone with the link.',
            },
        ]);
    }

    /**
     * What the share dialog's Embed view offers: links to paste into a site
     * plugin, the web component's src, and the kind it will draw as.
     *
     * @return array{embed: array<string, mixed>|null, embed_reason: string|null}
     */
    private function embed(Document $document): array
    {
        if (! ArtifactEmbed::embeddable($document)) {
            return ['embed' => null, 'embed_reason' => match (true) {
                ($document->driver ?? 'cloud') !== 'cloud' => 'Artifacts published to external destinations cannot be embedded.',
                $document->visibility === 'private' => 'Private artifacts cannot be embedded. Make this artifact public or allow anyone with the link.',
                $document->isPasswordProtected() => 'Password-protected artifacts cannot be embedded. Remove the password in sharing settings.',
                default => 'This artifact cannot be embedded.',
            }];
        }
        $version = $document->latestVersion();

        return ['embed' => [
            'key' => $document->key,
            'kind' => ArtifactEmbed::kind($version),
            'link' => $document->readableUrl() ?? $document->publicUrl(),
            'version_link' => ArtifactEmbed::pageUrl($version),
            'latest_version' => $version->number,
            'snippet_src' => route('embed.artifact', ['key' => $document->key]),
            'version_snippet_src' => ArtifactEmbed::embedUrl($version),
        ], 'embed_reason' => null];
    }

    private function find(Request $request, string $type, int $id): Model
    {
        $user = $request->user();
        $projects = $user->projects()->withTrashed()->select('id');

        return match ($type) {
            'artifact' => Document::whereIn('project_id', $projects)->findOrFail($id),
            'report' => Report::whereIn('project_id', $projects)->findOrFail($id),
            'collection' => Collection::whereIn('project_id', $projects)->findOrFail($id),
            'blueprint' => Blueprint::where('user_id', $user->id)->findOrFail($id),
            'skill' => Skill::where('user_id', $user->id)->findOrFail($id),
            'piece' => Facet::where('user_id', $user->id)->whereIn('kind', Facet::AUTHORED)->findOrFail($id),
            'project' => $user->projects()->findOrFail($id),
        };

        return $model;
    }
}
