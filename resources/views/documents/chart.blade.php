<!DOCTYPE html>
<html lang="en" @class(['dark' => $dark])>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>Chart</title>
    <script>
        (function () {
            var params = new URLSearchParams(location.search);
            if (params.has('dark')) document.documentElement.classList.add('dark');
            // The page's card behind the frame, so a dark page's literal greys mix from it as they would on the page
            var background = params.get('bg') || '';
            if (/^(#[0-9a-f]{6}|rgb\(\d{1,3}, \d{1,3}, \d{1,3}\))$/i.test(background)) document.documentElement.style.background = background;
        })();
    </script>
    <style>
        /* A frame whose color scheme differs from the page's gets an opaque canvas; match it so the frame stays transparent */
        html { color-scheme: light; }
        html.dark { color-scheme: dark; }
        /* phiz's dark text color; literal greys in the chart's marks are drawn in it */
        html.dark body { color: #E4E4E7; }
        html, body { margin: 0; background: transparent; font-family: 'Instrument Sans', ui-sans-serif, system-ui, sans-serif; }
        body { padding: 8px; }
        [data-phiz-view] { display: flex; justify-content: center; }
    </style>
    {!! $scripts !!}
    <script>{!! $embedBundle !!}</script>
    <script>
        // On a dark page, literal greys an author set on marks (a grey90 band, black text, white separators) mix the
        // card's background (passed as bg) toward the text color, keeping their light-page contrast. framework-embed's darkLiteralColors() does it; phiz's own
        // dark theme already covers the config, so only marks and encodings change when the spec has one.
        // A faceted chart's panels share the frame's width through framework-embed's fitChart(), which sizes them,
        // draws, measures, and corrects once; it redraws when the frame's width changes. Other charts draw as given.
        (function () {
            var fitted = null;

            function draw(element, spec, options, width) {
                var fit = window.FrameworkEmbed && window.FrameworkEmbed.fitChart;
                if (!fit || !(width > 0)) return window.vegaEmbed(element, spec, options);
                return Promise.resolve(fit(window.vegaEmbed, element, spec, options, width)).then(function (result) {
                    if (fitted && fitted.result && fitted.element !== element) fitted.result.finalize();
                    fitted = result && result.fitted ? { element: element, spec: spec, options: options, width: width, result: result } : null;
                    return result;
                });
            }

            function frameWidth(element) {
                var box = element.closest('[data-phiz]');
                return box ? box.clientWidth : 0;
            }

            Phiz.embed = function (element, spec, options) {
                var lift = window.FrameworkEmbed && window.FrameworkEmbed.darkLiteralColors;
                if (lift && options && options.theme === 'dark') {
                    var variant = spec.usermeta && spec.usermeta.phiz && spec.usermeta.phiz.dark;
                    spec = lift(spec, getComputedStyle(document.body).color, { config: !variant, background: getComputedStyle(document.documentElement).backgroundColor });
                }
                return draw(element, spec, options, frameWidth(element));
            };

            var timer = null;
            window.addEventListener('resize', function () {
                clearTimeout(timer);
                timer = setTimeout(function () {
                    if (!fitted || !fitted.element.isConnected) return;
                    var width = frameWidth(fitted.element);
                    if (Math.abs(width - fitted.width) < 1) return;
                    var previous = fitted;
                    previous.result.finalize();
                    previous.element.textContent = '';
                    draw(previous.element, previous.spec, previous.options, width);
                }, 250);
            });
        })();
    </script>
</head>
<body>
    {!! $container !!}
    <script>
        // Tell the page how tall the chart is. The page checks that the message comes from this frame.
        new ResizeObserver(() => parent.postMessage({ chartHeight: document.documentElement.scrollHeight }, '*')).observe(document.body);
    </script>
</body>
</html>
