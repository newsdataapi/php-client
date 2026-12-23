<?php

declare(strict_types=1);

namespace NewsdataIO\Tests;

use NewsdataIO\Constants;
use NewsdataIO\Exception\NewsdataValidationError;
use NewsdataIO\NewsdataApi;
use NewsdataIO\NewsdataWebSocket;
use NewsdataIO\Tests\Support\ScriptedApi;
use PHPUnit\Framework\TestCase;

/**
 * Registering news and financial-market real-time queries:
 * get_websocket_register_news() / get_websocket_register_market() (and the
 * NewsdataWebSocket registerNews() / registerMarket() wrappers) each validate
 * against their own filter list and POST to their own register endpoint. The
 * original get_websocket_register() / register() still register news, but
 * raise an E_USER_DEPRECATED notice on every call.
 */
class WebSocketRegisterTest extends TestCase
{
    private const API_DEPRECATION = 'NewsdataApi::get_websocket_register() is deprecated and will be removed '
        . 'in a future release; use get_websocket_register_news() instead, or '
        . 'get_websocket_register_market() for market news';

    private const WS_DEPRECATION = 'NewsdataWebSocket::register() is deprecated and will be removed in a '
        . 'future release; use registerNews() instead, or registerMarket() for market news';

    private static function registered(): ScriptedApi
    {
        return new ScriptedApi([
            [200, [], ['status' => 'success', 'results' => ['registration_id' => 'reg-1']]],
        ]);
    }

    /** Assert that the n-th request was a POST to $path (no query string). */
    private function assertPostedTo(string $path, ScriptedApi $api, int $n = 0): void
    {
        $this->assertSame('POST', $api->methods[$n]);
        $this->assertSame($path, parse_url($api->urls[$n], PHP_URL_PATH));
    }

    /**
     * Run $call with an error handler that records every error it raises
     * (and keeps it from PHPUnit's own handler), then restore the previous
     * handler.
     *
     * @return array<int,array{0:int,1:string}> [errno, errstr] per error.
     */
    private static function errorsRaisedBy(callable $call): array
    {
        $errors = [];
        set_error_handler(function (int $errno, string $errstr) use (&$errors): bool {
            $errors[] = [$errno, $errstr];
            return true;
        });
        try {
            $call();
        } finally {
            restore_error_handler();
        }
        return $errors;
    }

    /**
     * Assert that $call throws NewsdataValidationError for $param and sends
     * nothing.
     */
    private function assertRejectedBeforeAnyRequest(ScriptedApi $api, callable $call, string $param): void
    {
        try {
            $call();
            $this->fail("expected NewsdataValidationError for {$param}");
        } catch (NewsdataValidationError $e) {
            $this->assertSame($param, $e->getParam());
        }
        $this->assertSame([], $api->urls);
    }

    // ---- news -------------------------------------------------------------

    public function testNewsPostsTheFiltersToTheNewsEndpoint(): void
    {
        $api = self::registered();

        $api->get_websocket_register_news(['q' => 'bitcoin', 'category' => 'business']);

        $this->assertPostedTo('/api/2/websocket/register/news', $api);
        $sent = $api->query(0);
        $this->assertSame('bitcoin', $sent['q']);
        $this->assertSame('business', $sent['category']);
        $this->assertArrayNotHasKey('news_type', $sent);
    }

    public function testNewsRejectsMarketId(): void
    {
        $api = new ScriptedApi([]);
        $this->assertRejectedBeforeAnyRequest($api, function () use ($api) {
            $api->get_websocket_register_news(['q' => 'x', 'market_id' => 'aapl-us-vy']);
        }, 'market_id');
    }

    public function testNewsRejectsMarketIdInRawQuery(): void
    {
        $api = new ScriptedApi([]);
        $this->assertRejectedBeforeAnyRequest($api, function () use ($api) {
            $api->get_websocket_register_news(['raw_query' => 'q=x&market_id=aapl-us-vy']);
        }, 'market_id');
    }

    // ---- market -----------------------------------------------------------

    public function testMarketPostsMarketIdToTheMarketEndpoint(): void
    {
        $api = self::registered();

        $api->get_websocket_register_market(['market_id' => ['aapl-us-vy', 'msft-us-vy'], 'language' => 'en']);

        $this->assertPostedTo('/api/2/websocket/register/market', $api);
        $sent = $api->query(0);
        $this->assertSame('aapl-us-vy,msft-us-vy', $sent['market_id']);
        $this->assertSame('en', $sent['language']);
        $this->assertArrayNotHasKey('news_type', $sent);
    }

    /** @return array<string,array{0:string}> */
    public static function newsOnlyParams(): array
    {
        return [
            'category' => ['category'],
            'exclude_category' => ['exclude_category'],
            'region' => ['region'],
        ];
    }

    /**
     * @dataProvider newsOnlyParams
     */
    public function testMarketRejectsANewsOnlyParam(string $param): void
    {
        $api = new ScriptedApi([]);
        $this->assertRejectedBeforeAnyRequest($api, function () use ($api, $param) {
            $api->get_websocket_register_market(['market_id' => 'aapl-us-vy', $param => 'x']);
        }, $param);
    }

    /**
     * @dataProvider newsOnlyParams
     */
    public function testMarketRejectsANewsOnlyParamInRawQuery(string $param): void
    {
        $api = new ScriptedApi([]);
        $this->assertRejectedBeforeAnyRequest($api, function () use ($api, $param) {
            $api->get_websocket_register_market(['raw_query' => "market_id=aapl-us-vy&{$param}=x"]);
        }, $param);
    }

    public function testUnsupportedFilterErrorNamesTheRegisterEndpoint(): void
    {
        $api = new ScriptedApi([]);
        try {
            $api->get_websocket_register_market(['market_id' => 'aapl-us-vy', 'category' => 'business']);
            $this->fail('category was accepted');
        } catch (NewsdataValidationError $e) {
            $this->assertSame(
                'Unsupported parameter for the websocket_register_market endpoint: category',
                $e->getMessage()
            );
        }
        try {
            $api->get_websocket_register_news(['market_id' => 'aapl-us-vy']);
            $this->fail('market_id was accepted');
        } catch (NewsdataValidationError $e) {
            $this->assertSame(
                'Unsupported parameter for the websocket_register_news endpoint: market_id',
                $e->getMessage()
            );
        }
    }

    // ---- raw_query and news_type ------------------------------------------

    public function testRawQueryOnlyMarketCallSendsItsParams(): void
    {
        $api = self::registered();

        $api->get_websocket_register_market(['raw_query' => 'market_id=aapl-us-vy&language=en']);

        $this->assertPostedTo('/api/2/websocket/register/market', $api);
        $sent = $api->query(0);
        $this->assertSame('aapl-us-vy', $sent['market_id']);
        $this->assertSame('en', $sent['language']);
    }

    /** @return array<string,array{0:string}> */
    public static function registerMethods(): array
    {
        return [
            'news' => ['get_websocket_register_news'],
            'market' => ['get_websocket_register_market'],
            'deprecated' => ['get_websocket_register'],
        ];
    }

    /**
     * @dataProvider registerMethods
     */
    public function testNewsTypeIsRejectedAsAParameter(string $method): void
    {
        $api = new ScriptedApi([]);
        self::errorsRaisedBy(function () use ($api, $method) {
            $this->assertRejectedBeforeAnyRequest($api, function () use ($api, $method) {
                $api->{$method}(['q' => 'x', 'news_type' => 'market']);
            }, 'news_type');
        });
    }

    /**
     * @dataProvider registerMethods
     */
    public function testNewsTypeIsRejectedInRawQuery(string $method): void
    {
        $api = new ScriptedApi([]);
        self::errorsRaisedBy(function () use ($api, $method) {
            try {
                $api->{$method}(['raw_query' => 'q=x&news_type=market']);
                $this->fail('expected NewsdataValidationError for news_type');
            } catch (NewsdataValidationError $e) {
                $this->assertSame('Unknown parameter in raw_query: news_type', $e->getMessage());
            }
        });
        $this->assertSame([], $api->urls);
    }

    // ---- filter lists -----------------------------------------------------

    public function testMarketFiltersAreTheNewsFiltersWithoutTheNewsOnlyOnesPlusMarketId(): void
    {
        $expected = array_values(array_diff(
            Constants::FILTERS['websocket_register_news'],
            ['category', 'exclude_category', 'region']
        ));
        $expected[] = 'market_id';
        sort($expected);
        $market = Constants::FILTERS['websocket_register_market'];
        sort($market);

        $this->assertSame($expected, $market);
        $this->assertCount(23, $market);
        $this->assertNotContains('news_type', $market);
        $this->assertNotContains('from_date', $market);
        $this->assertNotContains('page', $market);
    }

    public function testDeprecatedWsNewsTypeConstantKeepsItsValue(): void
    {
        $this->assertSame('news', Constants::WS_NEWS_TYPE);
        $doc = (string) (new \ReflectionClassConstant(Constants::class, 'WS_NEWS_TYPE'))->getDocComment();
        $this->assertStringContainsString('@deprecated', $doc);
    }

    // ---- deprecated get_websocket_register() ------------------------------

    public function testDeprecatedApiMethodRaisesOneNoticeAndStillRegistersNews(): void
    {
        $api = self::registered();

        $errors = self::errorsRaisedBy(function () use ($api) {
            $api->get_websocket_register(['q' => 'bitcoin', 'category' => 'business', 'region' => 'x']);
        });

        $this->assertSame([[E_USER_DEPRECATED, self::API_DEPRECATION]], $errors);
        $this->assertPostedTo('/api/2/websocket/register/news', $api);
        $sent = $api->query(0);
        $this->assertSame('business', $sent['category']);
        $this->assertArrayNotHasKey('news_type', $sent);
    }

    public function testDeprecatedApiMethodRaisesTheNoticeOnEveryCall(): void
    {
        $api = new ScriptedApi([
            [200, [], ['status' => 'success', 'results' => ['registration_id' => 'reg-1']]],
            [200, [], ['status' => 'success', 'results' => ['registration_id' => 'reg-2']]],
        ]);

        $errors = self::errorsRaisedBy(function () use ($api) {
            $api->get_websocket_register(['q' => 'a']);
            $api->get_websocket_register(['q' => 'b']);
        });

        $this->assertSame(
            [[E_USER_DEPRECATED, self::API_DEPRECATION], [E_USER_DEPRECATED, self::API_DEPRECATION]],
            $errors
        );
    }

    public function testDeprecatedApiMethodRejectsMarketId(): void
    {
        $api = new ScriptedApi([]);
        self::errorsRaisedBy(function () use ($api) {
            $this->assertRejectedBeforeAnyRequest($api, function () use ($api) {
                $api->get_websocket_register(['q' => 'x', 'market_id' => 'aapl-us-vy']);
            }, 'market_id');
        });
    }

    public function testDeprecatedApiMethodTakesTheNewsMethodsParameters(): void
    {
        $this->assertSameParameters(
            new \ReflectionMethod(NewsdataApi::class, 'get_websocket_register_news'),
            new \ReflectionMethod(NewsdataApi::class, 'get_websocket_register')
        );
    }

    // ---- NewsdataWebSocket wrappers ---------------------------------------

    public function testRegisterNewsDelegatesToTheNewsMethod(): void
    {
        $api = self::registered();

        (new NewsdataWebSocket($api))->registerNews(['q' => 'bitcoin']);

        $this->assertPostedTo('/api/2/websocket/register/news', $api);
        $this->assertSame('bitcoin', $api->query(0)['q']);
    }

    public function testRegisterMarketDelegatesToTheMarketMethod(): void
    {
        $api = self::registered();

        (new NewsdataWebSocket($api))->registerMarket(['market_id' => ['aapl-us-vy', 'msft-us-vy']]);

        $this->assertPostedTo('/api/2/websocket/register/market', $api);
        $this->assertSame('aapl-us-vy,msft-us-vy', $api->query(0)['market_id']);
    }

    public function testRegisterMarketRejectsCategory(): void
    {
        $api = new ScriptedApi([]);
        $this->assertRejectedBeforeAnyRequest($api, function () use ($api) {
            (new NewsdataWebSocket($api))->registerMarket(['market_id' => 'aapl-us-vy', 'category' => 'x']);
        }, 'category');
    }

    public function testDeprecatedRegisterRaisesOneNoticeAndStillRegistersNews(): void
    {
        $api = self::registered();
        $ws = new NewsdataWebSocket($api);

        $errors = self::errorsRaisedBy(function () use ($ws) {
            $ws->register(['q' => 'bitcoin', 'category' => 'business']);
        });

        // One notice, its own: register() does not go through the deprecated
        // API method.
        $this->assertSame([[E_USER_DEPRECATED, self::WS_DEPRECATION]], $errors);
        $this->assertPostedTo('/api/2/websocket/register/news', $api);
        $this->assertSame('bitcoin', $api->query(0)['q']);
    }

    public function testDeprecatedRegisterTakesTheRegisterNewsParameters(): void
    {
        $this->assertSameParameters(
            new \ReflectionMethod(NewsdataWebSocket::class, 'registerNews'),
            new \ReflectionMethod(NewsdataWebSocket::class, 'register')
        );
    }

    public function testTheDeprecatedMethodsAreMarkedInTheirDocblocks(): void
    {
        foreach ([
            [NewsdataApi::class, 'get_websocket_register'],
            [NewsdataWebSocket::class, 'register'],
        ] as [$class, $method]) {
            $doc = (string) (new \ReflectionMethod($class, $method))->getDocComment();
            $this->assertStringContainsString('@deprecated', $doc, "{$class}::{$method}");
        }
    }

    public function testTheNewMethodsRaiseNoNotice(): void
    {
        $api = new ScriptedApi(array_fill(0, 4, [200, [], ['status' => 'success', 'results' => []]]));
        $ws = new NewsdataWebSocket($api);

        $errors = self::errorsRaisedBy(function () use ($api, $ws) {
            $api->get_websocket_register_news(['q' => 'a']);
            $api->get_websocket_register_market(['market_id' => 'aapl-us-vy']);
            $ws->registerNews(['q' => 'b']);
            $ws->registerMarket(['market_id' => 'msft-us-vy']);
        });

        $this->assertSame([], $errors);
        $this->assertCount(4, $api->urls);
    }

    private function assertSameParameters(\ReflectionMethod $expected, \ReflectionMethod $actual): void
    {
        $describe = function (\ReflectionMethod $method): array {
            return array_map(function (\ReflectionParameter $p): array {
                return [
                    $p->getName(),
                    (string) $p->getType(),
                    $p->isDefaultValueAvailable() ? $p->getDefaultValue() : null,
                ];
            }, $method->getParameters());
        };
        $this->assertSame($describe($expected), $describe($actual));
        $this->assertSame((string) $expected->getReturnType(), (string) $actual->getReturnType());
    }
}
