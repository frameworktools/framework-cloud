<?php

namespace App\Support;

use App\Support\Dags\ArtifactDag;
use App\Support\Snippets\ArtifactSnippet;
use App\Support\Trees\ArtifactTree;
use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;

/** The portable, data-only representation emitted by framework clients. */
class ArtifactRepresentation
{
    public const MAX_BYTES = 8_388_608;

    private const MAX_LABEL = 200;

    private const MAX_STRING = 10000;

    /** The largest integer JavaScript holds exactly: 2^53 - 1. */
    private const MAX_SAFE = 9_007_199_254_740_991;

    public const ROLES = ['coefficients', 'random_effects', 'importance', 'smooth_terms', 'anova', 'priors', 'data'];

    private const MODEL_FIELDS = ['type', 'family', 'link', 'response', 'exponentiate'];

    private const VARIABLE_ROLES = ['response', 'predictor', 'group', 'weight', 'offset'];

    private const VARIABLE_TYPES = ['number', 'categorical', 'boolean', 'date', 'datetime', 'string'];

    /**
     * Rows cut to at most $limit. A slice of first and last rows keeps both
     * ends: up to half the limit (rounded up) from the first rows, the rest
     * from the end of the last rows, and more first rows when the last part
     * is short. The slice is rewritten to the rows kept. A table without a
     * slice keeps its first rows.
     *
     * @return array{0: list<array>, 1: ?array{first: int, last: int}}
     */
    public static function cut(array $rows, ?array $slice, int $limit): array
    {
        if (count($rows) <= $limit) {
            return [$rows, $slice];
        }
        if ($slice === null) {
            return [array_slice($rows, 0, $limit), null];
        }
        [$first, $last] = self::cutCounts($slice['first'], $slice['last'], $limit);
        $kept = array_merge(array_slice($rows, 0, $first), $last > 0 ? array_slice($rows, -$last) : []);

        return [$kept, ['first' => $first, 'last' => $last]];
    }

    /**
     * The first and last counts a slice keeps under a row limit; see cut().
     *
     * @return array{0: int, 1: int}
     */
    public static function cutCounts(int $first, int $last, int $limit): array
    {
        if ($first + $last <= $limit) {
            return [$first, $last];
        }
        $keepFirst = $last === 0 ? $limit : min($first, max((int) ceil($limit / 2), $limit - $last));

        return [$keepFirst, min($last, $limit - $keepFirst)];
    }

    /**
     * The rows a table shows, as a phrase: "the first 3 and last 3 of
     * 1,000 rows". Null when the table shows every row.
     */
    public static function shownRows(array $table): ?string
    {
        $shown = count($table['rows'] ?? []);
        $total = (int) ($table['row_count'] ?? $shown);
        if ($total <= $shown) {
            return null;
        }
        $slice = $table['slice'] ?? null;
        $of = ' of '.number_format($total).' '.($total === 1 ? 'row' : 'rows');
        $first = (int) ($slice['first'] ?? $shown);
        $last = (int) ($slice['last'] ?? 0);

        return match (true) {
            $shown === 0 => null,
            $first > 0 && $last > 0 => 'the first '.number_format($first).' and last '.number_format($last).$of,
            $last > 0 => 'the last '.number_format($last).$of,
            default => 'the first '.number_format($first).$of,
        };
    }

    /**
     * A table's slice: non-negative counts of first and last rows that add
     * up to the rows sent, within the table's total. False when invalid;
     * null when the slice covers the whole table.
     *
     * @return array{first: int, last: int}|false|null
     */
    private static function slice(mixed $slice, int $rowCount, int $totalRows): array|false|null
    {
        if (! is_array($slice) || array_is_list($slice) || array_diff(array_keys($slice), ['first', 'last']) !== []) {
            return false;
        }
        foreach ($slice as $value) {
            if (! is_int($value) || $value < 0) {
                return false;
            }
        }
        $first = $slice['first'] ?? 0;
        $last = $slice['last'] ?? 0;
        // Counts past 2^53 - 1 would lose digits in the JavaScript readers
        if ($first + $last !== $rowCount || $totalRows < $first + $last || $first > self::MAX_SAFE || $last > self::MAX_SAFE) {
            return false;
        }

        return $totalRows === $rowCount ? null : ['first' => $first, 'last' => $last];
    }

    public static function parse(string $json): ?array
    {
        if (strlen($json) > self::MAX_BYTES) {
            return null;
        }
        if (ArtifactDag::claims($json)) {
            try {
                return ArtifactDag::fromJson($json);
            } catch (InvalidArgumentException) {
                // Not a valid DAG; read it as any other representation
            }
        }
        if (ArtifactTree::claims($json)) {
            try {
                return ArtifactTree::fromJson($json);
            } catch (InvalidArgumentException) {
                // Not a valid tree; read it as any other representation
            }
        }
        if (ArtifactSnippet::claims($json)) {
            try {
                return ArtifactSnippet::fromJson($json);
            } catch (InvalidArgumentException) {
                // Not a valid snippet; read it as any other representation
            }
        }
        try {
            $structure = json_decode($json, false, 64, JSON_THROW_ON_ERROR);
            if (! self::validStructure($structure)) {
                return null;
            }
            $input = json_decode($json, true, 64, JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
            unset($structure);
        } catch (JsonException) {
            return null;
        }
        if (! is_array($input) || array_is_list($input)
            || ($input['schema'] ?? null) !== 'framework.artifact/v1'
            || ! in_array($input['kind'] ?? null, ['table', 'model', 'test'], true)
            || ! is_array($input['source'] ?? null)
            || ! in_array($input['source']['language'] ?? null, ['r', 'python', 'stata', 'file'], true)
            || ! self::isList($input['source']['class'] ?? null)
            || ! self::isList($input['tables'] ?? null)
            || ! self::isList($input['metrics'] ?? null)) {
            return null;
        }
        $truncated = false;
        $classes = [];
        foreach ($input['source']['class'] as $class) {
            if (! is_string($class)) {
                return null;
            }
            if (count($classes) < 20) {
                $classes[] = self::label($class, $truncated);
            } else {
                $truncated = true;
            }
        }
        $tables = [];
        foreach ($input['tables'] as $table) {
            if (! is_array($table) || ! is_string($table['title'] ?? null)
                || ! self::isList($table['columns'] ?? null) || $table['columns'] === []
                || ! self::isList($table['rows'] ?? null)
                || ! is_int($table['row_count'] ?? null) || $table['row_count'] !== count($table['rows'])) {
                return null;
            }
            $tableTruncated = false;
            // A data file sends its first rows and says how many it has in all
            $totalRows = $table['row_count'];
            if (array_key_exists('total_rows', $table)) {
                if (! is_int($table['total_rows']) || $table['total_rows'] < $table['row_count'] || $table['total_rows'] > self::MAX_SAFE) {
                    return null;
                }
                $totalRows = $table['total_rows'];
                $tableTruncated = $totalRows > $table['row_count'];
            }
            // A client may send a slice of a data frame: its first rows, its last rows, both, or none
            $slice = null;
            if (array_key_exists('slice', $table)) {
                $slice = self::slice($table['slice'], $table['row_count'], $totalRows);
                if ($slice === false) {
                    return null;
                }
            }
            $columns = [];
            foreach ($table['columns'] as $column) {
                if (! is_array($column) || ! is_string($column['name'] ?? null)
                    || ! in_array($column['type'] ?? null, ['number', 'string', 'boolean', 'date', 'datetime'], true)) {
                    return null;
                }
                if (count($columns) < 50) {
                    $columns[] = array_filter([
                        'name' => self::label($column['name'], $tableTruncated), 'type' => $column['type'],
                        'label' => is_string($column['label'] ?? null) && $column['label'] !== '' ? self::label($column['label'], $tableTruncated) : null,
                        'summary' => self::summary($column['summary'] ?? null, $tableTruncated),
                    ], fn ($value) => $value !== null);
                } else {
                    $tableTruncated = true;
                }
            }
            $rows = [];
            $unsafeColumns = [];
            foreach ($table['rows'] as $index => $row) {
                if (! self::isList($row) || count($row) !== count($table['columns'])) {
                    return null;
                }
                foreach ($row as $i => $value) {
                    if ($table['columns'][$i]['type'] === 'number' && self::unsafeInteger($value)) {
                        $unsafeColumns[$i] = true;
                    }
                    if (! self::matches($value, $table['columns'][$i]['type'])) {
                        return null;
                    }
                }
                $shown = [];
                foreach (array_slice($row, 0, 50) as $value) {
                    $shown[] = self::scalar($value, $tableTruncated);
                }
                $rows[] = $shown;
            }
            if (count($rows) > 1000) {
                [$rows, $slice] = self::cut($rows, $slice, 1000);
                $tableTruncated = true;
            }
            foreach ($unsafeColumns as $columnIndex => $_) {
                if ($columnIndex < 50) {
                    $columns[$columnIndex]['type'] = 'string';
                    foreach ($rows as &$shownRow) {
                        if ($shownRow[$columnIndex] !== null) {
                            $shownRow[$columnIndex] = is_float($shownRow[$columnIndex]) ? json_encode($shownRow[$columnIndex], JSON_PRESERVE_ZERO_FRACTION) : (string) $shownRow[$columnIndex];
                        }
                    }
                    unset($shownRow);
                }
            }
            $title = self::label($table['title'], $tableTruncated);
            if (count($tables) < 10) {
                $tables[] = ['title' => $title, 'role' => in_array($table['role'] ?? null, self::ROLES, true) ? $table['role'] : null, 'columns' => $columns, 'rows' => $rows,
                    'precision_note' => $unsafeColumns === [] ? null : 'Large integer columns are shown as text to preserve their exact values.',
                    'row_count' => $totalRows, 'column_count' => count($table['columns']), 'slice' => $slice, 'truncated' => $tableTruncated];
            } else {
                $truncated = true;
            }
            $truncated = $truncated || $tableTruncated;
        }
        $metrics = [];
        foreach ($input['metrics'] as $metric) {
            if (! is_array($metric) || ! is_string($metric['name'] ?? null)
                || ! array_key_exists('value', $metric) || ! self::isScalar($metric['value'])) {
                return null;
            }
            if (count($metrics) < 50) {
                $metrics[] = ['name' => self::label($metric['name'], $truncated), 'value' => self::scalar($metric['value'], $truncated)];
            } else {
                $truncated = true;
            }
        }
        $test = $input['kind'] === 'test' ? self::test($input['test'] ?? null, $truncated) : null;
        if (($input['kind'] === 'table' && $tables === [])
            || ($input['kind'] === 'model' && $tables === [] && $metrics === [])
            || ($input['kind'] === 'test' && $test === null)) {
            return null;
        }
        $model = null;
        if (is_array($input['model'] ?? null) && ! array_is_list($input['model'])) {
            foreach (self::MODEL_FIELDS as $field) {
                if (is_string($input['model'][$field] ?? null) && $input['model'][$field] !== '') {
                    $model[$field] = self::label($input['model'][$field], $truncated);
                }
            }
            if (in_array($input['model']['inference'] ?? null, ['frequentist', 'bayesian'], true)) {
                $model['inference'] = $input['model']['inference'];
            }
        }
        $output = ['schema' => $input['schema'], 'kind' => $input['kind'],
            'source' => ['language' => $input['source']['language'], 'class' => $classes],
            'model' => $model, 'test' => $test,
            'tables' => $tables, 'metrics' => $metrics, 'truncated' => $truncated];
        if (array_key_exists('formula', $input)) {
            if (! is_string($input['formula'])) {
                return null;
            }
            $output['formula'] = self::scalar($input['formula'], $truncated);
            $output['truncated'] = $truncated;
        }
        if ($input['kind'] === 'model') {
            $variables = self::variables($input['variables'] ?? null, $truncated);
            if ($variables !== []) {
                $output['variables'] = $variables;
                $output['terms'] = self::terms($input['terms'] ?? null, array_column($variables, 'name'), $truncated);
            }
            $output['truncated'] = $truncated;
        }

        return $output;
    }

    /**
     * A model's variables, from the data it was fit on. Entries that don't
     * fit the contract are dropped, not the document.
     *
     * @return list<array<string, mixed>>
     */
    private static function variables(mixed $input, bool &$truncated): array
    {
        if (! self::isList($input)) {
            return [];
        }
        $variables = [];
        $seen = [];
        foreach ($input as $variable) {
            if (! is_array($variable) || ! is_string($variable['name'] ?? null) || $variable['name'] === ''
                || ! in_array($variable['type'] ?? null, self::VARIABLE_TYPES, true)) {
                continue;
            }
            $name = self::label($variable['name'], $truncated);
            if (isset($seen[$name])) {
                continue;
            }
            if (count($variables) === 100) {
                $truncated = true;
                break;
            }
            $seen[$name] = true;
            $entry = ['name' => $name, 'type' => $variable['type']];
            if (in_array($variable['role'] ?? null, self::VARIABLE_ROLES, true)) {
                $entry['role'] = $variable['role'];
            }
            if (is_string($variable['label'] ?? null) && $variable['label'] !== '') {
                $entry['label'] = self::label($variable['label'], $truncated);
            }
            if (self::isList($variable['levels'] ?? null)) {
                $levels = [];
                foreach ($variable['levels'] as $level) {
                    if (is_string($level)) {
                        if (count($levels) === 50) {
                            $truncated = true;
                            break;
                        }
                        $levels[] = self::label($level, $truncated);
                    }
                }
                if ($levels !== []) {
                    $entry['levels'] = $levels;
                }
            }
            if (is_string($variable['reference'] ?? null) && $variable['reference'] !== '') {
                $entry['reference'] = self::label($variable['reference'], $truncated);
            }
            $summary = self::summary($variable['summary'] ?? null, $truncated);
            unset($summary['histogram']);
            if ($summary) {
                $entry['summary'] = $summary;
            }
            $variables[] = $entry;
        }

        return $variables;
    }

    /**
     * Coefficient terms mapped to the variables, and levels, behind them.
     * A term naming a variable that isn't listed is dropped.
     *
     * @param  list<string>  $names
     * @return list<array{term: string, parts: list<array<string, string>>}>
     */
    private static function terms(mixed $input, array $names, bool &$truncated): array
    {
        if (! self::isList($input)) {
            return [];
        }
        $known = array_flip($names);
        $terms = [];
        foreach ($input as $term) {
            if (! is_array($term) || ! is_string($term['term'] ?? null) || $term['term'] === ''
                || ! self::isList($term['parts'] ?? null) || $term['parts'] === [] || count($term['parts']) > 10) {
                continue;
            }
            $parts = [];
            foreach ($term['parts'] as $part) {
                if (! is_array($part) || ! is_string($part['variable'] ?? null) || ! isset($known[$part['variable']])) {
                    continue 2;
                }
                $entry = ['variable' => $part['variable']];
                if (is_string($part['level'] ?? null) && $part['level'] !== '') {
                    $entry['level'] = self::label($part['level'], $truncated);
                }
                $parts[] = $entry;
            }
            if (count($terms) === 500) {
                $truncated = true;
                break;
            }
            $terms[] = ['term' => self::label($term['term'], $truncated), 'parts' => $parts];
        }

        return $terms;
    }

    /** A column's summary over all rows. Parts that don't fit the contract are dropped, not the document. */
    private static function summary(mixed $summary, bool &$truncated): ?array
    {
        if (! is_array($summary) || array_is_list($summary)) {
            return null;
        }
        $output = [];
        foreach (['count', 'missing', 'distinct'] as $key) {
            if (is_int($summary[$key] ?? null) && $summary[$key] >= 0) {
                $output[$key] = $summary[$key];
            }
        }
        foreach (['mean', 'sd', 'min', 'q1', 'median', 'q3', 'max'] as $key) {
            $value = $summary[$key] ?? null;
            if (self::isNumber($value)) {
                $output[$key] = $value;
            } elseif (in_array($key, ['min', 'max'], true) && is_string($value) && strlen($value) <= 40) {
                $output[$key] = $value;
            }
        }
        $histogram = $summary['histogram'] ?? null;
        if (is_array($histogram) && self::isList($histogram['edges'] ?? null) && self::isList($histogram['counts'] ?? null)
            && count($histogram['edges']) >= 2 && count($histogram['edges']) <= 51
            && count($histogram['counts']) === count($histogram['edges']) - 1) {
            $edges = $histogram['edges'];
            $counts = $histogram['counts'];
            $valid = array_filter($edges, self::isNumber(...)) === $edges
                && array_filter($counts, fn ($count) => is_int($count) && $count >= 0) === $counts;
            for ($i = 1; $valid && $i < count($edges); $i++) {
                $valid = $edges[$i] >= $edges[$i - 1];
            }
            if ($valid) {
                $output['histogram'] = ['edges' => $edges, 'counts' => $counts];
            }
        }
        if (self::isList($summary['top'] ?? null)) {
            $top = [];
            foreach (array_slice($summary['top'], 0, 8) as $entry) {
                if (is_array($entry) && array_key_exists('value', $entry) && self::isScalar($entry['value'])
                    && is_int($entry['count'] ?? null) && $entry['count'] >= 0) {
                    $value = is_string($entry['value']) ? self::limit($entry['value'], 80, $truncated) : $entry['value'];
                    $top[] = ['value' => $value, 'count' => $entry['count']];
                }
            }
            if ($top !== []) {
                $output['top'] = $top;
            }
        }

        return $output === [] ? null : $output;
    }

    /** A hypothesis test's result. Only the method is required. */
    private static function test(mixed $test, bool &$truncated): ?array
    {
        if (! is_array($test) || array_is_list($test) || ! is_string($test['method'] ?? null) || trim($test['method']) === '') {
            return null;
        }
        $named = function (mixed $list) use (&$truncated): array {
            $output = [];
            foreach (self::isList($list) ? array_slice($list, 0, 20) : [] as $entry) {
                if (is_array($entry) && is_string($entry['name'] ?? null) && self::isNumber($entry['value'] ?? null)) {
                    $output[] = ['name' => self::label($entry['name'], $truncated), 'value' => $entry['value']];
                }
            }

            return $output;
        };
        $output = ['method' => self::label(trim($test['method']), $truncated)];
        if (in_array($test['alternative'] ?? null, ['two.sided', 'less', 'greater'], true)) {
            $output['alternative'] = $test['alternative'];
        }
        $statistic = $test['statistic'] ?? null;
        if (is_array($statistic) && is_string($statistic['name'] ?? null) && self::isNumber($statistic['value'] ?? null)) {
            $output['statistic'] = ['name' => self::label($statistic['name'], $truncated), 'value' => $statistic['value']];
        }
        foreach (['parameters', 'estimates', 'null_value'] as $key) {
            if (($list = $named($test[$key] ?? null)) !== []) {
                $output[$key] = $list;
            }
        }
        if (self::isNumber($test['p_value'] ?? null) && $test['p_value'] >= 0 && $test['p_value'] <= 1) {
            $output['p_value'] = $test['p_value'];
        }
        $interval = $test['conf_int'] ?? null;
        if (is_array($interval) && self::isNumber($interval['level'] ?? null) && $interval['level'] > 0 && $interval['level'] < 1) {
            $bounds = array_filter(['low' => $interval['low'] ?? null, 'high' => $interval['high'] ?? null], self::isNumber(...));
            if ($bounds !== [] && (count($bounds) < 2 || $bounds['low'] <= $bounds['high'])) {
                $output['conf_int'] = ['level' => $interval['level']] + $bounds;
            }
        }

        return $output;
    }

    private static function isNumber(mixed $value): bool
    {
        return is_int($value) || (is_float($value) && is_finite($value));
    }

    private static function validStructure(mixed $input): bool
    {
        if (! $input instanceof \stdClass || ! ($input->source ?? null) instanceof \stdClass
            || ! is_array($input->source->class ?? null) || ! is_array($input->tables ?? null)
            || ! is_array($input->metrics ?? null)) {
            return false;
        }
        foreach ($input->tables as $table) {
            if (! $table instanceof \stdClass || ! is_array($table->columns ?? null) || ! is_array($table->rows ?? null)) {
                return false;
            }
            foreach ($table->columns as $column) {
                if (! $column instanceof \stdClass) {
                    return false;
                }
            }
            foreach ($table->rows as $row) {
                if (! is_array($row)) {
                    return false;
                }
            }
        }
        foreach ($input->metrics as $metric) {
            if (! $metric instanceof \stdClass) {
                return false;
            }
        }

        return true;
    }

    private static function isList(mixed $value): bool
    {
        return is_array($value) && array_is_list($value);
    }

    private static function isScalar(mixed $value): bool
    {
        return $value === null || is_string($value) || is_bool($value) || is_int($value)
            || (is_float($value) && is_finite($value));
    }

    private static function matches(mixed $value, string $type): bool
    {
        if ($value === null) {
            return true;
        }

        return match ($type) {
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'boolean' => is_bool($value),
            'string' => is_string($value),
            'date', 'datetime' => is_string($value) && self::isDate($value, $type === 'datetime'),
            default => false,
        };
    }

    private static function isDate(string $value, bool $datetime): bool
    {
        $pattern = $datetime
            ? '/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}:\d{2}(?:\.\d+)?(?:Z|[+-]\d{2}:\d{2})?$/D'
            : '/^\d{4}-\d{2}-\d{2}$/D';
        if (! preg_match($pattern, $value)) {
            return false;
        }
        try {
            new DateTimeImmutable($value);
            $errors = DateTimeImmutable::getLastErrors();

            return $errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0);
        } catch (\Exception) {
            return false;
        }
    }

    private static function label(string $value, bool &$truncated): string
    {
        return self::limit($value, self::MAX_LABEL, $truncated);
    }

    private static function unsafeInteger(mixed $value): bool
    {
        return is_int($value) && ($value > 9007199254740991 || $value < -9007199254740991);
    }

    private static function scalar(mixed $value, bool &$truncated): mixed
    {
        if (self::unsafeInteger($value)) {
            return (string) $value;
        }

        return is_string($value) ? self::limit($value, self::MAX_STRING, $truncated) : $value;
    }

    private static function limit(string $value, int $length, bool &$truncated): string
    {
        if (mb_strlen($value) > $length) {
            $truncated = true;

            return mb_substr($value, 0, $length);
        }

        return $value;
    }
}
