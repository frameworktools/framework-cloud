<?php

namespace App\Support;

use App\Models\DocumentVersion;
use DOMDocument;
use DOMElement;
use DOMXPath;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Display copies of a static SVG figure, written beside it when it is published.
 * Plotting libraries paint figures for a white page. The light copy is the figure
 * with its white background removed. The dark copy reads on any dark background,
 * black, charcoal, or dark brown, without knowing which:
 *
 * - Greys and black become a light ink whose opacity is the grey's darkness.
 * - White areas (panels, boxes) become transparent. White drawn over other
 *   marks (separators, gridlines on a grey panel) becomes a dark cut.
 * - Dark colors are lifted in OKLCH, keeping hue and chroma. Pale area fills
 *   become a translucent tint of their hue. Other colors stay.
 *
 * The original stays the download. The copies are served like the original,
 * from the content Worker in its sandbox, so they run nothing. A figure Cloud
 * can't read, or one over MAX_BYTES, keeps only its original.
 */
class DarkFigure
{
    public const LIGHT = 'figure.light.svg';

    public const DARK = 'figure.dark.svg';

    /**
     * The largest SVG given copies. A 1.4 MB ggplot scatter of 9,000 points
     * converts in 0.15 seconds; 8 MB takes about 0.7 seconds and 170 MB of
     * memory, most of it libxml's. Larger SVGs are rare and slow for browsers
     * too, and publishing should stay quick.
     */
    public const MAX_BYTES = 8 * 1024 * 1024;

    /** The most elements converted, so a file of tiny shapes can't run long. */
    public const MAX_ELEMENTS = 300_000;

    /** Ink for greys and black on a dark page. */
    private const INK = [229, 229, 229];

    /** White drawn over other marks becomes a translucent dark cut. */
    private const CUT = [0, 0, 0, 0.5];

    private const PROPERTIES = ['fill', 'stroke', 'stop-color', 'color'];

    /** Elements whose content is not painted as is: a mask's colors are its opacity. */
    private const SKIPPED = ['mask', 'clipPath', 'image', 'filter', 'foreignObject', 'script'];

    private const SVG_NS = 'http://www.w3.org/2000/svg';

    /**
     * Light and dark copies of an SVG, or null when it isn't one Cloud can read.
     *
     * @return array{light: string, dark: string}|null
     */
    public static function convert(string $svg): ?array
    {
        if ($svg === '' || strlen($svg) > self::MAX_BYTES || stripos($svg, '<!ENTITY') !== false) {
            return null;
        }
        $light = self::load($svg);
        if ($light === null) {
            return null;
        }
        [$width, $height] = self::canvasSize($light->documentElement);
        $elements = self::paintedElements($light);
        if ($elements === null) {
            return null;
        }
        self::dropBackground($elements, $width, $height);
        $lightSvg = $light->saveXML();

        // The dark copy starts from the light one, without the background
        $dark = self::load($lightSvg);
        $elements = $dark ? self::paintedElements($dark) : null;
        if ($lightSvg === false || $elements === null) {
            return null;
        }
        foreach ($elements as $element) {
            foreach (self::PROPERTIES as $property) {
                $value = self::colorOf($element, $property);
                $rgba = $value === null ? null : self::parse($value);
                if ($rgba !== null) {
                    self::setProperty($element, $property, self::css(self::darken($rgba, $property, $element)));
                }
            }
        }
        // svglite's text has no fill and would draw in the default black
        foreach ($elements as $element) {
            if ($element->localName === 'text' && self::colorOf($element, 'fill') === null && ! self::inheritsFill($element)) {
                self::setProperty($element, 'fill', self::css([...self::INK, 1.0]));
            }
        }
        foreach ($dark->getElementsByTagNameNS(self::SVG_NS, 'style') as $style) {
            $style->textContent = self::darkenStylesheet($style->textContent);
        }
        $darkSvg = $dark->saveXML();

        return $darkSvg === false ? null : ['light' => $lightSvg, 'dark' => $darkSvg];
    }

    /** Where a version's copy is stored, or null when the version is not a single SVG figure. */
    public static function path(DocumentVersion $version, string $theme): ?string
    {
        if (! in_array($theme, ['light', 'dark'], true) || $version->isBundle() || ! $version->disk_path
            || ! str_ends_with($version->disk_path, '/content') || ArtifactEmbed::contentType($version) !== 'image/svg+xml') {
            return null;
        }

        return dirname($version->disk_path).'/'.($theme === 'light' ? self::LIGHT : self::DARK);
    }

    /**
     * Writes both copies beside the figure. Never throws: a figure without
     * copies shows its original, as before.
     */
    public static function store(DocumentVersion $version): bool
    {
        $light = self::path($version, 'light');
        if ($light === null) {
            return false;
        }
        try {
            $disk = Storage::disk($version->disk());
            if ($disk->size($version->disk_path) > self::MAX_BYTES) {
                Log::info('An SVG figure is too large for display copies; it shows as published.', ['version_id' => $version->id]);
                Cache::forever(self::cacheKey($version), false);

                return false;
            }
            $copies = self::convert((string) $disk->get($version->disk_path));
            if ($copies === null) {
                Log::warning('An SVG figure could not be read for display copies; it shows as published.', ['version_id' => $version->id]);
                Cache::forever(self::cacheKey($version), false);

                return false;
            }
            if (! $disk->put($light, $copies['light']) || ! $disk->put(self::path($version, 'dark'), $copies['dark'])) {
                $disk->delete([$light, self::path($version, 'dark')]);

                return false;
            }
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        Cache::forever(self::cacheKey($version), true);

        return true;
    }

    /** Whether the version has stored copies. Checked in storage once, then remembered. */
    public static function has(DocumentVersion $version): bool
    {
        $dark = self::path($version, 'dark');
        if ($dark === null || ! $version->exists || ($version->document->driver ?? 'cloud') !== 'cloud') {
            return false;
        }
        $known = Cache::get(self::cacheKey($version));
        if (is_bool($known)) {
            return $known;
        }
        try {
            $has = Storage::disk($version->disk())->exists($dark);
        } catch (Throwable $e) {
            report($e);

            return false;
        }
        Cache::forever(self::cacheKey($version), $has);

        return $has;
    }

    /** Forgets what has() remembered, after copies are written or removed outside store(). */
    public static function forget(DocumentVersion $version): void
    {
        Cache::forget(self::cacheKey($version));
    }

    private static function cacheKey(DocumentVersion $version): string
    {
        return "artifact-figure-copies:{$version->id}:".md5($version->disk().':'.$version->disk_path);
    }

    // ---- Rules ----

    /**
     * A color as the dark copy paints it.
     *
     * @param  array{0: float, 1: float, 2: float, 3: float}  $color
     * @return array{0: float, 1: float, 2: float, 3: float}
     */
    public static function darken(array $color, string $property, ?DOMElement $element): array
    {
        [$r, $g, $b, $a] = $color;
        if (max($r, $g, $b) - min($r, $g, $b) <= 4) {
            $grey = ($r + $g + $b) / 3;
            if ($grey >= 250) {
                // A white panel or box disappears, as it did on a white page; white over other marks becomes a cut
                if ($property === 'fill' && $element !== null && self::isRectangle($element)) {
                    return [0, 0, 0, 0.0];
                }

                return [self::CUT[0], self::CUT[1], self::CUT[2], round(self::CUT[3] * $a, 3)];
            }

            return [...self::INK, round((1 - $grey / 255) * $a, 3)];
        }
        [$lightness, $chroma, $hue] = self::toOklch($r, $g, $b);
        if ($lightness < 0.6) {
            // A dark color lifts so it reads on a dark page: navy becomes a clear blue
            $lightness = 0.6 + (0.6 - $lightness) * 0.5;
        } elseif ($lightness > 0.82 && $property === 'fill' && $element !== null && self::isArea($element)) {
            // A pale area fill (a strip, a band, a ribbon) becomes a tint as faint on a dark page as on white
            return [...self::fromOklchInGamut(0.8, $chroma, $hue), round(min(1, (1 - $lightness) * 1.6) * $a, 3)];
        } else {
            return $color;
        }

        return [...self::fromOklchInGamut($lightness, $chroma, $hue), $a];
    }

    /**
     * Colors in a stylesheet, which has no element to judge: greys become ink
     * and dark colors lift. White stays, since it can't be told from a panel.
     */
    private static function darkenStylesheet(string $css): string
    {
        return (string) preg_replace_callback(
            '/(?<![\w-])(fill|stroke|stop-color|color)(\s*:\s*)(#[0-9a-fA-F]{3,8}|rgba?\([^)]*\)|black|white)/i',
            function (array $m): string {
                $rgba = self::parse($m[3]);
                if ($rgba === null || ($rgba[0] >= 250 && $rgba[1] >= 250 && $rgba[2] >= 250)) {
                    return $m[0];
                }

                return $m[1].$m[2].self::css(self::darken($rgba, strtolower($m[1]), null));
            },
            $css,
        );
    }

    /**
     * Removes the first painted shape when it is white and covers the canvas.
     *
     * @param  list<DOMElement>  $elements
     */
    private static function dropBackground(array $elements, float $width, float $height): void
    {
        foreach ($elements as $element) {
            if (! in_array($element->localName, ['rect', 'path'], true)) {
                continue;
            }
            $fill = self::colorOf($element, 'fill');
            if ($fill === null) {
                continue;
            }
            if (self::isWhite($fill) && self::coversCanvas($element, $width, $height)) {
                self::setProperty($element, 'fill', 'none');
                $stroke = self::colorOf($element, 'stroke');
                if ($stroke !== null && self::isWhite($stroke)) {
                    self::setProperty($element, 'stroke', 'none');
                }

                return;
            }
            if ($fill !== 'none') {
                return;
            }
        }
    }

    // ---- SVG ----

    private static function load(string $svg): ?DOMDocument
    {
        $previous = libxml_use_internal_errors(true);
        try {
            $document = new DOMDocument;
            $document->preserveWhiteSpace = true;
            // No network, no entity substitution, no DTD loading
            $loaded = $document->loadXML($svg, LIBXML_NONET | LIBXML_COMPACT);
            $root = $document->documentElement;
            if (! $loaded || $root === null || $root->localName !== 'svg' || $document->doctype?->entities->length) {
                return null;
            }

            return $document;
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
    }

    /**
     * The elements whose colors are converted, in document order, or null when
     * there are too many.
     *
     * @return list<DOMElement>|null
     */
    private static function paintedElements(DOMDocument $document): ?array
    {
        $skipped = implode(' or ', array_map(fn ($name) => "ancestor-or-self::*[local-name()='{$name}']", self::SKIPPED));
        $elements = [];
        foreach ((new DOMXPath($document))->query("//*[not({$skipped})]") ?: [] as $element) {
            if (count($elements) >= self::MAX_ELEMENTS) {
                return null;
            }
            if ($element instanceof DOMElement) {
                $elements[] = $element;
            }
        }

        return $elements;
    }

    /** @return array{0: float, 1: float} */
    private static function canvasSize(DOMElement $root): array
    {
        $box = preg_split('/[\s,]+/', trim($root->getAttribute('viewBox'))) ?: [];
        if (count($box) === 4) {
            return [(float) $box[2], (float) $box[3]];
        }

        return [(float) $root->getAttribute('width'), (float) $root->getAttribute('height')];
    }

    /** @return array<string, string> */
    private static function styles(DOMElement $element): array
    {
        $out = [];
        foreach (explode(';', $element->getAttribute('style')) as $declaration) {
            if (! str_contains($declaration, ':')) {
                continue;
            }
            [$key, $value] = array_map('trim', explode(':', $declaration, 2));
            $out[strtolower($key)] = $value;
        }

        return $out;
    }

    private static function colorOf(DOMElement $element, string $property): ?string
    {
        $styles = self::styles($element);
        if (isset($styles[$property])) {
            return strtolower($styles[$property]);
        }

        return $element->hasAttribute($property) ? strtolower(trim($element->getAttribute($property))) : null;
    }

    private static function setProperty(DOMElement $element, string $property, string $value): void
    {
        $styles = self::styles($element);
        if (! isset($styles[$property])) {
            $element->setAttribute($property, $value);

            return;
        }
        $styles[$property] = $value;
        $element->setAttribute('style', implode('; ', array_map(fn ($key, $v) => "{$key}: {$v}", array_keys($styles), $styles)));
    }

    private static function inheritsFill(DOMElement $element): bool
    {
        for ($parent = $element->parentNode; $parent instanceof DOMElement; $parent = $parent->parentNode) {
            if (self::colorOf($parent, 'fill') !== null) {
                return true;
            }
        }

        return false;
    }

    /** A filled shape rather than a line or glyph: a rectangle, polygon, circle, or closed path. */
    private static function isArea(DOMElement $element): bool
    {
        if (in_array($element->localName, ['rect', 'polygon', 'circle', 'ellipse'], true)) {
            return true;
        }

        return $element->localName === 'path' && preg_match('/[zZ]\s*$/', trim($element->getAttribute('d'))) === 1;
    }

    /** A rect, or an axis-aligned box drawn as a path of at most five points. */
    private static function isRectangle(DOMElement $element): bool
    {
        if ($element->localName === 'rect') {
            return true;
        }
        if ($element->localName !== 'path') {
            return false;
        }
        $d = trim($element->getAttribute('d'));

        return preg_match('/^[MLHVZmlhvz0-9.\s,\-eE]+$/', $d) === 1 && preg_match_all('/[MLHVmlhv]/', $d) <= 5;
    }

    private static function coversCanvas(DOMElement $element, float $width, float $height): bool
    {
        if ($element->localName === 'rect') {
            $w = trim($element->getAttribute('width'));
            $h = trim($element->getAttribute('height'));
            if ($w === '100%' && $h === '100%') {
                return true;
            }

            return abs((float) $element->getAttribute('x')) < 1 && abs((float) $element->getAttribute('y')) < 1
                && (float) $w >= $width * 0.98 && (float) $h >= $height * 0.98;
        }
        if (! self::isRectangle($element)) {
            return false;
        }
        preg_match_all('/-?\d*\.?\d+(?:[eE][-+]?\d+)?/', $element->getAttribute('d'), $m);
        $numbers = array_map('floatval', $m[0]);
        if (count($numbers) < 4) {
            return false;
        }
        $xs = $ys = [];
        for ($i = 0; $i + 1 < count($numbers); $i += 2) {
            $xs[] = $numbers[$i];
            $ys[] = $numbers[$i + 1];
        }

        return max($xs) - min($xs) >= $width * 0.98 && max($ys) - min($ys) >= $height * 0.98;
    }

    // ---- Color ----

    private static function isWhite(string $value): bool
    {
        $color = self::parse($value);

        return $color !== null && $color[3] > 0.99 && min($color[0], $color[1], $color[2]) >= 250;
    }

    /**
     * A CSS color as [r, g, b, alpha], or null for none, currentColor, and forms left alone.
     *
     * @return array{0: float, 1: float, 2: float, 3: float}|null
     */
    public static function parse(string $value): ?array
    {
        $value = strtolower(trim($value));
        if ($value === 'white') {
            return [255.0, 255.0, 255.0, 1.0];
        }
        if ($value === 'black') {
            return [0.0, 0.0, 0.0, 1.0];
        }
        if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])([0-9a-f])?$/', $value, $m)) {
            return [(float) hexdec($m[1].$m[1]), (float) hexdec($m[2].$m[2]), (float) hexdec($m[3].$m[3]), isset($m[4]) ? hexdec($m[4].$m[4]) / 255 : 1.0];
        }
        if (preg_match('/^#([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})([0-9a-f]{2})?$/', $value, $m)) {
            return [(float) hexdec($m[1]), (float) hexdec($m[2]), (float) hexdec($m[3]), isset($m[4]) ? hexdec($m[4]) / 255 : 1.0];
        }
        $number = '([\d.]+%?)';
        if (preg_match("/^rgba?\\(\\s*{$number}[\\s,]+{$number}[\\s,]+{$number}(?:[\\s,\\/]+{$number})?\\s*\\)$/", $value, $m)) {
            $channel = fn (string $v) => max(0.0, min(255.0, round(str_ends_with($v, '%') ? (float) $v * 2.55 : (float) $v, 3)));
            $alpha = isset($m[4]) ? (str_ends_with($m[4], '%') ? (float) $m[4] / 100 : (float) $m[4]) : 1.0;

            return [$channel($m[1]), $channel($m[2]), $channel($m[3]), max(0.0, min(1.0, $alpha))];
        }

        return null;
    }

    /** @param  array{0: float, 1: float, 2: float, 3: float}  $color */
    public static function css(array $color): string
    {
        [$r, $g, $b, $a] = array_map(fn ($v) => (float) $v, $color);
        if ($a >= 0.999) {
            return sprintf('#%02x%02x%02x', (int) round($r), (int) round($g), (int) round($b));
        }

        return sprintf('rgba(%d, %d, %d, %s)', (int) round($r), (int) round($g), (int) round($b), rtrim(rtrim(number_format($a, 3, '.', ''), '0'), '.') ?: '0');
    }

    private static function linear(float $c): float
    {
        $c /= 255;

        return $c <= 0.04045 ? $c / 12.92 : (($c + 0.055) / 1.055) ** 2.4;
    }

    private static function gamma(float $c): float
    {
        $c = $c <= 0.0031308 ? 12.92 * $c : 1.055 * (max(0, $c) ** (1 / 2.4)) - 0.055;

        return $c * 255;
    }

    /** @return array{0: float, 1: float, 2: float} Lightness, chroma, and hue in radians */
    public static function toOklch(float $r, float $g, float $b): array
    {
        [$r, $g, $b] = [self::linear($r), self::linear($g), self::linear($b)];
        $l = (0.4122214708 * $r + 0.5363325363 * $g + 0.0514459929 * $b) ** (1 / 3);
        $m = (0.2119034982 * $r + 0.6806995451 * $g + 0.1073969566 * $b) ** (1 / 3);
        $s = (0.0883024619 * $r + 0.2817188376 * $g + 0.6299787005 * $b) ** (1 / 3);
        $lightness = 0.2104542553 * $l + 0.7936177850 * $m - 0.0040720468 * $s;
        $a = 1.9779984951 * $l - 2.4285922050 * $m + 0.4505937099 * $s;
        $bb = 0.0259040371 * $l + 0.7827717662 * $m - 0.8086757660 * $s;

        return [$lightness, sqrt($a * $a + $bb * $bb), atan2($bb, $a)];
    }

    /** @return array{0: float, 1: float, 2: float} */
    private static function fromOklch(float $lightness, float $chroma, float $hue): array
    {
        [$a, $b] = [$chroma * cos($hue), $chroma * sin($hue)];
        $l = ($lightness + 0.3963377774 * $a + 0.2158037573 * $b) ** 3;
        $m = ($lightness - 0.1055613458 * $a - 0.0638541728 * $b) ** 3;
        $s = ($lightness - 0.0894841775 * $a - 1.2914855480 * $b) ** 3;

        return [
            self::gamma(4.0767416621 * $l - 3.3077115913 * $m + 0.2309699292 * $s),
            self::gamma(-1.2684380046 * $l + 2.6097574011 * $m - 0.3413193965 * $s),
            self::gamma(-0.0041960863 * $l - 0.7034186147 * $m + 1.7076147010 * $s),
        ];
    }

    /**
     * An OKLCH color in sRGB, its chroma reduced until it fits.
     *
     * @return array{0: float, 1: float, 2: float}
     */
    public static function fromOklchInGamut(float $lightness, float $chroma, float $hue): array
    {
        $rgb = self::fromOklch($lightness, $chroma, $hue);
        for ($i = 0; $i < 40 && (min($rgb) < -0.5 || max($rgb) > 255.5); $i++) {
            $chroma *= 0.92;
            $rgb = self::fromOklch($lightness, $chroma, $hue);
        }

        return array_map(fn ($v) => (float) round(max(0, min(255, $v))), $rgb);
    }
}
