@php
    $examples = [
        [
            'title' => 'Publish a plot',
            'r' => "library(framework)\nlibrary(ggplot2)\nscaffold()\n\npenguins <- data_read(\"inputs.raw.penguins\")\n\nplot <- ggplot(penguins, aes(flipper_length_mm,\n                             body_mass_g, color = species)) +\n  geom_point() +\n  labs(x = \"Flipper length (mm)\", y = \"Body mass (g)\") +\n  theme_classic()\n\npublish(plot, slug = \"flipper-and-mass\")",
            'python' => "import framework as fw\nimport seaborn as sns\nfw.scaffold()\n\npenguins = fw.data_read(\"inputs.raw.penguins\")\n\nplot = sns.scatterplot(\n    penguins, x=\"flipper_length_mm\",\n    y=\"body_mass_g\", hue=\"species\"\n)\nplot.set(xlabel=\"Flipper length (mm)\", ylabel=\"Body mass (g)\")\nsns.despine()\nfw.publish(plot, slug=\"flipper-and-mass\")",
            'stata' => "fw_project\nfw_use inputs.raw.penguins, clear\ndestring body_mass_g flipper_length_mm, replace force\nencode species, generate(species_id)\n\nseparate body_mass_g, by(species_id) veryshortlabel\nscatter body_mass_g? flipper_length_mm, ///\n    ytitle(\"Body mass (g)\") xtitle(\"Flipper length (mm)\")\n\nlocal file \"\$fw_outputs_figures/flipper-and-mass.svg\"\ngraph export \"`file'\", replace\nfw_publish \"`file'\", slug(flipper-and-mass)",
        ],
        [
            'title' => 'Publish a model',
            'description' => 'Project packages and functions load through scaffold().',
            'r' => "library(framework)\nscaffold()\n\n# Read cataloged data\npenguins <- data_read(\"inputs.raw.penguins\")\n\n# Fit a model\nmodel <- lm(body_mass_g ~ flipper_length_mm + species,\n            data = penguins)\n\n# Publish it\npublish(model, slug = \"penguin-body-mass\")",
            'python' => "import framework as fw\nimport statsmodels.formula.api as smf\nfw.scaffold()\n\n# Read cataloged data\npenguins = fw.data_read(\"inputs.raw.penguins\")\n\n# Fit a model\nformula = \"body_mass_g ~ flipper_length_mm + species\"\nmodel = smf.ols(formula, data=penguins).fit()\n\n# Publish it\nfw.publish(model, slug=\"penguin-body-mass\")",
            'stata' => "fw_project\n\n// Read cataloged data\nfw_use inputs.raw.penguins, clear\ndestring body_mass_g flipper_length_mm, replace force\nencode species, generate(species_id)\n\n// Fit a model\nregress body_mass_g flipper_length_mm i.species_id\n\n// Publish it\nfw_publish, estimates slug(penguin-body-mass)",
            'cli' => 'fw project bootstrap',
        ],
        ['title' => 'Read and save cataloged data', 'description' => 'Project packages, helper functions, and settings at the start of each analysis.', 'r' => "library(framework)\nscaffold()\n\n# Read a cataloged dataset; its hash is recorded\npenguins <- data_read(\"inputs.raw.penguins\")\n\n# Add body mass in kilograms\nanalysis <- transform(penguins, body_mass_kg = body_mass_g / 1000)\n\n# Save it to the catalog under a new name\ndata_save(analysis, \"inputs.final.analysis\")\ndata_info(\"inputs.final.analysis\")", 'python' => "import framework as fw\nfw.scaffold()\n\n# Read a cataloged dataset; its hash is recorded\npenguins = fw.data_read(\"inputs.raw.penguins\")\n\n# Add body mass in kilograms\nanalysis = penguins.assign(body_mass_kg=penguins[\"body_mass_g\"] / 1000)\n\n# Save it to the catalog under a new name\nfw.data_save(analysis, \"inputs.final.analysis\")\nfw.data_info(\"inputs.final.analysis\")", 'cli' => 'fw project bootstrap', 'stata' => "fw_project\n\n// Read a cataloged dataset; its checksum is checked\nfw_use inputs.raw.penguins, clear\n\n// Add body mass in kilograms\ndestring body_mass_g, replace force\ngenerate body_mass_kg = body_mass_g / 1000\n\n// Save it under a new name; fw_save records\n// its SHA-256 checksum and datasignature\nfw_save inputs.final.analysis"],
        ['title' => 'Publish a searchable results table', 'description' => 'Interactive tables and versioned outputs on Cloud, Pages, a folder, or object storage.', 'r' => "library(framework)\nscaffold()\n\nresults <- data.frame(\n  group = c(\"Control\", \"Treatment\"),\n  estimate = c(1.24, 1.87),\n  std_error = c(0.11, 0.13)\n)\n\n# Publish a searchable table with its own link\npublish(results, slug = \"study-results\",\n        title = \"Study results\",\n        description = \"Estimates by group\")", 'python' => "import framework as fw\nimport pandas as pd\nfw.scaffold()\n\nresults = pd.DataFrame({\n    \"group\": [\"Control\", \"Treatment\"],\n    \"estimate\": [1.24, 1.87],\n    \"std_error\": [0.11, 0.13],\n})\n\n# Publish a searchable table with its own link\nfw.publish(results, slug=\"study-results\",\n           title=\"Study results\")", 'cli' => 'fw publish results.csv --to cloud', 'stata' => "fw_project\n\nclear\ninput str9 group estimate std_error\n\"Control\"   1.24 0.11\n\"Treatment\" 1.87 0.13\nend\n\n// Publish a searchable table with its own link\nlocal file \"\$fw_outputs_tables/study-results.csv\"\nexport delimited \"`file'\", replace\nfw_publish \"`file'\", slug(study-results) ///\n    title(\"Study results\")"],
        ['title' => 'Query a named database connection', 'description' => 'Named connections and query helpers. Credentials stay in environment variables.', 'r' => "library(framework)\nscaffold()\n\n# study_db is set in settings/connections.yml\nmeasurements <- db_query(\n  \"SELECT species, island, body_mass_g\n     FROM field_measurements\n    WHERE year >= 2008\",\n  \"study_db\"\n)\n\n# Save the result to the catalog\ndata_save(measurements, \"inputs.raw.measurements\")", 'python' => "import framework as fw\nfw.scaffold()\n\n# study_db is set in settings/connections.yml\nmeasurements = fw.db_query(\n    \"\"\"SELECT species, island, body_mass_g\n         FROM field_measurements\n        WHERE year >= 2008\"\"\",\n    \"study_db\",\n)\n\n# Save the result to the catalog\nfw.data_save(measurements, \"inputs.raw.measurements\")", 'cli' => 'fw project status', 'stata' => "// The Stata package does not query databases.\n// Run the query in R or Python and save it\n// with data_save(), or use Stata's odbc.\n\nfw_project\n\n// Load the saved result by name; fw_use checks\n// its checksum against the last record\nfw_use inputs.raw.measurements, clear\n\nsummarize body_mass_g\ntabulate species island"],
        ['title' => 'Log inputs and verify file integrity', 'description' => 'File fingerprints, read records, and integrity checks alongside your analysis.', 'r' => "library(framework)\nscaffold()\n\n# Add a file to the data catalog and lock it\ndata_add(\"inputs/raw/penguins.csv\", locked = TRUE)\n\n# Reading records the file's hash\npenguins <- data_read(\"inputs.raw.penguins\")\n\n# Later, check that the file has not changed\ndata_verify(\"inputs.raw.penguins\")\ndata_info(\"inputs.raw.penguins\")", 'python' => "import framework as fw\nfw.scaffold()\n\n# Add a file to the data catalog and lock it\nfw.data_add(\"inputs/raw/penguins.csv\", locked=True)\n\n# Reading records the file's hash\npenguins = fw.data_read(\"inputs.raw.penguins\")\n\n# Later, check that the file has not changed\nfw.data_verify(\"inputs.raw.penguins\")\nfw.data_info(\"inputs.raw.penguins\")", 'cli' => 'fw project status', 'stata' => "fw_project\n\n// fw_use computes the file's SHA-256 checksum\n// and compares it with the last record\nfw_use inputs.raw.penguins, clear\n\n// After loading, it compares Stata's datasignature\ndescribe, short\n\n// fw_save records new checksums for the\n// analysis dataset\nfw_save inputs.final.analysis"],
    ];
    $highlight = fn (string $code) => \App\Support\ExampleCode::highlight($code);
    // Stata joins the tabs once its docs are listed, like the hero text.
    $languages = ['r' => 'R', 'python' => 'Python'] + (isset(\App\Support\Docs\Products::listed()['stata']) ? ['stata' => 'Stata'] : []);
    $group = 'inline-flex rounded-[9px] bg-slate-100/60 p-[3px] ring-1 ring-inset ring-slate-900/5 dark:bg-white/5 dark:ring-white/5';
    $toggle = 'cursor-pointer rounded-[7px] px-2.5 py-[5px] text-xs font-medium text-slate-500 transition-colors hover:text-slate-950 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-sky-500 aria-pressed:bg-white aria-pressed:text-slate-900 aria-pressed:shadow-[0_1px_2px_rgb(15_23_42/0.08),0_0_0_1px_rgb(15_23_42/0.04)] dark:text-slate-400 dark:hover:text-white dark:aria-pressed:bg-slate-700/60 dark:aria-pressed:text-white dark:aria-pressed:shadow-[0_1px_2px_rgb(0_0_0/0.16),inset_0_0_0_1px_rgb(255_255_255/0.05)] sm:px-3 sm:text-[13px]';
@endphp
<div data-landing-demo role="region" aria-roledescription="carousel" aria-label="Framework examples" class="min-w-0 overflow-hidden rounded-xl bg-white text-slate-900 ring-1 ring-slate-900/10 dark:bg-slate-900 dark:text-white dark:ring-white/15">
    <div class="flex items-center gap-2 border-b border-slate-900/10 px-4 py-4 sm:px-6 dark:border-white/10">
        <x-heroicon-o-chart-bar class="size-5 shrink-0 text-sky-600 max-sm:hidden dark:text-sky-400" />
        <strong data-demo-title class="text-sm font-semibold">{{ $examples[0]['title'] }}</strong>
    </div>
    <div class="flex flex-wrap items-center justify-between gap-2 px-3 py-3 sm:px-6">
        <div class="{{ $group }}" aria-label="Example view">
            @foreach (['code' => 'Code', 'results' => 'Output', 'files' => 'Project files'] as $view => $label)
                <button type="button" data-demo-view="{{ $view }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" class="{{ $toggle }}">{{ $label }}</button>
            @endforeach
        </div>
        <div role="tablist" aria-label="Example language" class="{{ $group }}">
            @foreach ($languages as $language => $label)
                <button data-demo-language="{{ $language }}" id="demo-language-{{ $language }}" role="tab" aria-controls="demo-code" aria-selected="{{ $language === 'r' ? 'true' : 'false' }}" tabindex="{{ $language === 'r' ? '0' : '-1' }}" type="button" class="{{ $toggle }} aria-selected:bg-white aria-selected:text-slate-900 aria-selected:shadow-sm dark:aria-selected:bg-slate-700 dark:aria-selected:text-white">{{ $label }}</button>
            @endforeach
        </div>
    </div>
    <div data-demo-view-panel="code" id="demo-code" role="tabpanel" aria-labelledby="demo-language-r" class="mx-3 mb-3 grid overflow-hidden rounded-lg bg-terminal text-white sm:mx-6">
        @foreach ($examples as $example)
            <section data-demo-slide="{{ $loop->index }}" aria-roledescription="slide" aria-label="{{ $example['title'] }}" @unless ($loop->first) hidden @endunless class="min-w-0 [grid-area:1/1]">
                @foreach (array_keys($languages) as $language)
                    <pre data-demo-code="{{ $language }}" @unless ($language === 'r') hidden @endunless tabindex="0" class="focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-sky-500 h-77 overflow-auto p-3 font-mono text-[11px] leading-[18px] whitespace-pre-wrap sm:py-4 sm:pl-2 sm:text-xs sm:leading-5 xl:text-[13px] xl:leading-[21px]"><code>{!! $highlight($example[$language]) !!}</code></pre>
                @endforeach
            </section>
        @endforeach
    </div>
    <x-landing-results :languages="$languages" :group="$group" :toggle="$toggle" />
    @php
        $projectKeys = ['r' => 'R', 'py' => 'Python'] + (isset($languages['stata']) ? ['stata' => 'Stata'] : []);
        $projectFiles = [];
        $projectPanels = [];
        $examplePaths = [];
        $outputs = [
            'outputs/tables/study-results.csv' => file_get_contents(resource_path('examples/homepage/study-results.csv')),
            'outputs/tables/penguin-integrity.csv' => file_get_contents(resource_path('examples/homepage/penguin-integrity.csv')),
        ];
        foreach ($projectKeys as $key => $label) {
            $files = \App\Support\LandingProject::files($key) + $outputs;
            $projectPanels[$key] = ['label' => $label, 'path' => 'AGENTS.md', 'code' => $files['AGENTS.md']];
            if ($key === 'stata') {
                $files['do/measurements.do'] = $examples[4]['stata'];
            }
            $plotPath = match ($key) { 'py' => 'scripts/plot.py', 'stata' => 'do/plot.do', default => 'scripts/plot.R' };
            $files[$plotPath] = $examples[0][$key === 'py' ? 'python' : $key];
            // One starting file per example. Stata reads the saved measurements.
            $examplePaths[$key] = [
                $plotPath,
                match ($key) { 'py' => 'pyproject.toml', 'stata' => 'master.do', default => 'settings.yml' },
                'settings/data.yml',
                'outputs/tables/study-results.csv',
                $key === 'stata' ? 'do/measurements.do' : 'settings/connections.yml',
                'outputs/tables/penguin-integrity.csv',
            ];
            $shown = $key === 'stata' ? ['settings.yml', 'settings.do'] : ['settings.yml', 'notebooks/report.qmd', 'functions/data_prep.'.($key === 'py' ? 'py' : 'R')];
            $projectFiles[$key] = array_intersect_key($files, array_flip([...$examplePaths[$key], ...$shown]));
        }
    @endphp
    <div data-demo-view-panel="files" data-example-paths="{{ json_encode($examplePaths) }}" hidden class="mx-3 mb-3 h-77 overflow-hidden rounded-lg bg-terminal text-slate-100 sm:mx-6">
        <x-landing-editor :panels="$projectPanels" :files="$projectFiles" :embedded="true" :priority="['settings.yml', 'pyproject.toml', 'master.do', 'settings/', 'do/', 'outputs/']" title="Hero project" />
    </div>
    <div class="flex flex-wrap items-center justify-between gap-1 border-t border-slate-900/10 px-3 py-3 sm:px-6 dark:border-white/10">
        <span class="text-xs text-slate-500 dark:text-slate-400">{{ isset($languages['stata']) ? 'R, Python, and Stata examples' : 'R and Python examples' }}</span>
        <div class="flex shrink-0 items-center gap-0.5">
            <button type="button" data-demo-previous aria-label="Previous example" class="rounded-md p-1 text-slate-500 hover:bg-slate-100 hover:text-slate-950 dark:text-slate-400 dark:hover:bg-white/10 dark:hover:text-white"><x-heroicon-m-chevron-left class="size-4" /></button>
            @foreach ($examples as $example)
                <button type="button" data-demo-select="{{ $loop->index }}" aria-label="{{ $example['title'] }}" aria-pressed="{{ $loop->first ? 'true' : 'false' }}" class="group flex h-6 min-w-6 items-center justify-center"><span class="h-1.5 w-1.5 rounded-full bg-slate-300 transition-all group-hover:bg-slate-400 group-aria-pressed:w-5 group-aria-pressed:bg-sky-600 dark:bg-slate-600 dark:group-aria-pressed:bg-sky-400"></span></button>
            @endforeach
            <button type="button" data-demo-next aria-label="Next example" class="rounded-md p-1 text-slate-500 hover:bg-slate-100 hover:text-slate-950 dark:text-slate-400 dark:hover:bg-white/10 dark:hover:text-white"><x-heroicon-m-chevron-right class="size-4" /></button>
            <button type="button" data-demo-pause aria-label="Pause examples" aria-pressed="false" class="group ml-1 rounded-md p-1 text-slate-500 hover:bg-slate-100 hover:text-slate-950 dark:text-slate-400 dark:hover:bg-white/10 dark:hover:text-white"><x-heroicon-m-pause class="size-4 group-aria-pressed:hidden" /><x-heroicon-m-play class="hidden size-4 group-aria-pressed:block" /></button>
        </div>
    </div>
    <p class="sr-only" data-demo-status aria-live="off">{{ $examples[0]['title'] }} example</p>
</div>
