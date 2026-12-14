@props(['languages', 'group', 'toggle'])
@php
    // The examples account hosts the shared outputs. Plots and fitted models
    // differ by language, and the R model has two published versions.
    $project = 'https://framework.pub/@examples/penguin-study';
    $model = $project.'/penguin-body-mass';
    $link = 'inline-flex items-center gap-1 text-[13px] font-medium text-sky-700 hover:underline underline-offset-4 dark:text-sky-300';
    $tables = [
        2 => ['penguin-analysis', 'Penguin body mass in kilograms', ['species', 'bill_length_mm', 'body_mass_kg']],
        3 => ['study-results', 'Study results', ['group', 'estimate', 'std_error']],
        4 => ['field-measurements', 'Field measurements since 2008', ['species', 'island', 'body_mass_g']],
        5 => ['penguin-integrity', 'Penguin data verification', null],
    ];
@endphp
<div data-demo-view-panel="results" hidden class="h-80">
    <div data-output="0" class="mx-3 flex h-full flex-col items-center justify-evenly sm:mx-6">
        <div data-chart class="relative w-full max-w-[436px]">
            <div class="w-full rounded-lg border border-slate-900/10 bg-white p-2 sm:p-2.5 dark:border-white/10">
                <img class="aspect-[5/3] w-full" alt="Heavier penguins tend to have longer flippers.">
            </div>
            <div data-tip hidden class="pointer-events-none absolute rounded-md bg-slate-950 px-2 py-1 text-xs text-white shadow-lg"></div>
        </div>
        @foreach ($languages as $key => $label)
            <a data-plot-link="{{ $key }}" @unless ($loop->first) hidden @endunless href="{{ \App\Console\Commands\HomepageExampleCommand::projectUrl($model, $key) }}/flipper-and-mass" target="_blank" rel="noopener" class="h-11 {{ $link }}">View on Framework Cloud <x-heroicon-m-arrow-top-right-on-square class="size-4" /></a>
        @endforeach
    </div>
    <div data-output="1" hidden class="mx-3 mb-3 flex h-77 flex-col overflow-hidden rounded-lg border border-slate-900/10 text-[11px] sm:mx-6 sm:text-[13px] dark:border-white/10">
        @foreach ($languages as $key => $label)
            @foreach ($key === 'r' ? ['r1' => 'penguin-model-v1.json', 'r2' => 'penguin-model-v2.json'] : [$key => "$key/penguin-model.json"] as $fit => $file)
                @php
                    $artifact = json_decode(file_get_contents(resource_path("examples/homepage/$file")), true);
                    $coefficients = collect($artifact['tables'])->firstWhere('role', 'coefficients');
                @endphp
                <div data-model-table="{{ $fit }}" @if ($fit !== 'r2') hidden @endif class="flex-1 overflow-auto">
                    <table class="h-full w-full text-right whitespace-nowrap tabular-nums">
                        <caption class="sr-only">{{ $label }} model coefficients</caption>
                        <thead class="bg-slate-50 dark:bg-slate-800">
                            <tr class="h-11">
                                <th scope="col" class="px-1.5 sm:px-3 text-left font-bold">Term</th>
                                <th scope="col" class="px-1.5 sm:px-3 font-bold">Estimate</th>
                                <th scope="col" class="px-1.5 sm:px-3 font-bold"><span class="sm:hidden" aria-label="Standard error">SE</span><span class="max-sm:hidden">Std. error</span></th>
                                <th scope="col" class="px-1.5 sm:px-3 font-bold">p-value</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-slate-900/5 text-slate-700 dark:divide-white/10 dark:text-slate-200">
                            @foreach ($coefficients['rows'] as [$term, $estimate, $error, , $p])
                                <tr>
                                    <th scope="row" class="px-1.5 text-left font-normal whitespace-normal [overflow-wrap:anywhere] sm:px-3">{{ $term }}</th>
                                    <td class="px-1.5 sm:px-3 font-mono">{{ number_format($estimate, 2) }}</td>
                                    <td class="px-1.5 sm:px-3 font-mono">{{ number_format($error, 2) }}</td>
                                    <td class="px-1.5 sm:px-3 font-mono">{{ $p < 0.001 ? '< 0.001' : number_format($p, 3) }}</td>
                                </tr>
                            @endforeach
                        </tbody>
                    </table>
                </div>
            @endforeach
        @endforeach
        <div class="flex h-11 shrink-0 items-center justify-between border-t border-slate-900/10 px-2 sm:px-4 dark:border-white/10">
            <div data-fit-tabs aria-label="Model version" role="group" class="{{ $group }}">
                <button type="button" class="{{ $toggle }}" data-fit="1" aria-label="Version 1, flipper length" aria-pressed="false">v1</button>
                <button type="button" class="{{ $toggle }}" data-fit="2" aria-label="Version 2, flipper length and species" aria-pressed="true">v2</button>
            </div>
            @foreach ($languages as $key => $label)
                @php $url = \App\Console\Commands\HomepageExampleCommand::projectUrl($model, $key).'/penguin-body-mass'; @endphp
                <a data-model-link="{{ $key }}" @unless ($loop->first) hidden @endunless href="{{ $key === 'r' ? $url.'/versions/2' : $url }}" target="_blank" rel="noopener" class="ml-auto pl-2 text-right {{ $link }}">View on Framework Cloud <x-heroicon-m-arrow-top-right-on-square class="size-4" /></a>
            @endforeach
        </div>
    </div>
    @foreach ($tables as $index => [$slug, $name, $fields])
        @php
            $file = resource_path("examples/homepage/{$slug}.csv");
            $table = json_decode(\App\Support\DataFile::representation($file, ',', basename($file)), true)['tables'][0];
            // Keep only the columns relevant to the example. The link opens the complete artifact.
            if ($fields) {
                $indices = array_intersect(array_column($table['columns'], 'name'), $fields);
                $projectRow = fn ($row) => array_values(array_intersect_key($row, $indices));
                $columns = $projectRow($table['columns']);
                $rows = array_map($projectRow, $table['rows']);
            }
        @endphp
        <div data-output="{{ $index }}" class="mx-3 mb-3 flex h-77 flex-col overflow-hidden rounded-lg border border-slate-900/10 text-xs sm:mx-6 sm:text-[13px] dark:border-white/10" hidden>
            <div class="flex min-h-0 flex-1 flex-col">
                @if ($fields)
                    <label class="flex h-11 shrink-0 items-center gap-2 rounded-t-[7px] border-b border-slate-900/10 px-3 text-slate-400 focus-within:ring-2 focus-within:ring-sky-500/60 focus-within:ring-inset dark:border-white/10">
                        <x-heroicon-o-magnifying-glass class="size-4" />
                        <input type="search" data-table-search aria-label="Search {{ $name }}" placeholder="Search rows" autocomplete="off" class="min-w-0 flex-1 bg-transparent text-slate-700 outline-none dark:text-slate-200">
                    </label>
                    <div class="flex-1 overflow-auto">
                        <table class="min-h-full w-full text-left text-slate-700 tabular-nums dark:text-slate-200">
                            <caption class="sr-only">{{ $name }}</caption>
                            <thead class="sticky top-0 bg-slate-50 dark:bg-slate-800">
                                <tr>
                                    @foreach ($columns as $column)
                                        <th scope="col" class="h-[38px] px-2 font-bold sm:px-4 {{ $column['type'] === 'number' ? 'text-right' : '' }}">{{ $column['name'] }}</th>
                                    @endforeach
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-slate-900/5 dark:divide-white/10"></tbody>
                        </table>
                    </div>
                    <script type="application/json" data-table-values>@json(compact('columns', 'rows'), JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
                @else
                    <dl aria-label="{{ $name }}" class="grid h-full min-w-0 grid-rows-6 divide-y divide-slate-900/5 px-4 dark:divide-white/10">
                        @foreach ($table['columns'] as $column)
                            @php $value = $table['rows'][0][$loop->index]; @endphp
                            <div class="flex min-w-0 items-center justify-between gap-4">
                                <dt class="text-slate-500 dark:text-slate-400">{{ $column['name'] }}</dt>
                                <dd class="truncate font-mono" title="{{ $value }}">{{ $value }}</dd>
                            </div>
                        @endforeach
                    </dl>
                @endif
            </div>
            <div class="flex h-11 shrink-0 items-center justify-end border-t border-slate-900/10 px-4 dark:border-white/10">
                <a href="{{ $project }}/{{ $slug }}" target="_blank" rel="noopener" class="{{ $link }}">
                    View on Framework Cloud <x-heroicon-m-arrow-top-right-on-square class="size-4" />
                </a>
            </div>
        </div>
    @endforeach
</div>
