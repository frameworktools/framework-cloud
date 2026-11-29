<?php

namespace App\Console\Commands;

use App\Models\DocumentVersion;
use App\Support\DarkFigure;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Writes light and dark display copies (DarkFigure) for SVG figure versions
 * published before Cloud made them. Versions that have copies are skipped, so
 * the command can run again after an interruption. --force rewrites them,
 * after the rules change.
 */
class FigureCopiesCommand extends Command
{
    protected $signature = 'fw:figure-copies
        {--force : Rewrite copies that already exist}
        {--chunk=200 : Versions read from the database at a time}
        {--dry-run : List the versions that would get copies}';

    protected $description = 'Write light and dark display copies for published SVG figures';

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $counts = ['written' => 0, 'skipped' => 0, 'failed' => 0];

        // Versions in the Trash too, so a restored figure has its copies
        DocumentVersion::withTrashed()->with(['document' => fn ($q) => $q->withTrashed()])
            ->where(fn ($q) => $q->whereNull('driver')->orWhere('driver', 'cloud'))
            ->whereNull('entrypoint')->whereNotNull('disk_path')
            ->where('content_type', 'like', 'image/svg+xml%')
            ->chunkById(max(1, (int) $this->option('chunk')), function ($versions) use ($dryRun, $force, &$counts) {
                foreach ($versions as $version) {
                    $label = ($version->document?->slug ?? 'document '.$version->document_id).' v'.$version->number;
                    $dark = DarkFigure::path($version, 'dark');
                    try {
                        $exists = $dark !== null && Storage::disk($version->disk())->exists($dark);
                    } catch (Throwable $e) {
                        $this->error("  {$label}: {$e->getMessage()}");
                        $counts['failed']++;

                        continue;
                    }
                    if ($dark === null || ($exists && ! $force)) {
                        $counts['skipped']++;

                        continue;
                    }
                    if ($dryRun) {
                        $this->line("  {$label}");
                        $counts['written']++;

                        continue;
                    }
                    DarkFigure::forget($version);
                    if (DarkFigure::store($version)) {
                        $counts['written']++;
                    } else {
                        $this->warn("  {$label}: no copies; it shows as published.");
                        $counts['failed']++;
                    }
                }
            });

        $this->info(($dryRun ? 'Would write' : 'Wrote')." copies for {$counts['written']} figure(s). Skipped {$counts['skipped']}. {$counts['failed']} without copies.");

        return self::SUCCESS;
    }
}
