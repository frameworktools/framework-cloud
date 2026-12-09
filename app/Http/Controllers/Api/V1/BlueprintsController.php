<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\Blueprint;
use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class BlueprintsController extends Controller
{
    /**
     * GET /api/v1/blueprints, with a user token: the blueprints this user can
     * make projects from: Framework's, their own, and public ones. Unlisted
     * ones stay out, though their handles still resolve.
     * fw blueprints list prints these.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless($user instanceof User, 403, 'This endpoint requires a user token.');

        $blueprints = Blueprint::listedFor($user)
            ->with('owner', 'latestVersion.base.facet', 'latestVersion.facetVersions.facet')
            ->whereHas('latestVersion')
            ->orderBy('position')->orderBy('name')
            ->get()
            ->map(fn (Blueprint $b) => [
                'key' => $b->handle,
                'name' => $b->name,
                'description' => $b->description,
                // The one language it takes, such as python for FastAPI, else its own
                'language' => self::language($b),
                'type' => $b->latestVersion->base?->layer['type'] ?? 'bare',
                'version' => $b->latestVersion->version,
                'visibility' => $b->visibility,
                'system' => $b->isSystem(),
                'structure' => $b->latestVersion->base?->facet->handle,
                // What it supports and needs, which resolution checks
                ...$b->latestVersion->compatibility(),
                'license' => $b->license,
                'tags' => $b->tags ?? [],
                'tools' => $b->latestVersion->facetVersions->filter(fn ($v) => $v->facet->kind === 'tool')->map(fn ($v) => $v->facet->key)->values()->all(),
                'package_sets' => $this->handles($b, 'package_set'),
                'skill_sets' => $this->handles($b, 'skill_set'),
                // Every piece above the structure, for fw 0.2 and 0.3
                'facets' => $b->latestVersion->facetVersions->map(fn ($v) => $v->facet->handle)->values()->all(),
            ]);

        return response()->json(['blueprints' => $blueprints]);
    }

    /** A blueprint's language: the only one it supports, else the one it records, else R. */
    public static function language(Blueprint $blueprint): string
    {
        $languages = $blueprint->latestVersion?->compatibility()['languages'] ?? [];

        return count($languages) === 1 ? $languages[0] : ($blueprint->language ?? 'r');
    }

    private function handles(Blueprint $blueprint, string $kind): array
    {
        return $blueprint->latestVersion->facetVersions->filter(fn ($v) => $v->facet->kind === $kind)->map(fn ($v) => $v->facet->handle)->values()->all();
    }
}
