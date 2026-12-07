<?php
declare(strict_types=1);

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Offprint\Query_Pages;

final class QueryPagesTest extends TestCase
{
    private const ORIGIN = 'https://www.example.com';

    public function test_from_query_reads_one_pair(): void
    {
        $this->assertSame(['query-1-page' => 2], Query_Pages::from_query('query-1-page=2'));
    }

    public function test_from_query_puts_pairs_in_canonical_order_and_ignores_core_filler(): void
    {
        $this->assertSame(
            ['query-1-page' => 2, 'query-2-page' => 3],
            Query_Pages::from_query('query-2-page=3&query-1-page=2&cst')
        );
    }

    public function test_from_query_orders_ids_as_numbers_with_the_plain_key_first(): void
    {
        $this->assertSame(
            ['query-page' => 4, 'query-0-page' => 2, 'query-10-page' => 5],
            Query_Pages::from_query('query-10-page=5&query-0-page=2&query-page=4')
        );
    }

    public function test_from_query_drops_page_one_because_it_is_the_page_itself(): void
    {
        $this->assertSame([], Query_Pages::from_query('query-1-page=1'));
    }

    public function test_from_query_keeps_the_other_loops_pages_when_one_is_page_one(): void
    {
        $this->assertSame(['query-2-page' => 2], Query_Pages::from_query('query-1-page=1&query-2-page=2'));
    }

    public function test_from_query_of_the_filler_alone_is_page_one(): void
    {
        $this->assertSame([], Query_Pages::from_query('cst'));
        $this->assertSame([], Query_Pages::from_query('cst&query-2-page=1'));
    }

    public function test_rewrite_href_of_the_filler_alone_is_the_page_itself(): void
    {
        $o = self::ORIGIN;
        $this->assertSame("$o/loops/", Query_Pages::rewrite_href('?cst', "$o/loops/?query-1-page=2", $o));
    }

    public static function not_pagination_queries(): array
    {
        $all = ['', 'query-1-page=2&x=1', 'query-1-page=2&query-1-page=3', 'query-1-page=2&cst=1',
            'query-1-page=2&cst&cst', 'query-01-page=2', 'query-1-page=02', 'query-1-page=0', 'query-1-page=',
            'query-1-page', 'query-1234567-page=2', 'query-1-page=1234567', 'query-1-page=2.5', 'query-1-page=-2',
            'query%2D1-page=2', 'query-1-page=%32', 'query-x-page=2', 'Query-1-page=2', 'query-1-page=2&',
            '&query-1-page=2', 'query-1-page=2&&cst'];
        return array_map(fn($q) => [$q], $all);
    }

    #[DataProvider('not_pagination_queries')]
    public function test_from_query_refuses_what_is_not_a_pagination_query(string $query): void
    {
        $this->assertNull(Query_Pages::from_query($query));
    }

    public function test_to_query_joins_pairs(): void
    {
        $this->assertSame(
            'query-1-page=2&query-2-page=3',
            Query_Pages::to_query(['query-1-page' => 2, 'query-2-page' => 3])
        );
    }

    public function test_to_path_appends_a_segment_pair_for_each_page(): void
    {
        $this->assertSame(
            '/loops/query-1-page/2/query-2-page/3/',
            Query_Pages::to_path('/loops/', ['query-1-page' => 2, 'query-2-page' => 3])
        );
    }

    public function test_to_path_with_no_pages_is_the_path(): void
    {
        $this->assertSame('/loops/', Query_Pages::to_path('/loops/', []));
    }

    public function test_to_path_refuses_a_path_that_is_not_a_folder(): void
    {
        $this->assertNull(Query_Pages::to_path('/loops', ['query-1-page' => 2]));
        $this->assertNull(Query_Pages::to_path('/file.html', ['query-1-page' => 2]));
    }

    public function test_from_path_reads_a_canonical_path_form(): void
    {
        $this->assertSame(
            ['path' => '/loops/', 'pages' => ['query-1-page' => 2, 'query-2-page' => 3]],
            Query_Pages::from_path('/loops/query-1-page/2/query-2-page/3/')
        );
    }

    public function test_from_path_reads_the_plain_key_at_the_root(): void
    {
        $this->assertSame(['path' => '/', 'pages' => ['query-page' => 2]], Query_Pages::from_path('/query-page/2/'));
    }

    public static function not_path_forms(): array
    {
        $all = ['/loops/', '/loops/query-1-page/2', '/loops/query-1-page/1/', '/loops/query-1-page/02/',
            '/loops/query-2-page/2/query-1-page/2/', '/loops/query-1-page/2/query-1-page/3/',
            '/loops/query-1-page/%32/', '/loops/query-1-page/', '/loops/query-1-page/2/extra/'];
        return array_map(fn($p) => [$p], $all);
    }

    #[DataProvider('not_path_forms')]
    public function test_from_path_refuses_what_is_not_the_canonical_form(string $path): void
    {
        $this->assertNull(Query_Pages::from_path($path));
    }

    public static function queries(): array
    {
        return [
            ['query-1-page=2'],
            ['query-2-page=3&query-1-page=2&cst'],
            ['query-10-page=5&query-0-page=2&query-page=4'],
        ];
    }

    #[DataProvider('queries')]
    public function test_a_path_round_trips_to_its_pages(string $query): void
    {
        $pages = Query_Pages::from_query($query);
        $this->assertSame(
            ['path' => '/loops/', 'pages' => $pages],
            Query_Pages::from_path(Query_Pages::to_path('/loops/', $pages))
        );
    }

    public function test_rewrite_href_of_a_query_only_link_keeps_the_page_path(): void
    {
        $o = self::ORIGIN;
        $this->assertSame(
            "$o/loops/query-1-page/3/",
            Query_Pages::rewrite_href('?query-1-page=3&cst', "$o/loops/?query-1-page=2", $o)
        );
    }

    public function test_rewrite_href_of_a_path_link_with_two_loops(): void
    {
        $o = self::ORIGIN;
        $this->assertSame(
            "$o/loops/query-1-page/2/query-2-page/2/",
            Query_Pages::rewrite_href('/loops/?query-1-page=2&query-2-page=2', "$o/loops/", $o)
        );
    }

    public function test_rewrite_href_to_page_one_is_the_page_itself(): void
    {
        $o = self::ORIGIN;
        $this->assertSame(
            "$o/loops/",
            Query_Pages::rewrite_href('/loops/?query-1-page=1', "$o/loops/?query-1-page=2", $o)
        );
    }

    public function test_rewrite_href_drops_a_fragment(): void
    {
        $o = self::ORIGIN;
        $this->assertSame(
            "$o/loops/query-1-page/2/",
            Query_Pages::rewrite_href("$o/loops/?query-1-page=2#top", "$o/loops/", $o)
        );
    }

    public function test_rewrite_href_leaves_a_link_to_another_pages_path(): void
    {
        $o = self::ORIGIN;
        $this->assertNull(Query_Pages::rewrite_href('/other/?query-1-page=2', "$o/loops/", $o));
    }

    public function test_rewrite_href_leaves_a_link_to_another_site(): void
    {
        $o = self::ORIGIN;
        $this->assertNull(
            Query_Pages::rewrite_href('https://elsewhere.example.com/loops/?query-1-page=2', "$o/loops/", $o)
        );
    }

    public function test_rewrite_href_leaves_a_link_that_is_not_pagination(): void
    {
        $o = self::ORIGIN;
        $this->assertNull(Query_Pages::rewrite_href('?s=x', "$o/loops/", $o));
    }

    public function test_rewrite_href_leaves_a_link_with_no_query(): void
    {
        $o = self::ORIGIN;
        $this->assertNull(Query_Pages::rewrite_href('/loops/', "$o/loops/", $o));
    }

    public function test_rewrite_href_leaves_a_fragment_alone(): void
    {
        $o = self::ORIGIN;
        $this->assertNull(Query_Pages::rewrite_href('#top', "$o/loops/", $o));
    }
}
