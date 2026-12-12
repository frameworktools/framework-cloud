<!DOCTYPE html>
<html lang="{{ str_replace('_', '-', app()->getLocale()) }}">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    {{-- The signed-in app and the sign-in forms. Public pages are Blade views. --}}
    <meta name="robots" content="noindex">
    <link rel="icon" type="image/svg+xml" href="/images/brick-icon.svg">
    <x-theme-script />
    {{-- The page's own chunk too, so it loads alongside app.js instead of after it --}}
    @vite(['resources/css/app.css', 'resources/js/app.js', ...\App\Support\PageChunk::for($page['component'] ?? null)])
    @inertiaHead
</head>
<body class="bg-white text-slate-900 antialiased dark:bg-slate-950 dark:text-slate-100">
    @inertia
</body>
</html>
