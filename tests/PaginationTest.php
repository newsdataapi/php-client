<?php

declare(strict_types=1);

namespace NewsdataIO\Tests;

use NewsdataIO\Exception\NewsdataValidationError;
use NewsdataIO\Tests\Support\ScriptedApi;
use PHPUnit\Framework\TestCase;

/**
 * scroll / paginate: `'scroll' => true` follows the
 * page cursor and returns one merged response (truncated to `max_result`);
 * `'paginate' => true` returns a generator yielding one response per page
 * (up to `max_pages`). Version 1 reads totalResults / nextPage, version 2
 * total_results / next_page; the next page is requested with page=<cursor>.
 */
class PaginationTest extends TestCase
{
    /** @param array<int,array> $results */
    private static function v2Page(array $results, ?string $next, int $total = 3): array
    {
        return [200, [], ['status' => 'success', 'total_results' => $total, 'results' => $results, 'next_page' => $next]];
    }

    /** @param array<int,array>|array<string,mixed> $results */
    private static function v1Page($results, ?string $next, int $total = 3): array
    {
        return [200, [], ['status' => 'success', 'totalResults' => $total, 'results' => $results, 'nextPage' => $next]];
    }

    public function testScrollFollowsNextPageAndMergesUnderTheV2Keys(): void
    {
        $api = new ScriptedApi([
            self::v2Page([['id' => 1]], 'p2'),
            self::v2Page([['id' => 2]], 'p3'),
            self::v2Page([['id' => 3]], null),
        ]);

        $merged = $api->get_news(['q' => 'x', 'scroll' => true]);

        $this->assertSame([1, 2, 3], array_map(function ($a) {
            return $a->id;
        }, $merged->results));
        $this->assertSame(3, $merged->total_results);
        $this->assertNull($merged->next_page);
        $this->assertCount(3, $api->urls);
        $this->assertSame('p2', $api->query(1)['page']);
        $this->assertSame('p3', $api->query(2)['page']);
        $this->assertArrayNotHasKey('scroll', $api->query(0), 'control keys are not sent');
        $this->assertSame([1.0, 1.0], $api->sleeps, 'one second between pages by default');
    }

    public function testScrollTruncatesExactlyToMaxResult(): void
    {
        $api = new ScriptedApi([
            self::v2Page([['id' => 1], ['id' => 2]], 'p2'),
            self::v2Page([['id' => 3], ['id' => 4]], 'p3'),
        ]);

        $merged = $api->get_news(['q' => 'x', 'scroll' => true, 'max_result' => 3]);

        $this->assertCount(3, $merged->results);
        $this->assertNull($merged->next_page, 'truncated: no cursor to continue from');
        $this->assertCount(2, $api->urls, 'no page beyond the cap is requested');
    }

    public function testScrollOnVersion1UsesTheVersion1Keys(): void
    {
        $api = new ScriptedApi([
            self::v1Page([['id' => 1]], 'n2'),
            self::v1Page([['id' => 2]], null),
        ]);
        $api->setDecodeJsonAsArray(true);

        $merged = $api->get_latest_news(['q' => 'x', 'scroll' => true]);

        $this->assertIsArray($merged);
        $this->assertSame(['totalResults', 'results', 'nextPage'], array_keys($merged));
        $this->assertCount(2, $merged['results']);
        $this->assertSame('n2', $api->query(1)['page']);
    }

    public function testScrollOnAVersion1CountKeepsTheAggregate(): void
    {
        // The live shape of a version 1 count called without interval: one
        // page, totalResults 0, one aggregate object, no cursor.
        $api = new ScriptedApi([
            self::v1Page(['count' => 322409], null, 0),
        ]);

        $merged = $api->get_news_count([
            'q' => 'x', 'from_date' => '2026-01-01', 'to_date' => '2026-01-02', 'scroll' => true,
        ]);

        $this->assertSame([], $merged->results);
        $this->assertSame(322409, $merged->aggregate->count);
        $this->assertSame(0, $merged->totalResults);
        $this->assertNull($merged->nextPage);
        $this->assertCount(1, $api->urls);
    }

    /**
     * A version 2 count answers with a list of per-interval buckets on every
     * page, never one object: the pages are merged like articles.
     *
     * @return array<int,array>
     */
    private static function v2CountPages(): array
    {
        return [
            self::v2Page([
                ['date_time' => '2026-11-29T15:00:00Z', 'count' => 16],
                ['date_time' => '2026-11-29T14:00:00Z', 'count' => 17],
                ['date_time' => '2026-11-29T13:00:00Z', 'count' => 18],
            ], '1795784400000000000', 4352),
            self::v2Page([
                ['date_time' => '2026-11-29T12:00:00Z', 'count' => 19],
                ['date_time' => '2026-11-29T11:00:00Z', 'count' => 20],
            ], null, 4352),
        ];
    }

    public function testScrollOnAVersion2CountMergesTheBuckets(): void
    {
        $api = new ScriptedApi(self::v2CountPages());

        $merged = $api->get_count_news(['q' => 'x', 'interval' => 'hour', 'scroll' => true]);

        $this->assertSame([
            ['2026-11-29T15:00:00Z', 16],
            ['2026-11-29T14:00:00Z', 17],
            ['2026-11-29T13:00:00Z', 18],
            ['2026-11-29T12:00:00Z', 19],
            ['2026-11-29T11:00:00Z', 20],
        ], array_map(function ($b) {
            return [$b->date_time, $b->count];
        }, $merged->results));
        $this->assertSame(4352, $merged->total_results);
        $this->assertNull($merged->next_page);
        $this->assertFalse(property_exists($merged, 'aggregate'), 'a version 2 count has no aggregate');
        $this->assertCount(2, $api->urls);
        $this->assertSame('/api/2/count/news', parse_url($api->urls[1], PHP_URL_PATH));
        $this->assertSame('1795784400000000000', $api->query(1)['page']);
    }

    public function testScrollOnAVersion2CountTruncatesToMaxResult(): void
    {
        $api = new ScriptedApi(self::v2CountPages());
        $api->setDecodeJsonAsArray(true);

        $merged = $api->get_count_news([
            'q' => 'x', 'interval' => 'hour', 'scroll' => true, 'max_result' => 4,
        ]);

        $this->assertSame([
            '2026-11-29T15:00:00Z', '2026-11-29T14:00:00Z', '2026-11-29T13:00:00Z', '2026-11-29T12:00:00Z',
        ], array_column($merged['results'], 'date_time'));
        $this->assertArrayNotHasKey('aggregate', $merged);
    }

    public function testPaginateOnAVersion2CountYieldsEachPageOfBuckets(): void
    {
        $api = new ScriptedApi(self::v2CountPages());

        $sizes = [];
        foreach ($api->get_count_news(['q' => 'x', 'interval' => 'hour', 'paginate' => true]) as $page) {
            $sizes[] = count($page->results);
        }

        $this->assertSame([3, 2], $sizes);
        $this->assertSame('1795784400000000000', $api->query(1)['page']);
    }

    public function testPaginateYieldsOneResponsePerPageUpToMaxPages(): void
    {
        $api = new ScriptedApi([
            self::v2Page([['id' => 1]], 'p2'),
            self::v2Page([['id' => 2]], 'p3'),
            self::v2Page([['id' => 3]], 'p4'),
        ]);
        $api->setPaginationDelay(0.25);

        $pages = $api->get_news(['q' => 'x', 'paginate' => true, 'max_pages' => 2]);
        $this->assertInstanceOf(\Generator::class, $pages);

        $ids = [];
        foreach ($pages as $page) {
            $ids[] = $page->results[0]->id;
        }
        $this->assertSame([1, 2], $ids);
        $this->assertCount(2, $api->urls, 'stops at max_pages');
        $this->assertSame([0.25], $api->sleeps);
    }

    public function testPaginateStopsWhenThereIsNoNextPage(): void
    {
        $api = new ScriptedApi([
            self::v2Page([['id' => 1]], 'p2'),
            self::v2Page([['id' => 2]], null),
        ]);

        $count = 0;
        foreach ($api->get_market(['q' => 'x', 'paginate' => true]) as $page) {
            $count++;
        }
        $this->assertSame(2, $count);
    }

    public function testPaginateStopsAtAVersion1CountAggregate(): void
    {
        // Synthetic on purpose: a real v1 aggregate page has nextPage null. The
        // 'n3' cursor here proves paging stops at the aggregate page anyway.
        $api = new ScriptedApi([
            self::v1Page([['count' => 1]], 'n2'),
            self::v1Page(['total' => 1], 'n3'),
        ]);

        $count = 0;
        foreach ($api->get_crypto_count([
            'from_date' => '2026-01-01', 'to_date' => '2026-01-02', 'paginate' => true,
        ]) as $page) {
            $count++;
        }
        $this->assertSame(2, $count, 'the aggregate page is the last one');
    }

    public function testRawQueryIsNotRevalidatedOnLaterPages(): void
    {
        $api = new ScriptedApi([
            self::v2Page([['id' => 1]], 'p2'),
            self::v2Page([['id' => 2]], null),
        ]);

        $merged = $api->get_news(['raw_query' => 'q=bitcoin&language=en', 'scroll' => true]);

        $this->assertCount(2, $merged->results);
        $second = $api->query(1);
        $this->assertSame('bitcoin', $second['q']);
        $this->assertSame('en', $second['language']);
        $this->assertSame('p2', $second['page']);
    }

    public function testScrollAndPaginateAreMutuallyExclusive(): void
    {
        $api = new ScriptedApi([]);
        $this->expectException(NewsdataValidationError::class);
        $api->get_news(['q' => 'x', 'scroll' => true, 'paginate' => true]);
    }

    public function testInvalidParamsFailBeforeTheFirstPage(): void
    {
        $api = new ScriptedApi([]);
        $this->expectException(NewsdataValidationError::class);
        // Validation is eager: the call itself throws.
        $api->get_news(['size' => 'abc', 'paginate' => true]);
    }

    public function testMaxResultMustBeAPositiveInteger(): void
    {
        $api = new ScriptedApi([]);
        $this->expectException(NewsdataValidationError::class);
        $api->get_news(['q' => 'x', 'scroll' => true, 'max_result' => 0]);
    }

    public function testSourcesAreSinglePage(): void
    {
        $api = new ScriptedApi([]);
        $this->expectException(NewsdataValidationError::class);
        $api->get_sources(['scroll' => true]);
    }

    // ---- registration (PHP-6) ---------------------------------------------

    public function testRegisterWithRawQuerySendsItsParamsPlusNewsType(): void
    {
        $api = new ScriptedApi([
            [200, [], ['status' => 'success', 'results' => ['registration_id' => 'reg-1']]],
        ]);

        $api->get_websocket_register(['raw_query' => 'q=bitcoin&language=en']);

        $this->assertSame('POST', $api->methods[0]);
        $sent = $api->query(0);
        $this->assertSame('bitcoin', $sent['q']);
        $this->assertSame('en', $sent['language']);
        $this->assertSame('news', $sent['news_type']);
    }

    public function testRegisterRejectsACallerSuppliedNewsType(): void
    {
        $api = new ScriptedApi([]);
        $this->expectException(NewsdataValidationError::class);
        $api->get_websocket_register(['q' => 'x', 'news_type' => 'market']);
    }
}
