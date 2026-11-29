<?php

namespace App\Support;

use App\Models\DocumentVersion;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Phiz\Assets;
use Phiz\Html;

/**
 * A Vega-Lite artifact's chart page: the spec inlined into a small HTML page
 * that draws it. Built once, when the version is published, and stored beside
 * the spec, so the content Worker serves it; the app never builds it per view.
 * Dark mode comes from ?dark=1, read in the page.
 */
class ChartPage
{
    public const FILENAME = 'chart.html';

    /** Raised when the page's HTML changes, so stored pages are built again on their next view. */
    private const PAGE_VERSION = 5;

    /** framework-embed's bundle, vendored with Cloud. The page uses its darkLiteralColors() for literal greys in dark mode and fitChart() to fit facets to the frame. */
    private const EMBED_BUNDLE = 'vendor/framework-embed/framework-embed.iife.js';

    /** The sandbox the chart draws in: scripts from the pinned chart libraries only, no network. */
    public const CSP = "sandbox allow-scripts; default-src 'none'; script-src https://cdn.jsdelivr.net 'unsafe-inline' 'unsafe-eval'; style-src 'unsafe-inline'; img-src data: blob:; font-src data:";

    public static function path(DocumentVersion $version): ?string
    {
        return $version->isBundle() || ! $version->disk_path || ! str_ends_with($version->disk_path, '/content')
            || (! ArtifactPreview::isVegaLite($version->original_filename) && PlotDescription::path($version) === null)
            ? null : dirname($version->disk_path).'/'.self::FILENAME;
    }

    /** The spec the page draws: a Vega-Lite file's, or a figure's compiled plot description, with phiz's theme. */
    public static function spec(DocumentVersion $version): ?array
    {
        return ArtifactPreview::isVegaLite($version->original_filename) ? ArtifactPreview::vegaLiteSpec($version) : PlotDescription::spec($version);
    }

    /** The page's HTML, or null when the spec isn't a chart. */
    public static function render(DocumentVersion $version, bool $dark = false): ?string
    {
        $spec = self::spec($version);
        if ($spec === null) {
            return null;
        }

        return view('documents.chart', [
            'container' => Html::container(self::responsive($spec), ['actions' => false, 'theme' => 'auto', 'config' => ['background' => 'transparent']], ['style' => 'width:100%']),
            'scripts' => Assets::cdn()->scripts(),
            'embedBundle' => self::embedBundle(),
            'dark' => $dark,
        ])->render();
    }

    /** The vendored framework-embed bundle as an inline script body, or an empty string when it is missing. */
    public static function embedBundle(): string
    {
        $source = @file_get_contents(public_path(self::EMBED_BUNDLE));

        return $source === false ? '' : str_ireplace(['</script', '<!--'], ['<\\/script', '<\\!--'], $source);
    }

    /**
     * A single view without a width fills the frame, as in framework-embed. Otherwise
     * Vega-Lite gives each band 20 pixels and a three-bar chart is 60 pixels wide.
     * Composite views keep their own sizes; the page fits a facet's panels to the frame with framework-embed's fitChart().
     *
     * @param  array<string, mixed>  $spec
     * @return array<string, mixed>
     */
    public static function responsive(array $spec): array
    {
        $encoding = is_array($spec['encoding'] ?? null) ? $spec['encoding'] : [];
        if (array_key_exists('width', $spec) || array_intersect(['facet', 'repeat', 'concat', 'hconcat', 'vconcat'], array_keys($spec)) !== []
            || isset($encoding['row']) || isset($encoding['column']) || isset($encoding['facet'])
            || ! (isset($spec['mark']) || isset($spec['layer']))) {
            return $spec;
        }

        return ['width' => 'container', 'autosize' => $spec['autosize'] ?? ['type' => 'fit', 'contains' => 'padding']] + $spec;
    }

    /** Builds and stores the page. False when the version has no chart. */
    public static function store(DocumentVersion $version): bool
    {
        $path = self::path($version);
        $html = $path ? self::render($version) : null;
        if ($html === null) {
            return false;
        }
        if (! Storage::disk($version->disk())->put($path, $html)) {
            return false;
        }
        Cache::forever(self::cacheKey($version), true);

        return true;
    }

    /** Whether the stored page is there, building it first for versions published before pages were stored. */
    public static function ensure(DocumentVersion $version): bool
    {
        if (self::path($version) === null) {
            return false;
        }

        return Cache::get(self::cacheKey($version)) === true || self::store($version);
    }

    private static function cacheKey(DocumentVersion $version): string
    {
        // The bundle's hash, so stored pages are built again when the vendored copy changes
        $bundle = @md5_file(public_path(self::EMBED_BUNDLE)) ?: '';

        return 'artifact-chart-page:v'.self::PAGE_VERSION.':'.substr($bundle, 0, 12).":{$version->id}:".md5($version->disk().':'.$version->disk_path);
    }
}
