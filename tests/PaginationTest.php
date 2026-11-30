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
        $api = new ScriptedApi([
            self::v1Page([['date' => '2026-01-01', 'count' => 5]], 'n2'),
            self::v1Page(['total' => 5], null),
        ]);

        $merged = $api->get_news_count([
            'q' => 'x', 'from_date' => '2026-01-01', 'to_date' => '2026-01-02', 'scroll' => true,
        ]);

        $this->assertCount(1, $merged->results);
        $this->assertSame(5, $merged->aggregate->total);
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
