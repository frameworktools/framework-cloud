<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $piece->name }} · {{ $kindName }} · {{ config('app.name') }}</title>
    @php
        $pieceUrl = route('pieces.public', $piece->public_key);
        $pieceDescription = \App\Support\Seo::describe($piece->description)
            ?? 'A Framework '.strtolower($kindName).($piece->owner ? ' by '.$piece->owner->name : '').'. Add it to a blueprint in Framework Cloud.';
    @endphp
    <x-share-meta :title="$piece->name.' · '.$kindName.' · Framework'" :description="$pieceDescription" :canonical="$pieceUrl"
        :noindex="$piece->visibility !== 'public' && ! $piece->isSystem()"
        :schema="[\App\Support\Seo::organization(), [
            '@type' => 'CreativeWork',
            '@id' => $pieceUrl.'#piece',
            'name' => $piece->name,
            'alternateName' => $piece->handle,
            'description' => $pieceDescription,
            'url' => $pieceUrl,
            'genre' => $kindName,
            'version' => (string) $piece->latestVersion->version,
            'author' => $piece->isSystem() ? ['@id' => \App\Support\Seo::home().'#organization'] : \App\Support\Seo::person($piece->owner),
            'dateModified' => \App\Support\Seo::date($piece->updated_at),
            'isAccessibleForFree' => true,
        ]]" />
    <x-theme-script />
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-full bg-white text-slate-900 dark:bg-slate-950 dark:text-slate-100">
<header class="border-b border-slate-800/10 dark:border-white/15">
    <div class="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-3 px-6 py-4">
        <a href="{{ config('app.url') }}" class="inline-flex items-center gap-2 text-sm font-semibold tracking-tight"><img src="{{ asset('images/logo-80.webp') }}" alt="" width="73" height="80" class="h-6 w-auto">Framework <span class="font-normal text-slate-400">/ {{ $kindName }}</span></a>
        <div class="flex items-center gap-3"><x-present-link :target="$piece" :title="$piece->name" /><x-theme-toggle /></div>
    </div>
</header>
<main class="mx-auto max-w-4xl px-6 py-10">
    <p class="text-sm text-slate-500 dark:text-slate-400">{{ $piece->handle }} · version {{ $piece->latestVersion->version }}@if ($piece->owner) · by {{ $piece->owner->name }}@endif</p>
    <h1 class="mt-2 text-3xl font-semibold tracking-tight">{{ $piece->name }}</h1>
    @if ($piece->description)<p class="mt-4 max-w-3xl whitespace-pre-line text-lg text-slate-600 dark:text-slate-300">{{ $piece->description }}</p>@endif

    <section class="mt-10" aria-labelledby="use-title">
        <h2 id="use-title" class="text-base font-medium">{{ $kindName }} use</h2>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Copy it to your Framework Cloud account to edit it and add it to your blueprints.</p>
        @auth
            <form method="POST" action="{{ $forkUrl }}" class="mt-3">
                @csrf
                @if ($linkKey)<input type="hidden" name="key" value="{{ $linkKey }}">@endif
                <button type="submit" class="inline-flex rounded-md bg-sky-700 px-4 py-2 text-sm font-medium text-white hover:bg-sky-800">Copy and edit</button>
            </form>
        @else
            <a href="{{ route('login') }}" class="mt-3 inline-flex rounded-md bg-sky-700 px-4 py-2 text-sm font-medium text-white hover:bg-sky-800">Sign in to copy</a>
        @endauth
    </section>

    <hr class="my-10 border-slate-800/10 dark:border-white/15">

    <section aria-labelledby="contents-title">
        <h2 id="contents-title" class="text-base font-medium">{{ $kindName }} contents</h2>
        @if ($summary)
            <dl class="mt-3 divide-y divide-slate-800/5 text-sm dark:divide-white/10">
                @foreach ($summary as $section)
                    <div class="grid gap-1 py-3 sm:grid-cols-[12rem_1fr] sm:gap-6">
                        <dt class="font-medium text-slate-800 dark:text-slate-200">{{ $section['label'] }}</dt>
                        <dd class="font-mono text-slate-600 dark:text-slate-300">{{ implode(', ', $section['items']) }}</dd>
                    </div>
                @endforeach
            </dl>
        @else
            <p class="mt-3 text-sm text-slate-500 dark:text-slate-400">This {{ strtolower($kindName) }} is empty.</p>
        @endif
    </section>
</main>
<footer class="mx-auto max-w-4xl px-6 pb-10 text-xs text-slate-500 dark:text-slate-400">Published with Framework Cloud</footer>
</body>
</html>
