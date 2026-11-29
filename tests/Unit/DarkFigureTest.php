<?php

namespace Tests\Unit;

use App\Support\DarkFigure;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The light and dark display copies of a static SVG figure. */
class DarkFigureTest extends TestCase
{
    private const NS = 'xmlns="http://www.w3.org/2000/svg"';

    /** An SVG of 100 by 50 with these elements. */
    private static function svg(string $body, string $attributes = 'viewBox="0 0 100 50"'): string
    {
        return '<?xml version="1.0" encoding="UTF-8"?><svg '.self::NS.' '.$attributes.'>'.$body.'</svg>';
    }

    /** The element with this id in a copy. */
    private static function find(string $svg, string $id): \DOMElement
    {
        $document = new DOMDocument;
        $document->loadXML($svg);
        $element = (new DOMXPath($document))->query("//*[@id='{$id}']")->item(0);
        self::assertInstanceOf(\DOMElement::class, $element, "No element {$id}.");

        return $element;
    }

    /** A property's value on an element, from its style or its attribute. */
    private static function property(string $svg, string $id, string $property): ?string
    {
        $element = self::find($svg, $id);
        if (preg_match('/(?:^|;)\s*'.preg_quote($property, '/').'\s*:\s*([^;]+)/', $element->getAttribute('style'), $m)) {
            return trim($m[1]);
        }

        return $element->hasAttribute($property) ? $element->getAttribute($property) : null;
    }

    private static function dark(string $body): string
    {
        $copies = DarkFigure::convert(self::svg('<rect width="100%" height="100%" style="fill: #FFFFFF"/>'.$body));
        self::assertNotNull($copies);

        return $copies['dark'];
    }

    // ---- Background ----

    public function test_svglite_s_full_canvas_background_is_removed_from_both_copies(): void
    {
        $copies = DarkFigure::convert(self::svg("<rect id='bg' width='100%' height='100%' style='stroke: none; fill: #FFFFFF;'/><rect id='panel' x='10' y='10' width='20' height='20' style='fill: #EBEBEB'/>"));

        $this->assertSame('none', self::property($copies['light'], 'bg', 'fill'));
        $this->assertSame('none', self::property($copies['dark'], 'bg', 'fill'));
        // Only the background changes in the light copy
        $this->assertSame('#EBEBEB', self::property($copies['light'], 'panel', 'fill'));
    }

    public function test_matplotlib_s_background_path_is_removed(): void
    {
        $copies = DarkFigure::convert(self::svg('<g id="patch_1"><path id="bg" d="M 0 50 L 100 50 L 100 0 L 0 0 z" style="fill: #ffffff"/></g>'));

        $this->assertSame('none', self::property($copies['light'], 'bg', 'fill'));
    }

    public function test_stata_s_first_rect_loses_its_white_fill_and_stroke(): void
    {
        $copies = DarkFigure::convert(self::svg('<rect id="bg" x="0.00" y="0.00" width="4320.00" height="2160.00" style="fill:#FFFFFF;stroke:#FFFFFF;stroke-width:4.32"/>', 'viewBox="0 0 4320 2160"'));

        $this->assertSame('none', self::property($copies['light'], 'bg', 'fill'));
        $this->assertSame('none', self::property($copies['light'], 'bg', 'stroke'));
        $this->assertSame('4.32', self::property($copies['light'], 'bg', 'stroke-width'));
    }

    public function test_a_figure_whose_first_shape_is_not_a_white_canvas_keeps_it(): void
    {
        $small = DarkFigure::convert(self::svg('<rect id="box" x="10" y="10" width="20" height="20" fill="#ffffff"/>'));
        $colored = DarkFigure::convert(self::svg('<rect id="bg" width="100%" height="100%" fill="#336699"/><rect id="later" width="100%" height="100%" fill="#ffffff"/>'));

        $this->assertSame('#ffffff', self::property($small['light'], 'box', 'fill'));
        $this->assertSame('#336699', self::property($colored['light'], 'bg', 'fill'));
        $this->assertSame('#ffffff', self::property($colored['light'], 'later', 'fill'));
    }

    // ---- Greys ----

    public function test_black_becomes_opaque_light_ink(): void
    {
        $dark = self::dark('<line id="axis" x1="0" x2="10" y1="0" y2="0" stroke="#000000"/><path id="glyph" d="M0 0L1 1" fill="black"/>');

        $this->assertSame('#e5e5e5', self::property($dark, 'axis', 'stroke'));
        $this->assertSame('#e5e5e5', self::property($dark, 'glyph', 'fill'));
    }

    public function test_a_grey_becomes_ink_as_transparent_as_the_grey_is_light(): void
    {
        $dark = self::dark('<line id="grid" style="stroke: #EBEBEB"/><line id="mid" stroke="rgb(128, 128, 128)"/><line id="faint" stroke="#00000080"/>');

        $this->assertSame('rgba(229, 229, 229, 0.078)', self::property($dark, 'grid', 'stroke'));
        $this->assertSame('rgba(229, 229, 229, 0.498)', self::property($dark, 'mid', 'stroke'));
        // Its own alpha multiplies in
        $this->assertSame('rgba(229, 229, 229, 0.502)', self::property($dark, 'faint', 'stroke'));
    }

    public function test_a_white_panel_disappears_and_white_over_marks_becomes_a_cut(): void
    {
        $dark = self::dark('<rect id="panel" x="1" y="1" width="5" height="5" fill="#fff"/><path id="box" d="M 1 1 L 5 1 L 5 5 L 1 5 Z" fill="#ffffff"/>'
            .'<line id="separator" stroke="#FFFFFF"/><text id="label" fill="white">7</text><polyline id="soft" stroke="rgba(255, 255, 255, 0.5)"/>');

        $this->assertSame('rgba(0, 0, 0, 0)', self::property($dark, 'panel', 'fill'));
        $this->assertSame('rgba(0, 0, 0, 0)', self::property($dark, 'box', 'fill'));
        $this->assertSame('rgba(0, 0, 0, 0.5)', self::property($dark, 'separator', 'stroke'));
        $this->assertSame('rgba(0, 0, 0, 0.5)', self::property($dark, 'label', 'fill'));
        $this->assertSame('rgba(0, 0, 0, 0.25)', self::property($dark, 'soft', 'stroke'));
    }

    // ---- Colors ----

    public function test_a_dark_color_lifts_keeping_its_hue(): void
    {
        $dark = self::dark('<line id="navy" stroke="#1f3a5f"/>');
        $navy = DarkFigure::parse('#1f3a5f');
        $lifted = DarkFigure::parse((string) self::property($dark, 'navy', 'stroke'));

        [$l0, , $h0] = DarkFigure::toOklch(...array_slice($navy, 0, 3));
        [$l1, , $h1] = DarkFigure::toOklch(...array_slice($lifted, 0, 3));
        $this->assertEqualsWithDelta(0.6 + (0.6 - $l0) * 0.5, $l1, 0.01);
        $this->assertEqualsWithDelta($h0, $h1, 0.05);
    }

    public function test_a_lifted_color_stays_in_gamut(): void
    {
        $dark = self::dark('<line id="blue" stroke="#0000ff"/>');

        $this->assertMatchesRegularExpression('/^#[0-9a-f]{6}$/', (string) self::property($dark, 'blue', 'stroke'));
        [$lightness] = DarkFigure::toOklch(...array_slice(DarkFigure::parse((string) self::property($dark, 'blue', 'stroke')), 0, 3));
        $this->assertGreaterThan(0.6, $lightness);
    }

    public function test_a_pale_area_fill_becomes_a_translucent_tint(): void
    {
        $dark = self::dark('<rect id="strip" x="0" y="0" width="10" height="2" style="fill:#E5DAA5"/><polygon id="band" fill="#dbe9f6"/><line id="pale-line" stroke="#dbe9f6"/>');

        $strip = DarkFigure::parse((string) self::property($dark, 'strip', 'fill'));
        [$lightness] = DarkFigure::toOklch(...array_slice(DarkFigure::parse('#E5DAA5'), 0, 3));
        $this->assertEqualsWithDelta(0.8, DarkFigure::toOklch(...array_slice($strip, 0, 3))[0], 0.01);
        $this->assertEqualsWithDelta(min(1, (1 - $lightness) * 1.6), $strip[3], 0.002);
        $this->assertLessThan(1, DarkFigure::parse((string) self::property($dark, 'band', 'fill'))[3]);
        // A pale line is not an area: it stays
        $this->assertSame('#dbe9f6', self::property($dark, 'pale-line', 'stroke'));
    }

    public function test_a_mid_color_stays(): void
    {
        $dark = self::dark('<line id="orange" stroke="#de8f05"/><path id="green" d="M0 0L1 1" fill="#029e73"/>');

        $this->assertSame('#de8f05', self::property($dark, 'orange', 'stroke'));
        $this->assertSame('#029e73', self::property($dark, 'green', 'fill'));
    }

    // ---- Color forms ----

    public function test_color_forms_parse(): void
    {
        $this->assertSame([255.0, 255.0, 255.0, 1.0], DarkFigure::parse('white'));
        $this->assertSame([0.0, 0.0, 0.0, 1.0], DarkFigure::parse(' BLACK '));
        $this->assertSame([255.0, 0.0, 0.0, 1.0], DarkFigure::parse('#f00'));
        $this->assertEqualsWithDelta(0.533, DarkFigure::parse('#f008')[3], 0.001);
        $this->assertSame([18.0, 52.0, 86.0, 1.0], DarkFigure::parse('#123456'));
        $this->assertEqualsWithDelta(0.5, DarkFigure::parse('#12345680')[3], 0.01);
        $this->assertSame([1.0, 2.0, 3.0, 1.0], DarkFigure::parse('rgb(1, 2, 3)'));
        $this->assertSame([1.0, 2.0, 3.0, 0.4], DarkFigure::parse('rgba(1,2,3,0.4)'));
        $this->assertSame([1.0, 2.0, 3.0, 0.4], DarkFigure::parse('rgb(1 2 3 / 0.4)'));
        $this->assertSame([255.0, 127.5, 0.0, 0.5], DarkFigure::parse('rgb(100%, 50%, 0%, 50%)'));
        foreach (['none', 'currentColor', 'url(#gradient)', 'transparent', 'hsl(0, 0%, 0%)', 'inherit'] as $other) {
            $this->assertNull(DarkFigure::parse($other), $other);
        }
    }

    public function test_current_color_none_and_paint_servers_are_left_alone(): void
    {
        $dark = self::dark('<path id="a" d="M0 0" fill="currentColor" stroke="none"/><rect id="b" fill="url(#g)"/>');

        $this->assertSame('currentColor', self::property($dark, 'a', 'fill'));
        $this->assertSame('none', self::property($dark, 'a', 'stroke'));
        $this->assertSame('url(#g)', self::property($dark, 'b', 'fill'));
    }

    public function test_gradient_stops_are_converted(): void
    {
        $dark = self::dark('<defs><linearGradient id="g"><stop id="s1" offset="0" stop-color="#000000"/><stop id="s2" offset="1" style="stop-color: #1f3a5f; stop-opacity: 1"/></linearGradient></defs>');

        $this->assertSame('#e5e5e5', self::property($dark, 's1', 'stop-color'));
        $this->assertNotSame('#1f3a5f', self::property($dark, 's2', 'stop-color'));
        $this->assertSame('1', self::property($dark, 's2', 'stop-opacity'));
    }

    public function test_the_color_property_is_converted(): void
    {
        $dark = self::dark('<g id="g" color="#000"><path d="M0 0" fill="currentColor"/></g>');

        $this->assertSame('#e5e5e5', self::property($dark, 'g', 'color'));
    }

    public function test_images_masks_and_clip_paths_are_left_alone(): void
    {
        $dark = self::dark('<mask id="m"><rect id="mask-rect" width="10" height="10" fill="#ffffff"/></mask>'
            .'<clipPath id="c"><rect id="clip-rect" width="10" height="10" fill="#000000"/></clipPath>'
            .'<image id="img" href="data:image/png;base64,AAAA" fill="#000000" width="5" height="5"/>');

        $this->assertSame('#ffffff', self::property($dark, 'mask-rect', 'fill'));
        $this->assertSame('#000000', self::property($dark, 'clip-rect', 'fill'));
        $this->assertSame('#000000', self::property($dark, 'img', 'fill'));
        $this->assertSame('data:image/png;base64,AAAA', self::find($dark, 'img')->getAttribute('href'));
    }

    public function test_other_style_declarations_survive(): void
    {
        $dark = self::dark('<line id="l" style="stroke-width: 1.07; stroke: #000000; stroke-linecap: butt;"/>');

        $this->assertSame('1.07', self::property($dark, 'l', 'stroke-width'));
        $this->assertSame('butt', self::property($dark, 'l', 'stroke-linecap'));
    }

    // ---- Text ----

    public function test_svglite_text_without_a_fill_gets_the_ink(): void
    {
        $dark = self::dark('<text id="bare">Weight</text><g fill="#ff0000"><text id="inherits">x</text></g><text id="own" fill="#000">y</text>');

        $this->assertSame('#e5e5e5', self::property($dark, 'bare', 'fill'));
        $this->assertNull(self::property($dark, 'inherits', 'fill'));
        $this->assertSame('#e5e5e5', self::property($dark, 'own', 'fill'));
    }

    public function test_stylesheet_greys_and_dark_colors_convert_and_white_stays(): void
    {
        $dark = self::dark('<style id="css">.svglite line { fill: none; stroke: #000000; } .w { fill: #ffffff; color: #1f3a5f }</style>');

        $css = self::find($dark, 'css')->textContent;
        $this->assertStringContainsString('stroke: #e5e5e5', $css);
        $this->assertStringContainsString('fill: none', $css);
        $this->assertStringContainsString('fill: #ffffff', $css);
        $this->assertStringNotContainsString('#1f3a5f', $css);
    }

    // ---- Untrusted input ----

    public function test_input_cloud_cannot_read_gets_no_copies(): void
    {
        $this->assertNull(DarkFigure::convert(''));
        $this->assertNull(DarkFigure::convert('<svg '.self::NS.'><rect'));
        $this->assertNull(DarkFigure::convert('<html><body/></html>'));
        $this->assertNull(DarkFigure::convert('not xml at all'));
    }

    public function test_entities_are_refused(): void
    {
        $laughs = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY a "aaaaaaaaaa"><!ENTITY b "&a;&a;&a;&a;&a;&a;&a;&a;&a;&a;">]><svg '.self::NS.'><text>&b;</text></svg>';
        $external = '<?xml version="1.0"?><!DOCTYPE svg [<!ENTITY x SYSTEM "file:///etc/passwd">]><svg '.self::NS.'><text>&x;</text></svg>';

        $this->assertNull(DarkFigure::convert($laughs));
        $this->assertNull(DarkFigure::convert($external));
    }

    public function test_an_external_dtd_is_not_fetched(): void
    {
        $svg = '<?xml version="1.0"?><!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://127.0.0.1:9/svg11.dtd"><svg '.self::NS.' viewBox="0 0 1 1"><path d="M0 0" fill="#000"/></svg>';

        $copies = DarkFigure::convert($svg);
        $this->assertNotNull($copies);
        $this->assertStringContainsString('#e5e5e5', $copies['dark']);
    }

    public function test_an_svg_over_the_size_cap_gets_no_copies(): void
    {
        $this->assertNull(DarkFigure::convert(self::svg(str_repeat(' ', DarkFigure::MAX_BYTES))));
    }

    public function test_scripts_and_links_pass_through_unchanged(): void
    {
        // The copies are served in the same sandbox as the original, so they carry nothing it doesn't
        $copies = DarkFigure::convert(self::svg('<a id="link" href="https://example.com"><path d="M0 0" fill="#000"/></a><script id="s">alert(1)</script>'));

        $this->assertSame('https://example.com', self::find($copies['dark'], 'link')->getAttribute('href'));
        $this->assertSame('alert(1)', self::find($copies['dark'], 's')->textContent);
    }

    // ---- Published figures ----

    /** @return array<string, array{string}> */
    public static function figures(): array
    {
        return array_combine(
            ['R prior lines', 'R intercept priors', 'Python density', 'Stata strips'],
            [['r-fig-prior-lines.svg'], ['r-fig-intercept-priors.svg'], ['py-cell07-1.svg'], ['stata-06.svg']],
        );
    }

    #[DataProvider('figures')]
    public function test_published_figures_get_readable_copies(string $name): void
    {
        $original = (string) file_get_contents(dirname(__DIR__)."/fixtures/figures/{$name}");
        $copies = DarkFigure::convert($original);
        $this->assertNotNull($copies);

        // The light copy differs from the original only in its background: a white fill, and in Stata a white stroke
        $light = $this->colors($copies['light']);
        $changed = array_diff_assoc($this->colors($original), $light);
        $this->assertSame(count($this->colors($original)), count($light));
        $this->assertContains(count($changed), [1, 2]);
        foreach ($changed as $index => $value) {
            $this->assertSame([255.0, 255.0, 255.0, 1.0], DarkFigure::parse($value));
            $this->assertSame('none', $light[$index]);
        }

        // Every color in the dark copy reads on a dark page: light ink, a cut, a tint, or a color lifted to L ≥ 0.6
        foreach ($this->colors($copies['dark']) as $value) {
            if ($value === 'none' || ($rgba = DarkFigure::parse($value)) === null) {
                continue;
            }
            [$r, $g, $b, $a] = $rgba;
            $ink = $r === 229.0 && $g === 229.0 && $b === 229.0;
            $cut = $r === 0.0 && $g === 0.0 && $b === 0.0 && $a <= 0.5;
            $lightness = DarkFigure::toOklch($r, $g, $b)[0];
            $this->assertTrue($ink || $cut || $lightness >= 0.59 || ($a < 1 && $lightness >= 0.79), "{$name}: {$value} is too dark for a dark page.");
        }
        $this->assertStringNotContainsString('#000000', strtolower($copies['dark']));
    }

    /**
     * Every fill, stroke, stop-color, and color value in an SVG, in order.
     *
     * @return list<string>
     */
    private function colors(string $svg): array
    {
        preg_match_all('/(?<![\w-])(?:fill|stroke|stop-color|color)\s*(?::\s*|=\s*[\'"])(#[0-9a-fA-F]{3,8}|rgba?\([^)]*\)|none|white|black)/', $svg, $m);

        return $m[1];
    }
}
