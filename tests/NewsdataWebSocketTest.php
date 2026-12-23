<?php

declare(strict_types=1);

namespace NewsdataIO\Tests;

use NewsdataIO\Constants;
use NewsdataIO\Exception\NewsdataValidationError;
use NewsdataIO\Exception\NewsdataWebSocketAuthError;
use NewsdataIO\Exception\NewsdataWebSocketError;
use NewsdataIO\NewsdataApi;
use NewsdataIO\NewsdataWebSocket;
use NewsdataIO\ParamValidator;
use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/Support/PhrityStandIns.php';

/**
 * A message as phrity/websocket 4.x returns it from receive(): an object with
 * an opcode ("text", "close", "ping", "pong", ...), its content, and for a
 * close its status code.
 */
final class FakeMessage
{
    /** @var string */
    private $opcode;

    /** @var string */
    private $content;

    /** @var int */
    private $status;

    public function __construct(string $opcode, string $content = '', int $status = 1000)
    {
        $this->opcode = $opcode;
        $this->content = $content;
        $this->status = $status;
    }

    public static function close(int $status, string $reason = ''): self
    {
        return new self('close', $reason, $status);
    }

    public function getOpcode(): string
    {
        return $this->opcode;
    }

    public function getContent(): string
    {
        return $this->content;
    }

    public function getCloseStatus(): int
    {
        return $this->status;
    }
}

/**
 * A scriptable stand-in for a live WebSocket connection. The script is a list
 * of actions: a string is delivered as a text frame, a FakeMessage as that
 * message, null closes the connection, and a Throwable is raised.
 */
final class FakeConnection
{
    /** @var array<int,mixed> */
    private $script;

    /** @var int */
    public $connectionNumber;

    /** @var bool */
    public $closed = false;

    /** @var int Pings the client sent on this connection. */
    public $pings = 0;

    public function __construct(array $script, int $connectionNumber)
    {
        $this->script = $script;
        $this->connectionNumber = $connectionNumber;
    }

    /**
     * @return string|FakeMessage|null
     */
    public function receive()
    {
        if ($this->script === []) {
            return null; // nothing left: behave as a closed connection
        }
        $next = array_shift($this->script);
        if ($next instanceof \Throwable) {
            throw $next;
        }
        return $next; // string frame, a message, or null to close
    }

    public function ping(): void
    {
        $this->pings++;
    }

    public function close(): void
    {
        $this->closed = true;
    }
}

/**
 * Real-time WebSocket tests. The transport is injected via the `connector`
 * option, so these run without a live server or the phrity/websocket package.
 */
class NewsdataWebSocketTest extends TestCase
{
    /** @var array<int,FakeConnection> */
    public $connections = [];

    /** @var array<int,string> */
    public $urls = [];

    private function api(): NewsdataApi
    {
        return new NewsdataApi('key');
    }

    /**
     * Build a websocket whose connector hands out scripted fake connections.
     *
     * @param callable $scriptFor fn(int $connectionNumber): array
     */
    private function ws(callable $scriptFor, array $options = []): NewsdataWebSocket
    {
        $this->connections = [];
        $this->urls = [];

        $attempts = 0;
        $options['connector'] = function (string $url) use ($scriptFor, &$attempts) {
            $this->urls[] = $url;
            // Number connection attempts, not connections: $scriptFor may throw
            // to simulate a handshake that fails.
            $n = ++$attempts;
            $conn = new FakeConnection($scriptFor($n), $n);
            $this->connections[] = $conn;
            return $conn;
        };
        $options['reconnectDelay'] = $options['reconnectDelay'] ?? 0.001;
        $options['reconnectDelayMax'] = $options['reconnectDelayMax'] ?? 0.002;

        return new NewsdataWebSocket($this->api(), $options);
    }

    private static function articleFrame(string $id, string $title): string
    {
        return json_encode([
            'status' => 'success',
            'total_results' => 1,
            'results' => [['id' => $id, 'title' => $title]],
        ]);
    }

    public function testStreamYieldsEachResponse(): void
    {
        $ws = $this->ws(fn (int $n) => [
            self::articleFrame('a1', 'one'),
            self::articleFrame('a2', 'two'),
        ], ['reconnect' => false]);

        $titles = [];
        foreach ($ws->stream('reg-1') as $response) {
            $titles[] = $response->results[0]->title;
            if (count($titles) === 2) {
                break;
            }
        }

        $this->assertSame(['one', 'two'], $titles);
    }

    public function testStreamSendsApiKeyAndRegistrationIdInQuery(): void
    {
        $ws = $this->ws(fn (int $n) => [self::articleFrame('a1', 'one')], ['reconnect' => false]);

        foreach ($ws->stream('reg-42') as $response) {
            break;
        }

        $this->assertStringContainsString('apikey=key', $this->urls[0]);
        $this->assertStringContainsString('registration_id=reg-42', $this->urls[0]);
    }

    public function testStreamSkipsMalformedFrames(): void
    {
        $ws = $this->ws(fn (int $n) => [
            'not json at all',
            self::articleFrame('a1', 'one'),
        ], ['reconnect' => false]);

        $seen = [];
        foreach ($ws->stream('reg-1') as $response) {
            $seen[] = $response->results[0]->title;
            break;
        }

        $this->assertSame(['one'], $seen, 'the malformed frame should be skipped');
    }

    public function testPolicyViolationCloseIsPermanentAndNotRetried(): void
    {
        // reconnect stays ON to prove a permanent rejection is not retried.
        $ws = $this->ws(fn (int $n) => [
            new \RuntimeException('quota exhausted', Constants::WS_POLICY_VIOLATION),
        ]);

        try {
            foreach ($ws->stream('reg-1') as $response) {
                $this->fail('should not yield');
            }
            $this->fail('expected a NewsdataWebSocketAuthError');
        } catch (NewsdataWebSocketAuthError $e) {
            $this->assertStringContainsString('quota exhausted', $e->getMessage());
        }

        $this->assertCount(1, $this->connections, 'a permanent rejection must not retry');
    }

    public function testHandshake401IsPermanent(): void
    {
        $ws = $this->ws(fn (int $n) => [
            new \RuntimeException('Could not connect: server responded 401'),
        ]);

        $this->expectException(NewsdataWebSocketAuthError::class);
        foreach ($ws->stream('reg-1') as $response) {
            $this->fail('should not yield');
        }
    }

    public function testTransientFailureStopsWhenReconnectDisabled(): void
    {
        $ws = $this->ws(fn (int $n) => [
            new \RuntimeException('connection refused'),
        ], ['reconnect' => false]);

        try {
            foreach ($ws->stream('reg-1') as $response) {
                $this->fail('should not yield');
            }
            $this->fail('expected a NewsdataWebSocketError');
        } catch (NewsdataWebSocketAuthError $e) {
            $this->fail('a plain connection error should not be an auth error');
        } catch (NewsdataWebSocketError $e) {
            $this->assertStringContainsString('connection refused', $e->getMessage());
        }
    }

    public function testReconnectsAfterTransientDrop(): void
    {
        $ws = $this->ws(function (int $n) {
            if ($n === 1) {
                return [new \RuntimeException('connection reset')]; // transient
            }
            return [self::articleFrame('a1', 'after-reconnect')];
        });

        $titles = [];
        foreach ($ws->stream('reg-1') as $response) {
            $titles[] = $response->results[0]->title;
            break;
        }

        $this->assertSame(['after-reconnect'], $titles);
        $this->assertGreaterThanOrEqual(2, count($this->connections));
    }

    public function testStreamRejectsEmptyRegistrationId(): void
    {
        $ws = $this->ws(fn (int $n) => []);

        $this->expectException(NewsdataValidationError::class);
        foreach ($ws->stream('') as $response) {
            $this->fail('should not yield');
        }
    }

    public function testBreakingOutOfTheLoopClosesTheConnection(): void
    {
        $ws = $this->ws(fn (int $n) => [
            self::articleFrame('a1', 'one'),
            self::articleFrame('a2', 'two'),
        ], ['reconnect' => false]);

        foreach ($ws->stream('reg-1') as $response) {
            break;
        }

        $this->assertTrue($this->connections[0]->closed);
    }

    // ---- refusals: the server's error frame --------------------------------
    // On a refusal the server accepts the handshake, sends ONE error frame
    // and closes. The frame is never yielded; it is raised with the close.

    private static function errorFrame(string $code, string $message): string
    {
        return (string) json_encode([
            'status' => 'error',
            'results' => ['message' => $message, 'code' => $code],
        ]);
    }

    /**
     * The script for the first connection only; any reconnect fails the test
     * (so a client that wrongly reconnects cannot loop forever).
     */
    private static function firstConnectionOnly(array $script): callable
    {
        return function (int $n) use ($script): array {
            return $n === 1
                ? $script
                : [new NewsdataWebSocketAuthError('test guard: the client reconnected')];
        };
    }

    /** Iterate a stream to its end, collecting what it yields. */
    private static function drain(\Generator $stream, array &$yielded): void
    {
        foreach ($stream as $response) {
            $yielded[] = $response;
        }
    }

    private static function readTimeout(): \Exception
    {
        return new \WebSocket\Exception\ConnectionTimeoutException();
    }

    public function testRefusedStreamRaisesTheServerMessageOnClose1008(): void
    {
        $message = 'Your API key is invalid or the registration was not found.';
        // reconnect stays on: a permanent rejection must not be retried.
        $ws = $this->ws(self::firstConnectionOnly([
            self::errorFrame('Unauthorized', $message),
            FakeMessage::close(1008, 'Unauthorized'),
        ]));

        $yielded = [];
        try {
            self::drain($ws->stream('reg-1'), $yielded);
            $this->fail('expected NewsdataWebSocketAuthError');
        } catch (NewsdataWebSocketAuthError $e) {
            $this->assertSame($message, $e->getMessage());
            $this->assertSame('Unauthorized', $e->getErrorCode());
            $this->assertSame('error', $e->getResponseBody()['status']);
            $this->assertSame($message, $e->getResponseBody()['results']['message']);
        }
        $this->assertSame([], $yielded, 'the error frame must not be handed over as news');
        $this->assertCount(1, $this->connections);
    }

    public function testErrorFrameThenClose1011WithReconnectOffRaisesAStreamError(): void
    {
        $ws = $this->ws(fn (int $n) => [
            self::errorFrame('ServerError', 'Something went wrong on our side.'),
            FakeMessage::close(1011, 'ServerError'),
        ], ['reconnect' => false]);

        $yielded = [];
        try {
            self::drain($ws->stream('reg-1'), $yielded);
            $this->fail('expected NewsdataWebSocketError');
        } catch (NewsdataWebSocketError $e) {
            $this->assertNotInstanceOf(NewsdataWebSocketAuthError::class, $e, '1011 is transient');
            $this->assertSame('Something went wrong on our side.', $e->getMessage());
            $this->assertSame('ServerError', $e->getErrorCode());
        }
        $this->assertSame([], $yielded);
    }

    public function testErrorFrameThenNormalCloseEndsQuietlyWithReconnectOff(): void
    {
        // A clean close is not an error, even after an error frame.
        $ws = $this->ws(fn (int $n) => [
            self::errorFrame('ServerError', 'closing'),
            FakeMessage::close(1000),
        ], ['reconnect' => false]);

        $yielded = [];
        self::drain($ws->stream('reg-1'), $yielded);
        $this->assertSame([], $yielded);
    }

    public function testAPermanentCodeIsAnAuthErrorEvenWithoutACloseCode(): void
    {
        // The connection drops without a readable close status.
        $ws = $this->ws(self::firstConnectionOnly([
            self::errorFrame('DeviceLimitExceeded', 'Too many devices are streaming this registration.'),
            new \RuntimeException('connection closed'),
        ]));

        try {
            foreach ($ws->stream('reg-1') as $response) {
                $this->fail('nothing may be yielded');
            }
            $this->fail('expected NewsdataWebSocketAuthError');
        } catch (NewsdataWebSocketAuthError $e) {
            $this->assertSame('Too many devices are streaming this registration.', $e->getMessage());
            $this->assertSame('DeviceLimitExceeded', $e->getErrorCode());
        }
    }

    public function testClose1008WithoutAnErrorFrameUsesTheCloseReason(): void
    {
        $ws = $this->ws(self::firstConnectionOnly([FakeMessage::close(1008, 'ApiLimitExceeded')]));

        try {
            foreach ($ws->stream('reg-1') as $response) {
                $this->fail('nothing may be yielded');
            }
            $this->fail('expected NewsdataWebSocketAuthError');
        } catch (NewsdataWebSocketAuthError $e) {
            $this->assertSame('ApiLimitExceeded', $e->getMessage());
            $this->assertSame('ApiLimitExceeded', $e->getErrorCode());
        }
    }

    public function testClose1013IsTransientAndReconnects(): void
    {
        $ws = $this->ws(fn (int $n) => $n === 1
            ? [FakeMessage::close(1013)]
            : [self::articleFrame('a1', 'after-reconnect')]);

        foreach ($ws->stream('reg-1') as $response) {
            $this->assertSame('after-reconnect', $response->results[0]->title);
            break;
        }
        $this->assertCount(2, $this->connections);
    }

    // ---- quiet streams and keepalive (PHP-2) -------------------------------

    public function testAReadTimeoutOnAHealthyConnectionPingsAndKeepsStreaming(): void
    {
        $ws = $this->ws(fn (int $n) => [
            self::readTimeout(),
            self::articleFrame('a1', 'arrived later'),
        ], ['reconnect' => false]);

        $titles = [];
        foreach ($ws->stream('reg-1') as $response) {
            $titles[] = $response->results[0]->title;
        }
        $this->assertSame(['arrived later'], $titles);
        $this->assertCount(1, $this->connections, 'a quiet connection is not dropped');
        $this->assertSame(1, $this->connections[0]->pings, 'a keepalive ping was sent');
    }

    public function testNoAnswerToTheKeepalivePingIsATransientFailure(): void
    {
        $ws = $this->ws(fn (int $n) => [self::readTimeout(), self::readTimeout()], ['reconnect' => false]);

        try {
            foreach ($ws->stream('reg-1') as $response) {
                $this->fail('nothing may be yielded');
            }
            $this->fail('expected NewsdataWebSocketError');
        } catch (NewsdataWebSocketError $e) {
            $this->assertNotInstanceOf(NewsdataWebSocketAuthError::class, $e);
        }
        $this->assertSame(1, $this->connections[0]->pings);
    }

    public function testWithKeepaliveOffAQuietStreamJustKeepsWaiting(): void
    {
        $ws = $this->ws(fn (int $n) => [
            self::readTimeout(),
            self::readTimeout(),
            self::articleFrame('a1', 'eventually'),
        ], ['reconnect' => false, 'pingInterval' => null]);

        $titles = [];
        foreach ($ws->stream('reg-1') as $response) {
            $titles[] = $response->results[0]->title;
        }
        $this->assertSame(['eventually'], $titles);
        $this->assertSame(0, $this->connections[0]->pings);
    }

    public function testServerPingsAndPongsAreNotNews(): void
    {
        $ws = $this->ws(fn (int $n) => [
            new FakeMessage('ping'),
            new FakeMessage('pong'),
            self::articleFrame('a1', 'news'),
        ], ['reconnect' => false]);

        $titles = [];
        foreach ($ws->stream('reg-1') as $response) {
            $titles[] = $response->results[0]->title;
        }
        $this->assertSame(['news'], $titles);
    }

    // ---- failures that must not be retried (PHP-3) -------------------------

    /**
     * @group no-phrity
     */
    public function testWithoutPhrityStreamFailsAtOnce(): void
    {
        if (class_exists('WebSocket\\Client')) {
            $this->markTestSkipped('phrity/websocket is installed here');
        }
        $ws = new NewsdataWebSocket($this->api(), ['reconnectDelay' => 0.001]);

        $started = microtime(true);
        try {
            $ws->stream('reg-1')->current();
            $this->fail('expected NewsdataWebSocketError');
        } catch (NewsdataWebSocketError $e) {
            $this->assertStringContainsString('composer require phrity/websocket:^4.1', $e->getMessage());
        }
        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    /**
     * A phrity/websocket without the 4.x middleware classes: the install
     * hint names the supported version. Declares stand-in classes, so it runs
     * in its own process.
     *
     * @group no-phrity
     * @runInSeparateProcess
     */
    public function testWithAnOlderPhrityStreamNamesTheSupportedVersion(): void
    {
        if (class_exists('WebSocket\\Client')) {
            $this->markTestSkipped('phrity/websocket is installed here');
        }
        // Only the two classes stream() checks before connecting.
        eval('namespace WebSocket; class Client {}');
        eval('namespace Phrity\\Net; class Uri {}');
        $ws = new NewsdataWebSocket($this->api(), ['reconnect' => false]);

        try {
            $ws->stream('reg-1')->current();
            $this->fail('expected NewsdataWebSocketError');
        } catch (NewsdataWebSocketError $e) {
            $this->assertStringContainsString('(4.x)', $e->getMessage());
            $this->assertStringContainsString('composer require phrity/websocket:^4.1', $e->getMessage());
        }
    }

    /**
     * The same older phrity/websocket with the default reconnect=true: the
     * stream must fail at once, not retry the install error forever.
     *
     * @group no-phrity
     * @runInSeparateProcess
     */
    public function testWithAnOlderPhrityStreamFailsAtOnceEvenWithReconnect(): void
    {
        if (class_exists('WebSocket\\Client')) {
            $this->markTestSkipped('phrity/websocket is installed here');
        }
        eval('namespace WebSocket; class Client {}');
        eval('namespace Phrity\\Net; class Uri {}');
        $ws = new NewsdataWebSocket($this->api(), ['reconnectDelay' => 0.001, 'reconnectDelayMax' => 0.001]);

        $started = microtime(true);
        try {
            foreach ($ws->stream('reg-1') as $ignored) {
                break;
            }
            $this->fail('expected NewsdataWebSocketError');
        } catch (NewsdataWebSocketError $e) {
            $this->assertStringContainsString('(4.x)', $e->getMessage());
            $this->assertStringContainsString('composer require phrity/websocket:^4.1', $e->getMessage());
        }
        $this->assertLessThan(1.0, microtime(true) - $started);
    }

    public function testProgrammingErrorsAreNotRetried(): void
    {
        $ws = $this->ws(function (int $n): array {
            if ($n === 1) {
                throw new \TypeError('a bug, not a network problem');
            }
            return [new NewsdataWebSocketAuthError('test guard: the client reconnected')];
        });

        $this->expectException(\TypeError::class);
        $ws->stream('reg-1')->current();
    }

    // ---- reconnect delay (PHP-7) -------------------------------------------

    public function testTheReconnectDelayResetsOnConnectButGrowsWhileTheServerRefuses(): void
    {
        $sleeps = [];
        $serverError = self::errorFrame('ServerError', 'temporarily unavailable');
        $ws = $this->ws(function (int $n) use ($serverError): array {
            if ($n <= 2) {
                throw new \RuntimeException('handshake failed'); // never connects
            }
            if ($n === 3) {
                return [new \RuntimeException('connection reset')]; // connects, then drops
            }
            if ($n <= 6) {
                return [$serverError, FakeMessage::close(1011, 'ServerError')]; // accept, refuse
            }
            return [self::articleFrame('a1', 'finally')];
        }, [
            'reconnectDelay' => 0.25,
            'reconnectDelayMax' => 30.0,
            'sleeper' => function (float $seconds) use (&$sleeps): void {
                $sleeps[] = $seconds;
            },
        ]);

        foreach ($ws->stream('reg-1') as $response) {
            if (($response->status ?? null) === 'success') {
                break;
            }
        }
        // 0.25, 0.5: failed handshakes double. 0.25: a connect resets it.
        // 0.5, 1, 2: refused connections restore the pre-connect delay and double.
        $this->assertSame([0.25, 0.5, 0.25, 0.5, 1.0, 2.0], $sleeps);
    }

    // ---- query management -------------------------------------------------

    public function testRegisterFiltersTakeNoNewsType(): void
    {
        // The register endpoint selects the feed, so news_type is no filter
        // and a caller-supplied one is rejected.
        $filters = Constants::FILTERS['websocket_register_news'];
        $this->assertNotContains('news_type', $filters);
        $this->assertContains('q', $filters);
        // No date or paging filters on a registered query.
        $this->assertNotContains('from_date', $filters);
        $this->assertNotContains('page', $filters);
        $this->assertNotContains('size', $filters);
    }

    // ---- API version 2 ----------------------------------------------------
    // The real-time service moved to API version 2: the management endpoints
    // sit under /2/ and a registration takes the v2 filter vocabulary only.

    public function testRegisterTakesTheV2FilterNames(): void
    {
        $filters = Constants::FILTERS['websocket_register_news'];
        foreach ([
            'q_in_title', 'q_in_meta', 'exclude_country', 'exclude_category',
            'exclude_language', 'source_url', 'exclude_source_url',
            'source_priority', 'content', 'remove_duplicate', 'exclude_field',
        ] as $name) {
            $this->assertContains($name, $filters, $name);
        }
    }

    public function testRegisterNoLongerTakesTheV1FilterNames(): void
    {
        $filters = Constants::FILTERS['websocket_register_news'];
        foreach ([
            'qintitle', 'qinmeta', 'excludecountry', 'excludecategory',
            'excludelanguage', 'domain', 'domainurl', 'excludedomain',
            'excludedomainurl', 'prioritydomain', 'full_content',
            'removeduplicate', 'excludefield',
        ] as $name) {
            $this->assertNotContains($name, $filters, $name);
        }
    }

    public function testRegisterRejectsAV1FilterName(): void
    {
        $this->expectException(NewsdataValidationError::class);
        $this->api()->get_websocket_register_news(['qintitle' => 'pizza']);
    }

    public function testRegisterKeepsTheV2SourceUrlMutexGroup(): void
    {
        $this->expectException(NewsdataValidationError::class);
        ParamValidator::validate('websocket_register_news', [
            'source_url' => 'a.com',
            'exclude_source_url' => 'b.com',
        ]);
    }

    public function testWebsocketEndpointsUseTheRightHttpMethods(): void
    {
        $this->assertSame('POST', Constants::ENDPOINT_METHODS['websocket_register_news']);
        $this->assertSame('POST', Constants::ENDPOINT_METHODS['websocket_register_market']);
        $this->assertSame('DELETE', Constants::ENDPOINT_METHODS['websocket_delete']);
        // fetch is absent, so it falls through to GET.
        $this->assertArrayNotHasKey('websocket_fetch', Constants::ENDPOINT_METHODS);
    }

    public function testWebsocketEndpointPathsAreRegistered(): void
    {
        // The endpoint path carries the API version; real-time is v2 only.
        $this->assertSame('2/websocket/register/news', Constants::ENDPOINTS['websocket_register_news']);
        $this->assertSame('2/websocket/register/market', Constants::ENDPOINTS['websocket_register_market']);
        $this->assertSame('2/websocket/fetch', Constants::ENDPOINTS['websocket_fetch']);
        $this->assertSame('2/websocket/delete', Constants::ENDPOINTS['websocket_delete']);
    }

    public function testDeleteRejectsEmptyRegistrationId(): void
    {
        $this->expectException(NewsdataValidationError::class);
        $this->api()->get_websocket_delete('');
    }
}
