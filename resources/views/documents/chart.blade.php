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
    {{-- phiz's loader fits a facet's panels to the frame and, on a dark page, mixes literal greys from the background set above --}}
</head>
<body>
    {!! $container !!}
    <script>
        // Tell the page how tall the chart is. The page checks that the message comes from this frame.
        new ResizeObserver(() => parent.postMessage({ chartHeight: document.documentElement.scrollHeight }, '*')).observe(document.body);
    </script>
</body>
</html>
