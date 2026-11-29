<?php

declare(strict_types=1);

namespace NewsdataIO\Tests;

use NewsdataIO\Exception\NewsdataRateLimitError;
use NewsdataIO\Tests\Support\ScriptedApi;
use PHPUnit\Framework\TestCase;

/**
 * The 429 retry rule, driven through a scripted HTTP layer: a Retry-After
 * longer than retryBackoffMax is left to the caller and throws at once; a
 * shorter one is waited out plus one second; without the header the
 * exponential backoff applies.
 */
class RetryTest extends TestCase
{
    private const SUCCESS = ['status' => 'success', 'totalResults' => 1, 'results' => [['title' => 'ok']]];

    private const SLOW_DOWN = ['status' => 'error', 'results' => ['message' => 'slow down', 'code' => 'RateLimitExceeded']];

    public function testRetryAfterLongerThanBackoffMaxThrowsAtOnce(): void
    {
        $api = new ScriptedApi([
            [429, ['retry_after' => '615'], self::SLOW_DOWN],
            [200, [], self::SUCCESS],
        ]);
        $api->setRetries(3, 0.0); // retryBackoffMax stays at its 60 s default

        try {
            $api->get_latest_news(['q' => 'x']);
            $this->fail('expected NewsdataRateLimitError');
        } catch (NewsdataRateLimitError $e) {
            $this->assertSame(615, $e->getRetryAfter());
        }
        $this->assertCount(1, $api->urls, 'the 615 s wait is left to the caller');
        $this->assertSame([], $api->sleeps, 'nothing may be slept');
    }

    public function testRetryAfterZeroWaitsOneSecond(): void
    {
        $api = new ScriptedApi([
            [429, ['retry_after' => '0'], self::SLOW_DOWN],
            [200, [], self::SUCCESS],
        ]);
        $api->setRetries(3, 0.0);

        $response = $api->get_latest_news(['q' => 'x']);

        $this->assertSame('ok', $response->results[0]->title);
        $this->assertSame([1.0], $api->sleeps, 'Retry-After plus one second');
    }

    public function testShortRetryAfterIsWaitedOutPlusOneSecond(): void
    {
        $api = new ScriptedApi([
            [429, ['retry_after' => '2'], self::SLOW_DOWN],
            [200, [], self::SUCCESS],
        ]);
        $api->setRetries(3, 0.0);

        $api->get_latest_news(['q' => 'x']);

        $this->assertSame([3.0], $api->sleeps);
    }

    public function testRetryAfterExactlyAtTheCapIsStillWaited(): void
    {
        $api = new ScriptedApi([
            [429, ['retry_after' => '5'], self::SLOW_DOWN],
            [200, [], self::SUCCESS],
        ]);
        $api->setRetries(3, 0.0);
        $api->setRetryBackoffMax(5.0);

        $api->get_latest_news(['q' => 'x']);

        $this->assertSame([6.0], $api->sleeps);
    }

    public function testWithoutRetryAfterTheBackoffApplies(): void
    {
        $api = new ScriptedApi([
            [429, [], self::SLOW_DOWN],
            [200, [], self::SUCCESS],
        ]);
        $api->setRetries(3, 0.5);

        $api->get_latest_news(['q' => 'x']);

        $this->assertSame([0.5], $api->sleeps);
    }

    public function testTheLastAttemptThrowsWithRetryAfter(): void
    {
        $api = new ScriptedApi([
            [429, ['retry_after' => '1'], self::SLOW_DOWN],
            [429, ['retry_after' => '7'], self::SLOW_DOWN],
        ]);
        $api->setRetries(2, 0.0);

        try {
            $api->get_latest_news(['q' => 'x']);
            $this->fail('expected NewsdataRateLimitError');
        } catch (NewsdataRateLimitError $e) {
            $this->assertSame(7, $e->getRetryAfter());
        }
        $this->assertCount(2, $api->urls);
        $this->assertSame([2.0], $api->sleeps);
    }
}
