<?php

namespace App\Support;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Project;
use App\Models\User;
use Illuminate\Validation\ValidationException;

class PublishingQuota
{
    public static function limit(): int
    {
        return (int) (config('framework.publish_storage_limit_bytes') ?? (config('framework.mode') === 'hosted' ? 1073741824 : 0));
    }

    public static function used(User $user): int
    {
        // Artifacts in the Trash keep their files, so they count until deleted forever
        $projects = Project::withTrashed()->where('user_id', $user->id)->select('id');
        $ids = Document::withTrashed()->where('driver', 'cloud')->whereIn('project_id', $projects)->select('id');

        return (int) DocumentVersion::withTrashed()->whereIn('document_id', $ids)->sum('size_bytes')
            + (int) Document::withTrashed()->where('driver', 'cloud')->whereIn('project_id', $projects)
                ->whereNotExists(fn ($q) => $q->selectRaw('1')->from('document_versions')->whereColumn('document_versions.document_id', 'documents.id'))->sum('size_bytes');
    }

    /** Call inside the publishing transaction, before the project lock. Versions share the account budget. */
    public static function lockAccount(Project $project): ?User
    {
        return self::limit() > 0 ? User::whereKey($project->user_id)->lockForUpdate()->firstOrFail() : null;
    }

    public static function check(User $user, int $bytes, string $field = 'file'): void
    {
        if (self::used($user) + $bytes > self::limit()) {
            throw ValidationException::withMessages([$field => 'Artifact storage limit reached. Remove older versions or publish to another destination.']);
        }
    }
}
