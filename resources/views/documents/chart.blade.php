<!DOCTYPE html>
<html lang="en" @class(['dark' => $dark])>
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="color-scheme" content="light dark">
    <title>Chart</title>
    <script>if (new URLSearchParams(location.search).has('dark')) document.documentElement.classList.add('dark');</script>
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
        // On a dark page, literal greys an author set on marks (a grey90 band, black text) become the text color at
        // the opacity that keeps their light-page contrast. framework-embed's darkLiteralColors() does it; phiz's own
        // dark theme already covers the config, so only marks and encodings change when the spec has one.
        Phiz.embed = function (element, spec, options) {
            var lift = window.FrameworkEmbed && window.FrameworkEmbed.darkLiteralColors;
            if (lift && options && options.theme === 'dark') {
                var variant = spec.usermeta && spec.usermeta.phiz && spec.usermeta.phiz.dark;
                spec = lift(spec, getComputedStyle(document.body).color, { config: !variant });
            }
            return window.vegaEmbed(element, spec, options);
        };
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
