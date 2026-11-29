<?php

namespace Tests\Feature;

use App\Models\Project;
use App\Support\ArtifactPublisher;
use App\Support\ArtifactRepresentation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/** A published slice of a data frame: some of its rows, with counts and summaries over all of them. */
class TableSliceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        Storage::fake('local');
    }

    /** A 100-row table sent as the given rows (ids) and slice. */
    private function table(array $ids, mixed $slice, ?int $total = 100): array
    {
        $table = ['title' => 'Table', 'role' => 'data',
            'columns' => [['name' => 'id', 'type' => 'number', 'summary' => ['count' => 100, 'missing' => 0, 'min' => 1, 'max' => 100]],
                ['name' => 'name', 'type' => 'string', 'summary' => ['count' => 100, 'missing' => 0, 'distinct' => 100]]],
            'rows' => array_map(fn ($id) => [$id, 'participant '.$id], $ids), 'row_count' => count($ids)];
        if ($total !== null) {
            $table['total_rows'] = $total;
        }
        if ($slice !== null) {
            $table['slice'] = $slice;
        }

        return ['schema' => 'framework.artifact/v1', 'kind' => 'table', 'source' => ['language' => 'r', 'class' => ['data.frame']], 'metrics' => [], 'tables' => [$table]];
    }

    private function parse(array $input): ?array
    {
        return ArtifactRepresentation::parse(json_encode($input));
    }

    private function publish(array $input)
    {
        return app(ArtifactPublisher::class)->publish(Project::factory()->create(), [
            'file' => UploadedFile::fake()->createWithContent('table.json', json_encode($input)),
        ]);
    }

    public function test_a_slice_keeps_the_full_row_count_and_its_shape(): void
    {
        $table = $this->parse($this->table([1, 2, 3, 98, 99, 100], ['first' => 3, 'last' => 3]))['tables'][0];
        $this->assertSame(100, $table['row_count']);
        $this->assertSame(['first' => 3, 'last' => 3], $table['slice']);
        $this->assertTrue($table['truncated']);
        $this->assertSame('the first 3 and last 3 of 100 rows', ArtifactRepresentation::shownRows($table));

        $last = $this->parse($this->table([96, 97, 98, 99, 100], ['last' => 5]))['tables'][0];
        $this->assertSame(['first' => 0, 'last' => 5], $last['slice']);
        $this->assertSame('the last 5 of 100 rows', ArtifactRepresentation::shownRows($last));

        $first = $this->parse($this->table(range(1, 20), ['first' => 20]))['tables'][0];
        $this->assertSame('the first 20 of 100 rows', ArtifactRepresentation::shownRows($first));

        $profile = $this->parse($this->table([], ['first' => 0]))['tables'][0];
        $this->assertSame(['first' => 0, 'last' => 0], $profile['slice']);
        $this->assertSame([], $profile['rows']);
        $this->assertSame(100, $profile['row_count']);
        $this->assertNull(ArtifactRepresentation::shownRows($profile));

        // A slice of the whole table is no slice
        $this->assertNull($this->parse($this->table([1, 2], ['first' => 2], 2))['tables'][0]['slice']);
        $this->assertNull($this->parse($this->table([1, 2], null, null))['tables'][0]['slice']);
    }

    public function test_invalid_slices_are_rejected(): void
    {
        foreach ([
            [[1, 2, 3], ['first' => 2]],
            [[1, 2, 3], ['first' => 2, 'last' => 2]],
            [[1, 2, 3], ['first' => -1, 'last' => 4]],
            [[1, 2, 3], ['first' => '3']],
            [[1, 2, 3], ['first' => 3, 'middle' => 0]],
            [[1, 2, 3], [3]],
            [[1, 2, 3], []],
            [[1, 2, 3], 'first'],
        ] as [$ids, $slice]) {
            $this->assertNull($this->parse($this->table($ids, $slice)), json_encode($slice));
        }
        $this->assertNull(ArtifactRepresentation::parse(str_replace('"slice":{"first":3}', '"slice":{"first":3.0}', json_encode($this->table([1, 2, 3], ['first' => 3])))));
        // The rows sent can't outnumber the table
        $this->assertNull($this->parse($this->table([1, 2, 3], ['first' => 3], 2)));
    }

    public function test_a_long_slice_keeps_both_ends_within_the_page_limit(): void
    {
        // Half the limit from each end
        $ids = [...range(1, 900), ...range(1101, 2000)];
        $table = $this->parse($this->table($ids, ['first' => 900, 'last' => 900], 2000))['tables'][0];
        $this->assertCount(1000, $table['rows']);
        $this->assertSame(['first' => 500, 'last' => 500], $table['slice']);
        $this->assertSame(500, $table['rows'][499][0]);
        $this->assertSame(1501, $table['rows'][500][0]);
        $this->assertSame(2000, $table['rows'][999][0]);
        $this->assertSame(2000, $table['row_count']);

        // A first part past the limit still leaves room for a short last part
        $ids = [...range(1, 1500), ...range(4991, 5000)];
        $table = $this->parse($this->table($ids, ['first' => 1500, 'last' => 10], 5000))['tables'][0];
        $this->assertSame(['first' => 990, 'last' => 10], $table['slice']);
        $this->assertSame([4991, 5000], [$table['rows'][990][0], $table['rows'][999][0]]);
        $this->assertSame('the first 990 and last 10 of 5,000 rows', ArtifactRepresentation::shownRows($table));
    }

    public function test_the_cut_rule_keeps_both_ends(): void
    {
        $this->assertSame([15, 10], ArtifactRepresentation::cutCounts(30, 10, 25));
        $this->assertSame([5, 20], ArtifactRepresentation::cutCounts(5, 40, 25));
        $this->assertSame([13, 12], ArtifactRepresentation::cutCounts(20, 20, 25));
        $this->assertSame([25, 0], ArtifactRepresentation::cutCounts(30, 0, 25));
        $this->assertSame([0, 25], ArtifactRepresentation::cutCounts(0, 30, 25));
        $this->assertSame([3, 3], ArtifactRepresentation::cutCounts(3, 3, 25));
        [$rows, $slice] = ArtifactRepresentation::cut(array_map(fn ($id) => [$id], [...range(1, 30), ...range(91, 100)]), ['first' => 30, 'last' => 10], 25);
        $this->assertSame(['first' => 15, 'last' => 10], $slice);
        $this->assertSame([...range(1, 15), ...range(91, 100)], array_column($rows, 0));
        // A table without a slice keeps its first rows
        $this->assertSame([[range(1, 25), null]], [[array_column(ArtifactRepresentation::cut(array_map(fn ($id) => [$id], range(1, 40)), null, 25)[0], 0), null]]);
    }

    public function test_counts_past_the_javascript_safe_integer_are_rejected(): void
    {
        $this->assertNull($this->parse($this->table([1, 2], ['first' => 2], 9_007_199_254_740_992)));
        $this->assertNull($this->parse($this->table([1, 2], ['first' => 2], PHP_INT_MAX)));
        $this->assertNull($this->parse($this->table([1, 2], null, 9_007_199_254_740_992)));
        $this->assertNotNull($this->parse($this->table([1, 2], ['first' => 2], 9_007_199_254_740_991)));
    }

    public function test_the_share_image_shows_the_final_rows_after_the_gap(): void
    {
        $ids = [...range(1, 30), ...range(91, 100)];
        $table = $this->parse($this->table($ids, ['first' => 30, 'last' => 10]))['tables'][0];
        [$svg] = (new \ReflectionMethod(\App\Support\ShareImage::class, 'table'))->invoke(null, $table);
        preg_match_all('/>([^<>]+)<\/text>/u', $svg, $cells);
        $ids = array_values(array_filter($cells[1], fn ($cell) => ctype_digit($cell) || $cell === '…'));
        // The gap row has a … in each column
        $this->assertSame(['1', '2', '3', '4', '…', '…', '99', '100'], $ids);
    }

    public function test_the_reader_names_the_slice_and_marks_the_gap(): void
    {
        $this->get($this->publish($this->table([1, 2, 3, 98, 99, 100], ['first' => 3, 'last' => 3]))->url())->assertOk()
            ->assertSee('100 rows × 2 columns')
            ->assertSee('Showing the first 3 and last 3 of 100 rows.')
            ->assertSee('Summaries over all 100 rows')
            ->assertSeeInOrder(['participant 3', 'data-table-gap', 'participant 98'], false);

        $this->get($this->publish($this->table([96, 97, 98, 99, 100], ['last' => 5]))->url())->assertOk()
            ->assertSee('Showing the last 5 of 100 rows.')->assertDontSee('data-table-gap', false);

        $this->get($this->publish($this->table(range(1, 20), ['first' => 20]))->url())->assertOk()
            ->assertSee('Showing the first 20 of 100 rows.');
    }

    public function test_a_profile_claims_summaries_only_for_columns_that_have_them(): void
    {
        $none = $this->table([], ['first' => 0]);
        foreach ($none['tables'][0]['columns'] as &$column) {
            unset($column['summary']);
        }
        unset($column);
        $this->get($this->publish($none)->url())->assertOk()
            ->assertSee('100 rows × 2 columns')
            ->assertSee('Rows and column summaries were not published.')
            ->assertDontSee('Summaries over all');

        $some = $this->table([], ['first' => 0]);
        unset($some['tables'][0]['columns'][1]['summary']);
        $this->get($this->publish($some)->url())->assertOk()
            ->assertSee('Rows were not published. Summaries of 1 of 2 columns cover all 100 rows.')
            ->assertSee('Summaries of 1 of 2 columns over all 100 rows');
    }

    public function test_a_profile_alone_shows_counts_and_summaries_without_a_table(): void
    {
        $this->get($this->publish($this->table([], ['first' => 0]))->url())->assertOk()
            ->assertSee('100 rows × 2 columns')
            ->assertSee('Rows were not published.')
            ->assertSee('Summaries over all 100 rows')
            ->assertDontSee('data-artifact-table ', false)
            ->assertDontSee('This table has no rows.');
    }
}
