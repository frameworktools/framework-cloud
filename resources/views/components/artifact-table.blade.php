@props(['table', 'id' => 'artifact-table', 'model' => false, 'full' => null])
@php
    $columns = $table['columns'];
    $rows = $table['rows'];
    $rowCount = $table['row_count'] ?? count($rows);
    $columnCount = $table['column_count'] ?? count($columns);
    $controlClass = 'rounded border border-slate-300 bg-white px-3 py-1.5 text-sm text-slate-800 dark:border-slate-600 dark:bg-slate-900 dark:text-slate-100 focus-visible:border-sky-600 focus-visible:outline-none focus-visible:ring-1 focus-visible:ring-sky-600';
    $decimal = [];
    foreach ($columns as $index => $column) {
        $decimal[$index] = $column['type'] === 'number' && array_filter(array_column($rows, $index), fn ($value) => is_float($value)) !== [];
    }
    // A model leaves a value out when it doesn't apply (no p-value for lmer); data tables mark real missing values as NA
    // Effective sample sizes count draws, so they read as whole numbers
    $whole = array_map(fn ($column) => in_array($column['name'], ['ess_bulk', 'ess_tail'], true), $columns);
    $format = fn ($value, $index = null) => match (true) {
        $value === null && $model => '—',
        $index !== null && ($whole[$index] ?? false) && (is_int($value) || is_float($value)) => number_format(round($value)),
        default => \App\Support\ArtifactFormatting::value($value, $index !== null && ($decimal[$index] ?? false)),
    };
    // A label set for display wins, such as Posterior mean on a Bayesian model (see PosteriorTable)
    // The page holds part of the table; the server has the whole file only for a published CSV or TSV
    $partial = (bool) ($table['truncated'] ?? false);
    // A published slice: its first rows, last rows, or both, with a gap row between them; none for a profile alone
    $slice = is_array($table['slice'] ?? null) ? $table['slice'] : null;
    $shownRows = \App\Support\ArtifactRepresentation::shownRows($table);
    $gap = $slice && $slice['first'] > 0 && $slice['last'] > 0 ? $slice['first'] : null;
    $label = fn ($column) => $model ? ($column['display_label'] ?? \App\Support\ArtifactFormatting::coefficientLabel($column['name'])) : $column['name'];
@endphp
@if ($slice && $rows === [])
<section class="rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-800" aria-labelledby="{{ $id }}-title" data-artifact-table-profile>
    <div class="px-4 py-4">
        <h2 id="{{ $id }}-title" class="font-semibold text-slate-900 dark:text-slate-100">{{ $table['title'] ?? 'Table' }}</h2>
        <p class="mt-1 font-mono text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ number_format($rowCount) }} {{ $rowCount === 1 ? 'row' : 'rows' }} × {{ number_format($columnCount) }} {{ $columnCount === 1 ? 'column' : 'columns' }}</p>
    </div>
    @php
        $summarized = count(array_filter($columns, fn ($column) => ! empty($column['summary'])));
        $rowWord = number_format($rowCount).' '.($rowCount === 1 ? 'row' : 'rows');
    @endphp
    <p class="border-t border-slate-200 px-4 py-3 text-xs text-slate-600 dark:border-slate-700 dark:text-slate-300">
        @if ($summarized === 0)
            Rows and column summaries were not published.
        @elseif ($summarized < $columnCount)
            Rows were not published. Summaries of {{ number_format($summarized) }} of {{ number_format($columnCount) }} columns cover all {{ $rowWord }}.
        @else
            Rows were not published. Column summaries cover all {{ $rowWord }}.
        @endif
    </p>
</section>
@else
<section data-artifact-table data-model-table="{{ $model ? 'true' : 'false' }}" class="overflow-hidden rounded-xl border border-slate-200 bg-white dark:border-slate-700 dark:bg-slate-800" aria-labelledby="{{ $id }}-title">
    <div class="flex flex-wrap items-center justify-between gap-4 border-b border-slate-200 px-4 py-4 dark:border-slate-700">
        <div>
            <h2 id="{{ $id }}-title" class="font-semibold text-slate-900 dark:text-slate-100">{{ $table['title'] ?? 'Table' }}</h2>
            <p class="mt-1 font-mono text-xs tabular-nums text-slate-500 dark:text-slate-400">{{ number_format($rowCount) }} {{ $rowCount === 1 ? 'row' : 'rows' }} × {{ number_format($columnCount) }} {{ $columnCount === 1 ? 'column' : 'columns' }}</p>
        </div>
        @if ($model)
            {{-- A model's few terms rarely need a search: an icon opens one, beside the scale switch if there is one --}}
            <div class="flex items-center gap-2">
                <div data-table-control hidden class="flex items-center gap-2">
                    <button type="button" data-table-search-open aria-controls="{{ $id }}-search" aria-expanded="false" title="Search terms"
                        class="rounded-md p-1.5 text-slate-500 focus-visible:outline-2 focus-visible:outline-sky-600 hover:bg-slate-100 hover:text-slate-700 dark:text-slate-400 dark:hover:bg-slate-700 dark:hover:text-slate-200">
                        <span class="sr-only">Search terms</span>
                        <svg class="size-4" viewBox="0 0 20 20" fill="currentColor" aria-hidden="true"><path fill-rule="evenodd" d="M9 3.5a5.5 5.5 0 1 0 0 11 5.5 5.5 0 0 0 0-11ZM2 9a7 7 0 1 1 12.45 4.39l3.08 3.08a.75.75 0 1 1-1.06 1.06l-3.08-3.08A7 7 0 0 1 2 9Z" clip-rule="evenodd"/></svg>
                    </button>
                    <label for="{{ $id }}-search" class="sr-only">Search terms</label>
                    <input id="{{ $id }}-search" data-table-search type="search" hidden class="{{ $controlClass }} w-44" autocomplete="off" placeholder="Search terms">
                </div>
                {{ $controls ?? '' }}
            </div>
        @else
            <label data-table-control hidden class="flex items-center gap-2 text-sm text-slate-600 dark:text-slate-300" for="{{ $id }}-search">
                <span class="sr-only">Search table</span><input id="{{ $id }}-search" data-table-search type="search" class="{{ $controlClass }} max-w-52" autocomplete="off" placeholder="Search these rows">
            </label>
        @endif
    </div>
    @if ($partial)
        <p class="border-b border-slate-200 px-4 py-3 text-xs text-slate-600 dark:border-slate-700 dark:text-slate-300">
            @if ($full)
                Showing {{ $shownRows ?? 'the first '.number_format(count($rows)).' rows' }}{{ count($columns) < $columnCount ? ' and '.count($columns).' of '.number_format($columnCount).' columns' : '' }}. Search and sorting apply to these. {{ $full['label'] }} downloads the whole table.
            @elseif ($shownRows && count($columns) === $columnCount)
                Showing {{ $shownRows }}. Search, sorting, and Download CSV use these rows.
            @else
                Showing {{ number_format(count($rows)) }} rows and {{ count($columns) }} of {{ number_format($columnCount) }} columns. Search, sorting, and Download CSV use these values.
            @endif
        </p>
    @endif
    @if (!empty($table['precision_note']))<p class="border-b border-slate-200 px-4 py-3 text-xs text-slate-600 dark:border-slate-700 dark:text-slate-300">{{ $table['precision_note'] }}</p>@endif
    <div class="overflow-x-auto">
        <table class="w-full border-collapse text-left text-sm tabular-nums">
            <caption class="sr-only">{{ $table['title'] ?? 'Published table' }}</caption>
            <thead class="border-b border-slate-200 bg-slate-50 dark:border-slate-700 dark:bg-slate-900/50">
                <tr>
                    @foreach ($columns as $index => $column)
                        <th scope="col" @unless ($model) aria-sort="none" @endunless class="whitespace-nowrap px-4 py-3 {{ $column['type'] === 'number' ? 'text-right' : '' }}">
                            @if ($model)
                                <span class="font-semibold text-slate-800 dark:text-slate-100">{{ $label($column) }}</span>
                            @else
                            <button type="button" data-table-sort="{{ $index }}" class="inline-flex items-center gap-2 rounded font-semibold text-slate-800 focus-visible:outline-2 focus-visible:outline-sky-500 dark:text-slate-100" aria-label="Sort by {{ $label($column) }}">
                                {{ $label($column) }}
                                <svg data-sort-indicator aria-hidden="true" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" class="size-3 text-slate-400"><path data-sort-up d="m4 6 4-4 4 4"/><path data-sort-down d="m4 10 4 4 4-4"/></svg>
                            </button>
                            @endif
                            @unless ($model)<span class="mt-1 block font-mono text-[11px] font-normal text-sky-700 dark:text-sky-300">&lt;{{ $column['type'] }}&gt;</span>@endunless
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @forelse (array_slice($rows, 0, 25) as $rowIndex => $row)
                    @if ($rowIndex === $gap)
                        <tr data-table-gap class="border-b border-slate-200 dark:border-slate-700"><td colspan="{{ max(1, count($columns)) }}" class="px-4 py-1 text-center font-mono text-slate-400 dark:text-slate-500" title="Rows not published"><span aria-hidden="true">⋯</span><span class="sr-only">Rows not published</span></td></tr>
                    @endif
                    <tr class="border-b border-slate-200 dark:border-slate-700">
                        @foreach ($columns as $index => $column)
                            <td title="{{ $row[$index] ?? ($model ? 'Not reported' : 'Missing value') }}" class="whitespace-nowrap px-4 py-2 text-slate-700 dark:text-slate-200 {{ $column['type'] === 'number' ? 'text-right' : '' }} {{ in_array($column['type'], ['number', 'date', 'datetime']) || is_numeric($row[$index] ?? null) ? 'font-mono tabular-nums' : '' }}">{{ $format($row[$index] ?? null, $index) }}</td>
                        @endforeach
                    </tr>
                @empty
                    <tr><td colspan="{{ max(1, count($columns)) }}" class="px-4 py-8 text-center text-slate-500">This table has no rows.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
    <div data-table-control hidden class="flex flex-wrap items-center justify-between gap-3 px-4 py-3 text-xs text-slate-500 dark:text-slate-400">
        <p data-table-status class="font-mono tabular-nums" role="status" aria-live="polite"></p>
        <div class="flex flex-wrap items-center gap-2">
            <div class="flex items-center gap-2">
                <label for="{{ $id }}-precision">Decimal places</label>
                <div class="relative">
                    <input id="{{ $id }}-precision" data-table-precision type="number" min="0" max="15" step="1" value="3" class="{{ $controlClass }} w-20 pr-8 font-mono tabular-nums [appearance:textfield] [&::-webkit-inner-spin-button]:appearance-none [&::-webkit-outer-spin-button]:appearance-none">
                    <div class="absolute inset-y-px right-px flex w-6 flex-col border-l border-slate-200 dark:border-slate-600">
                        <button data-precision-increase type="button" tabindex="-1" aria-hidden="true" class="flex flex-1 items-center justify-center rounded-tr text-slate-600 hover:bg-slate-100 disabled:opacity-30 dark:text-slate-300 dark:hover:bg-slate-700"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" class="size-3"><path d="m4 10 4-4 4 4"/></svg></button>
                        <button data-precision-decrease type="button" tabindex="-1" aria-hidden="true" class="flex flex-1 items-center justify-center rounded-br border-t border-slate-200 text-slate-600 hover:bg-slate-100 disabled:opacity-30 dark:border-slate-600 dark:text-slate-300 dark:hover:bg-slate-700"><svg viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="1.5" aria-hidden="true" class="size-3"><path d="m4 6 4 4 4-4"/></svg></button>
                    </div>
                </div>
            </div>
            {{-- The whole table: the published file when the page holds part of it, otherwise every row on the page --}}
            @if ($partial && $full)
                <a href="{{ $full['url'] }}" download class="{{ $controlClass }}" title="The published file, every row">{{ $full['label'] }}</a>
            @else
                <button data-table-export type="button" class="{{ $controlClass }}" title="Every row, in the current sort order">Download CSV</button>
            @endif
            <label @if(count($rows) <= 25) hidden @endif class="flex items-center gap-2" for="{{ $id }}-size">Rows per page
                <select id="{{ $id }}-size" data-table-size class="{{ $controlClass }}"><option>25</option><option>50</option><option>100</option><option>250</option></select>
            </label>
            <button @if(count($rows) <= 25) hidden @endif data-table-previous type="button" class="{{ $controlClass }} disabled:opacity-40">Previous</button>
            <button @if(count($rows) <= 25) hidden @endif data-table-next type="button" class="{{ $controlClass }} disabled:opacity-40">Next</button>
        </div>
    </div>
    <noscript><p class="px-4 py-3 text-xs text-slate-500">The first 25 loaded rows are shown. Enable JavaScript to sort, search, and change pages.</p></noscript>
    <script type="application/json" data-table-values>@json($table, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT)</script>
</section>
@endif
