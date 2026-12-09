<?php

namespace App\Support;

use App\Models\Blueprint;
use App\Models\Document;
use App\Models\DocumentVersion;
use App\Models\Facet;
use App\Models\InstanceSetting;
use App\Models\Project;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Removes an account and everything it owns. Foreign keys cascade most rows.
 * This removes the rest: tokens, sessions, and stored files. Settings rows go
 * with the user (User::booted()).
 *
 * Ledger entries are append-only. On Postgres a trigger refuses to change
 * them. It allows deletes only when this transaction sets the account
 * deletion flag and the entry's project row is already gone.
 *
 * Blueprints pin facet versions, and the pins refuse deletes. The account's
 * own blueprints go first. Pieces other accounts use are copied, with every
 * version and its number, to each of those accounts as a private piece, and
 * their blueprints and projects are repointed to the copies. Their setups
 * keep resolving, and nothing of the deleted account stays in its name. A
 * copy leaves out the files someone else's content can't write, as copying
 * a piece does.
 */
class AccountDeletion
{
    public const LEDGER_FLAG = 'framework.account_deletion';

    public function delete(User $user): void
    {
        [$versions, $downloads] = DB::transaction(function () use ($user) {
            if (DB::getDriverName() === 'pgsql') {
                // Transaction-local: the flag ends with this transaction
                DB::select('select set_config(?, ?, true)', [self::LEDGER_FLAG, 'on']);
            }
            $projectIds = Project::withTrashed()->where('user_id', $user->id)->pluck('id');
            $versions = $this->versions($projectIds);
            $downloads = Project::withTrashed()->whereIn('id', $projectIds)->whereNotNull('public_download_key')->pluck('public_download_key');

            PersonalAccessToken::query()
                ->where(fn ($q) => $q->where('tokenable_type', $user->getMorphClass())->where('tokenable_id', $user->id))
                ->orWhere(fn ($q) => $q->where('tokenable_type', (new Project)->getMorphClass())->whereIn('tokenable_id', $projectIds))
                ->delete();
            InstanceSetting::where('updated_by', $user->id)->update(['updated_by' => null]);
            DB::table('sessions')->where('user_id', $user->id)->delete();
            DB::table('password_reset_tokens')->where('email', $user->email)->delete();
            // Connected AI apps: their OAuth tokens (connections cascade with the user)
            $tokenIds = DB::table('oauth_access_tokens')->where('user_id', $user->id)->pluck('id');
            DB::table('oauth_refresh_tokens')->whereIn('access_token_id', $tokenIds)->delete();
            DB::table('oauth_access_tokens')->whereIn('id', $tokenIds)->delete();
            DB::table('oauth_auth_codes')->where('user_id', $user->id)->delete();

            $this->handOverPieces($user);
            Blueprint::where('user_id', $user->id)->delete();

            // Cascades to projects, then documents, ledger entries, collections, and reports
            $user->delete();

            return [$versions, $downloads];
        });

        $versions->each->deleteFiles();
        $downloads->each(fn (string $key) => Project::deletePublicDownloads($key));
    }

    /** Copy each piece another account uses to that account, and repoint its pins. */
    private function handOverPieces(User $user): void
    {
        $facets = Facet::where('user_id', $user->id)->with('versions')->get();
        if ($facets->isEmpty()) {
            return;
        }
        $projects = Project::withTrashed()->where('user_id', '!=', $user->id)->whereNotNull('composition')->get(['id', 'user_id', 'composition']);

        foreach ($facets as $facet) {
            $ids = $facet->versions->pluck('id')->all();
            $owners = $this->blueprintPins('base_version_id', $ids, $user)
                ->merge($this->blueprintPins('facet_version_id', $ids, $user))
                ->merge($projects->filter(fn (Project $p) => array_intersect($ids, $this->compositionIds($p)))->pluck('user_id'))
                ->unique();

            foreach ($owners as $ownerId) {
                $map = $this->copyFacet($facet, $ownerId);
                $blueprintVersions = DB::table('blueprint_versions')
                    ->whereIn('blueprint_id', Blueprint::where('user_id', $ownerId)->select('id'));
                foreach ($map as $from => $to) {
                    (clone $blueprintVersions)->where('base_version_id', $from)->update(['base_version_id' => $to]);
                    DB::table('blueprint_version_facets')->where('facet_version_id', $from)
                        ->whereIn('blueprint_version_id', (clone $blueprintVersions)->select('id'))
                        ->update(['facet_version_id' => $to]);
                }
                foreach ($projects->where('user_id', $ownerId) as $project) {
                    $composition = $project->composition;
                    if (isset($composition['structure_version_id'], $map[$composition['structure_version_id']])) {
                        $composition['structure_version_id'] = $map[$composition['structure_version_id']];
                    }
                    $composition['piece_version_ids'] = array_map(fn ($id) => $map[$id] ?? $id, $composition['piece_version_ids'] ?? []);
                    if ($composition !== $project->composition) {
                        $project->composition = $composition;
                        $project->saveQuietly();
                    }
                }
            }
        }
    }

    /** Owners of other accounts' blueprints that pin one of these versions through a column. */
    private function blueprintPins(string $column, array $ids, User $user): Collection
    {
        $table = $column === 'base_version_id' ? 'blueprint_versions' : 'blueprint_version_facets';

        return DB::table($table)
            ->when($table === 'blueprint_version_facets', fn ($q) => $q->join('blueprint_versions', 'blueprint_versions.id', '=', 'blueprint_version_facets.blueprint_version_id'))
            ->join('blueprints', 'blueprints.id', '=', 'blueprint_versions.blueprint_id')
            ->whereIn("{$table}.{$column}", $ids)
            ->where(fn ($q) => $q->whereNull('blueprints.user_id')->orWhere('blueprints.user_id', '!=', $user->id))
            ->pluck('blueprints.user_id');
    }

    /** @return list<int> */
    private function compositionIds(Project $project): array
    {
        $composition = $project->composition ?? [];

        return array_map('intval', array_filter([$composition['structure_version_id'] ?? null, ...($composition['piece_version_ids'] ?? [])]));
    }

    /**
     * A private copy of a piece for another owner, with every version.
     *
     * @return array<int, int> old version id => copy's version id
     */
    private function copyFacet(Facet $facet, ?int $ownerId): array
    {
        $copy = $facet->replicate();
        $copy->user_id = $ownerId;
        $copy->key = Library::uniqueKey(Facet::query(), $facet->key, $ownerId);
        $copy->visibility = 'private';
        $copy->forked_from_id = null;
        // The copy gets its own link key when it is saved
        $copy->public_key = null;
        $copy->save();

        $map = [];
        foreach ($facet->versions as $version) {
            $new = $version->replicate();
            $new->facet_id = $copy->id;
            // The copy is the new owner's own content (or Framework's), which
            // is trusted, so it leaves out the files someone else's can't write
            $new->layer = $version->layer === null ? null : Trust::withoutBlockedFiles((array) $version->layer);
            $new->language_layers = $version->language_layers === null ? null : array_map(fn ($extra) => Trust::withoutBlockedFiles((array) $extra), $version->language_layers);
            $new->created_at = $version->created_at;
            $new->save();
            $map[$version->id] = $new->id;
        }

        return $map;
    }

    /** Every stored version, including documents saved before version rows. */
    private function versions(Collection $projectIds): Collection
    {
        // Including artifacts and versions in the Trash, whose files are still stored
        return Document::withTrashed()->whereIn('project_id', $projectIds)->with(['versions' => fn ($q) => $q->withTrashed()])->get()
            ->flatMap(fn (Document $document) => $document->versions->isEmpty()
                ? [$document->latestVersion()]
                : $document->versions)
            ->filter(fn (DocumentVersion $version) => filled($version->disk_path));
    }
}
