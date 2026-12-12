<?php

namespace App\Console\Commands;

use App\Models\Document;
use App\Models\DocumentVersion;
use App\Support\ChartPage;
use App\Support\DarkFigure;
use App\Support\PlotDescription;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Moves stored artifact versions to another disk, such as from the server's
 * disk to R2. Each version's files are copied and their sizes checked before
 * the version points at the new disk, so a failure leaves it where it was.
 * The source files stay unless --delete-source is given.
 */
class MoveArtifactsCommand extends Command
{
    protected $signature = 'fw:move-artifacts
        {--to= : The disk to move to (default: FW_ARTIFACTS_DISK)}
        {--delete-source : Delete each version\'s old files after it moves}
        {--dry-run : List what would move}';

    protected $description = 'Move stored artifact files to another disk, such as R2';

    public function handle(): int
    {
        $to = (string) ($this->option('to') ?: config('framework.artifacts_disk'));
        if (! array_key_exists($to, config('filesystems.disks'))) {
            $this->error("No disk named {$to}.");

            return self::FAILURE;
        }

        // Versions in the Trash too: their files are still stored
        $versions = DocumentVersion::withTrashed()->with(['document' => fn ($q) => $q->withTrashed()])
            ->where(fn ($q) => $q->whereNull('driver')->orWhere('driver', 'cloud'))
            ->whereNotNull('disk_path')->get()
            ->filter(fn (DocumentVersion $v) => $v->disk() !== $to);

        $this->info($versions->count()." version(s) to move to {$to}.");
        $moved = 0;
        $failed = false;

        foreach ($versions as $version) {
            $from = $version->disk();
            $label = ($version->document?->slug ?? 'document '.$version->document_id).' v'.$version->number;
            try {
                $files = $this->files($version);
                if ($this->option('dry-run')) {
                    $this->line("  {$label}: ".count($files)." file(s) from {$from}");

                    continue;
                }
                foreach ($files as $file) {
                    $this->copy($from, $to, $file);
                }
            } catch (RuntimeException $e) {
                $failed = true;
                $this->error("  {$label}: {$e->getMessage()} Left on {$from}.");

                continue;
            }

            $version->forceFill(['storage_disk' => $to])->save();
            // The document mirrors its newest version's storage fields
            $document = $version->document;
            if ($document && $document->disk_path === $version->disk_path) {
                $document->forceFill(['storage_disk' => $to])->save();
            }
            if ($this->option('delete-source')) {
                Storage::disk($from)->delete($files);
                if ($version->isBundle()) {
                    Storage::disk($from)->deleteDirectory($version->disk_path);
                }
            }

            $moved++;
            $this->line("  {$label}: moved ".count($files)." file(s) from {$from}");
        }

        // Documents saved before version rows keep their storage on the document itself
        foreach (Document::whereNotNull('disk_path')->doesntHave('versions')->get() as $document) {
            $this->warn("  {$document->slug}: has no version rows; not moved.");
        }

        $this->info("Moved {$moved} version(s).");

        return $failed ? self::FAILURE : self::SUCCESS;
    }

    /** @return array<int, string> */
    private function files(DocumentVersion $version): array
    {
        $disk = Storage::disk($version->disk());
        if ($version->isBundle()) {
            $files = $disk->allFiles($version->disk_path);
            $required = array_filter([$version->entryPath(), $version->source_path]);
            foreach (array_column($version->manifest ?? [], 'path') as $path) {
                $required[] = $version->disk_path.'/'.$path;
            }
            if (array_diff($required, $files)) {
                throw new RuntimeException('One or more bundle files are missing.');
            }

            return $files;
        }

        $sidecars = array_filter([$version->representationPath(), PlotDescription::path($version), ChartPage::path($version), DarkFigure::path($version, 'light'), DarkFigure::path($version, 'dark')], fn (?string $path) => $path !== null && $disk->exists($path));

        return array_values([$version->disk_path, ...$sidecars]);
    }

    private function copy(string $from, string $to, string $file): void
    {
        $source = Storage::disk($from);
        $target = Storage::disk($to);
        if (! $source->exists($file)) {
            throw new RuntimeException("{$file} is missing.");
        }

        $stream = $source->readStream($file);
        if (! is_resource($stream)) {
            throw new RuntimeException("Could not read {$file}.");
        }
        try {
            if (! $target->put($file, $stream)) {
                throw new RuntimeException("Could not write {$file}.");
            }
        } finally {
            if (is_resource($stream)) {
                fclose($stream);
            }
        }

        if ($target->size($file) !== $source->size($file)) {
            throw new RuntimeException("{$file} copied with the wrong size.");
        }
    }
}
