<!DOCTYPE html>
<html lang="en" class="scroll-smooth">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Framework: Structured workflows for statistics and data science</title>
    <link rel="icon" type="image/svg+xml" href="/images/brick-icon.svg">
    <x-share-meta :canonical="\App\Support\Seo::home()" :schema="[
        \App\Support\Seo::organization(),
        \App\Support\Seo::website(),
        [
            '@type' => 'SoftwareApplication',
            'name' => 'Framework',
            'url' => \App\Support\Seo::home(),
            'description' => 'Structured workflows for statistics and data science in R, Python, and Stata, with a command-line tool and a cloud service for projects and published artifacts.',
            'applicationCategory' => 'DeveloperApplication',
            'operatingSystem' => 'macOS, Linux, Windows',
            'offers' => ['@type' => 'Offer', 'price' => '0', 'priceCurrency' => 'USD'],
            'publisher' => ['@id' => \App\Support\Seo::home().'#organization'],
        ],
    ]" />
    <x-theme-script />
    @vite(['resources/css/app.css'])
</head>
<body class="landing-page bg-white text-slate-900 antialiased dark:bg-slate-950 dark:text-slate-100">
    <a href="#content" class="sr-only rounded-md bg-white px-4 py-2 text-sm font-medium text-slate-900 shadow-lg ring-1 ring-slate-900/10 focus:not-sr-only focus:fixed focus:top-3 focus:left-3 focus:z-[100] dark:bg-slate-800 dark:text-white">Skip to content</a>



    <div class="landing-hero relative overflow-x-clip border-b border-sky-900/10 text-slate-900 dark:border-white/10 dark:text-slate-50">
    <div class="pointer-events-none absolute inset-0 bg-[radial-gradient(40%_60%_at_85%_20%,rgba(255,255,255,0.9),transparent_70%),radial-gradient(30%_45%_at_65%_75%,rgba(255,255,255,0.7),transparent_70%)] dark:hidden"></div>
    <svg aria-hidden="true" class="pointer-events-none absolute inset-0 size-full text-sky-900 opacity-[0.085] dark:text-sky-200 dark:opacity-[0.08] [mask-image:radial-gradient(ellipse_75%_25%_at_50%_27%,#0005_40%,black)] lg:[mask-image:radial-gradient(ellipse_22rem_18rem_at_max(26%,calc(50%_-_20rem))_50%,#0005_40%,black)]">
        <defs>
            {{-- Bisect each brick as the pattern approaches the curves. Keep the bottom three rows square. --}}
            <pattern id="hero-bricks" patternUnits="userSpaceOnUse" y="100%" width="88" height="88">
                <path d="M0 .5H88 M0 44.5H88 M.5 0V44 M44.5 44V88" fill="none" stroke="currentColor" shape-rendering="crispEdges" />
            </pattern>
            <pattern id="hero-divisions" patternUnits="userSpaceOnUse" y="100%" width="88" height="88">
                <path d="M44.5 0V44 M.5 44V88" stroke="currentColor" shape-rendering="crispEdges" />
            </pattern>
        </defs>
        <rect width="100%" height="100%" fill="url(#hero-bricks)" />
        <rect width="100%" height="100%" fill="url(#hero-divisions)" class="[mask-image:linear-gradient(to_top,black_132px,transparent_62%)]" />
    </svg>
    <x-site-header overlay />

    <section id="content" tabindex="-1" class="relative focus:outline-none" aria-labelledby="hero-title">
        <x-landing-sketches />
        <div class="relative mx-auto grid max-w-7xl items-center gap-12 px-6 pt-14 pb-28 sm:pt-16 lg:pb-32 lg:grid-cols-[1fr_1.05fr] lg:gap-14">
            <div data-hero-copy class="min-w-0">
                {{-- The last line opens on statistics and data science, then shows the applied fields in random order and loops (landing-hero.js); readers and reduced motion get the opener only --}}
                <h1 id="hero-title" class="text-[clamp(1.4rem,calc((100vw_-_3rem)/11.8),2.25rem)] font-semibold leading-[1.06] tracking-tight sm:text-[2.75rem] lg:text-[2.4rem] xl:text-5xl">
                    {{-- Sized so neither line wraps in the hero column --}}
                    <span class="whitespace-nowrap">Structured workflows for</span>
                    <span class="sr-only">statistics and data science</span>
                    <span data-hero-words aria-hidden="true" class="grid overflow-hidden pb-[0.08em] text-sky-600 dark:text-sky-300">
                        @foreach (['statistics and data science', 'biostatistics', 'econometrics', 'epidemiology', 'bioinformatics', 'psychometrics', 'social statistics'] as $i => $word)
                            <span data-hero-word @class(['[grid-area:1/1] whitespace-nowrap transition duration-500 ease-out', 'translate-y-full opacity-0' => $i > 0])>{{ $word }}</span>
                        @endforeach
                    </span>
                </h1>
                <p class="mt-6 max-w-xl text-lg leading-relaxed text-slate-700 dark:text-slate-200">Framework gives every {{ isset(\App\Support\Docs\Products::listed()['stata']) ? 'R, Python, and Stata' : 'R and Python' }} project a proven structure and built-in data safeguards, with conventions ready for AI agents if you use them. Framework Cloud can start projects, publish results, and share them on popular media platforms.</p>
                @php
                    // The tools a visitor can use without Cloud, each linking to its docs site
                    $tools = collect([
                        'r' => ['R package', 'icon-lang-r'],
                        'py' => ['Python package', 'icon-lang-python'],
                        'stata' => ['Stata package', 'icon-lang-stata'],
                        'cli' => ['CLI tool', 'heroicon-o-command-line'],
                    ])->only(array_keys(\App\Support\Docs\Products::listed()));
                @endphp
                <div class="mt-8 flex flex-wrap items-center gap-3">
                    <a href="{{ auth()->check() ? route('dashboard') : route('register') }}" class="rounded-md bg-sky-700 px-5 py-2.5 font-medium text-white hover:bg-sky-800 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-sky-500">{{ auth()->check() ? 'Open dashboard' : 'Create a Framework Cloud account' }}</a>
                    <a href="{{ route('guide') }}" class="rounded-md py-2.5 font-medium text-slate-700 hover:bg-white/50 max-sm:pl-1 max-sm:hover:bg-transparent max-sm:hover:underline sm:px-4 dark:text-slate-200 dark:hover:bg-white/5">Read the docs <span aria-hidden="true">&rarr;</span></a>
                </div>
                <nav aria-label="Framework tools" class="mt-6 flex flex-wrap gap-x-5 gap-y-2 text-sm">
                    @foreach ($tools as $product => [$name, $icon])
                        <a href="{{ \App\Support\Docs\Products::publicUrl($product) }}" class="group inline-flex items-center gap-1.5 font-medium text-slate-600 hover:text-slate-950 dark:text-slate-400 dark:hover:text-white"><x-dynamic-component :component="$icon" class="size-4 shrink-0 text-slate-500 dark:text-slate-400 group-hover:text-slate-800 dark:group-hover:text-slate-200" />{{ $name }}</a>
                    @endforeach
                </nav>
            </div>
            <div class="min-w-0 rounded-xl shadow-panel-deep dark:shadow-panel-deep-dark"><x-landing-demo /></div>
        </div>
    </section>
    </div>

    <main class="mx-auto max-w-6xl px-6">
        <x-landing-practices />
        <span id="features"></span><span id="structure"></span>
        <x-landing-setup />
        <x-landing-workflow />
        <span id="copy"></span><span id="environments"></span>
        <x-landing-platform />
        <x-landing-agents />
        <x-landing-ai />
        <x-landing-cloud />
        <x-landing-start />
    </main>

    <x-site-footer />
    <script type="application/json" id="landing-project-sources">@json(\App\Support\LandingProject::sources())</script>

</body>
</html>
