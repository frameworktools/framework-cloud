<?php

namespace App\Console\Commands;

use App\Models\BlueprintVersion;
use App\Models\FacetVersion;
use App\Models\Project;
use App\Models\SkillVersion;
use App\Support\Layer;
use App\Support\ProjectLayers;
use App\Support\Trust;
use Illuminate\Console\Command;

/**
 * Removes files in a .git folder from stored layers. Layers can't add them
 * any more, and projects never receive them, but blueprints, pieces, and
 * projects saved before that may still hold some. A stored blueprint or
 * piece with one fails validation when a project is made from it.
 *
 *   php artisan fw:strip-git-files --dry-run
 */
class StripGitFilesCommand extends Command
{
    protected $signature = 'fw:strip-git-files {--dry-run : List what would change}';

    protected $description = 'Remove files in .git folders from stored blueprints, pieces, skills, and projects';

    private int $changed = 0;

    public function handle(): int
    {
        $this->changed = 0;
        FacetVersion::query()->with('facet')->lazyById()->each(fn (FacetVersion $v) => $this->fix($v, 'piece '.($v->facet?->handle ?? $v->facet_id)." v{$v->version}", [
            'layer' => fn (?array $layer) => $layer === null ? null : Trust::withoutGitFiles($layer),
            'language_layers' => fn (?array $layers) => $layers === null ? null : array_map(fn ($l) => is_array($l) ? Trust::withoutGitFiles($l) : $l, $layers),
        ]));

        BlueprintVersion::query()->with('blueprint')->lazyById()->each(fn (BlueprintVersion $v) => $this->fix($v, 'blueprint '.($v->blueprint?->handle ?? $v->blueprint_id)." v{$v->version}", [
            'layer' => fn (?array $layer) => $layer === null ? null : Trust::withoutGitFiles($layer),
            'requires' => fn (?array $layer) => $layer === null ? null : Trust::withoutGitFiles($layer),
        ]));

        SkillVersion::query()->lazyById()->each(fn (SkillVersion $v) => $this->fix($v, "skill version {$v->id}", [
            'files' => fn (?array $files) => $files === null ? null : array_filter($files, fn ($path) => ! Trust::isGitPath((string) $path), ARRAY_FILTER_USE_KEY),
        ]));

        Project::query()->lazyById()->each(fn (Project $p) => $this->fix($p, "project {$p->id} ({$p->slug})", [
            'resolved' => function (?string $resolved) {
                $envelope = $resolved === null ? null : json_decode($resolved, true);

                return is_array($envelope) && ProjectLayers::withoutGitFiles($envelope) !== $envelope
                    ? json_encode(ProjectLayers::withoutGitFiles($envelope), JSON_UNESCAPED_SLASHES)
                    : $resolved;
            },
            'composition' => function (?array $composition) {
                if (is_array($composition['layer'] ?? null)) {
                    $composition['layer'] = Trust::withoutGitFiles($composition['layer']);
                }

                return $composition;
            },
            'choices' => function (?array $choices) {
                [$extra] = Layer::fromYaml((string) ($choices['extra_yaml'] ?? ''));
                if (! is_array($extra) || Trust::withoutGitFiles($extra) === $extra) {
                    return $choices;
                }
                $choices['extra_yaml'] = Layer::toYaml(Trust::withoutGitFiles($extra));

                return $choices;
            },
        ]));

        $this->info($this->option('dry-run') ? "{$this->changed} row(s) would change." : "{$this->changed} row(s) changed.");

        return self::SUCCESS;
    }

    /** @param array<string, callable> $columns */
    private function fix(FacetVersion|BlueprintVersion|SkillVersion|Project $model, string $label, array $columns): void
    {
        $changes = [];
        foreach ($columns as $column => $strip) {
            $after = $strip($model->{$column});
            if ($after !== $model->{$column}) {
                $changes[$column] = $after;
            }
        }
        if ($changes === []) {
            return;
        }

        $this->changed++;
        $this->line("  {$label}: ".implode(', ', array_keys($changes)));
        if (! $this->option('dry-run')) {
            $model->forceFill($changes)->saveQuietly();
        }
    }
}
