<!DOCTYPE html>
<html lang="en" class="h-full">
<head>
    <meta charset="utf-8"><meta name="viewport" content="width=device-width, initial-scale=1">
    <title>{{ $skill->name }} · Skill · {{ config('app.name') }}</title>
    @php
        $skillUrl = route('skills.public', $skill->public_key);
        $skillDescription = \App\Support\Seo::describe($skill->summary ?? $skill->description)
            ?? 'A Framework agent skill'.($skill->owner ? ' by '.$skill->owner->name : '').'.';
    @endphp
    <x-share-meta :title="$skill->name.' · Skill · Framework'" :description="$skillDescription" :canonical="$skillUrl"
        :noindex="$skill->visibility !== 'public' && ! $skill->isSystem()"
        :schema="[\App\Support\Seo::organization(), [
            '@type' => 'CreativeWork',
            '@id' => $skillUrl.'#skill',
            'name' => $skill->name,
            'alternateName' => $skill->handle,
            'description' => $skillDescription,
            'url' => $skillUrl,
            'genre' => 'Agent skill',
            'version' => (string) $skill->latestVersion->version,
            'author' => $skill->isSystem() ? ['@id' => \App\Support\Seo::home().'#organization'] : \App\Support\Seo::person($skill->owner),
            'dateModified' => \App\Support\Seo::date($skill->updated_at),
            'isAccessibleForFree' => true,
        ]]" />
    <x-theme-script />
    @vite(['resources/css/app.css'])
</head>
<body class="min-h-full bg-white text-slate-900 dark:bg-slate-950 dark:text-slate-100">
<header class="border-b border-slate-800/10 dark:border-white/15">
    <div class="mx-auto flex max-w-4xl flex-wrap items-center justify-between gap-3 px-6 py-4">
        <a href="{{ config('app.url') }}" class="inline-flex items-center gap-2 text-sm font-semibold tracking-tight"><img src="{{ asset('images/logo-80.webp') }}" alt="" width="73" height="80" class="h-6 w-auto">Framework <span class="font-normal text-slate-400">/ Skill</span></a>
        <div class="flex items-center gap-3"><x-present-link :target="$skill" :title="$skill->name" /><x-theme-toggle /></div>
    </div>
</header>
<main class="mx-auto max-w-4xl px-6 py-10">
    <p class="text-sm text-slate-500 dark:text-slate-400">{{ $skill->handle }} · version {{ $skill->latestVersion->version }}@if ($skill->owner) · by {{ $skill->owner->name }}@endif</p>
    <h1 class="mt-2 text-3xl font-semibold tracking-tight">{{ $skill->name }}</h1>
    @if ($skill->summary)<p class="mt-4 max-w-3xl whitespace-pre-line text-lg text-slate-600 dark:text-slate-300">{{ $skill->summary }}</p>@endif

    <section class="mt-10" aria-labelledby="use-title">
        <h2 id="use-title" class="text-base font-medium">Skill use</h2>
        <p class="mt-1 text-sm text-slate-500 dark:text-slate-400">Open it in Framework Cloud to copy and edit it, or to add it to a blueprint.</p>
        <a href="{{ $appUrl }}" class="mt-3 inline-flex rounded-md bg-sky-700 px-4 py-2 text-sm font-medium text-white hover:bg-sky-800">Open in Framework Cloud</a>
    </section>

    <hr class="my-10 border-slate-800/10 dark:border-white/15">

    @if (count($languages) > 1)
        <nav class="mb-6 flex gap-6 border-b border-slate-800/10 dark:border-white/15" aria-label="Language">
            @foreach ($languages as $lang)
                <a href="?language={{ $lang }}" @if ($lang === $language) aria-current="page" @endif
                    class="-mb-px border-b-2 px-1 pb-2 text-sm font-medium {{ $lang === $language ? 'border-sky-700 text-sky-700 dark:border-sky-400 dark:text-sky-400' : 'border-transparent text-slate-500 hover:text-slate-800 dark:text-slate-400 dark:hover:text-white' }}">{{ \App\Models\Project::LANGUAGE_NAMES[$lang] ?? $lang }}</a>
            @endforeach
        </nav>
    @endif

    <section aria-labelledby="agent-title" class="max-w-[70ch]">
        <h2 id="agent-title" class="text-base font-medium">Agent instructions</h2>
        <p class="mt-1 text-sm leading-relaxed text-slate-600 dark:text-slate-400">{{ $skill->descriptions()[$language] ?? $skill->description }}</p>
    </section>
    <article class="skill-prose mt-8">{!! $html !!}</article>
</main>
<footer class="mx-auto max-w-4xl px-6 pb-10 text-xs text-slate-500 dark:text-slate-400">Published with Framework Cloud</footer>
</body>
</html>
