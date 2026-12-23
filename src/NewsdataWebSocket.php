<?php

declare(strict_types=1);

namespace NewsdataIO;

use NewsdataIO\Exception\NewsdataValidationError;
use NewsdataIO\Exception\NewsdataWebSocketAuthError;
use NewsdataIO\Exception\NewsdataWebSocketError;

/**
 * NewsData.io real-time WebSocket service.
 *
 * Registers, lists, and deletes the account's real-time queries (delegating to
 * {@see NewsdataApi}) and streams the responses for a registered query:
 *
 *     $api = new NewsdataApi('YOUR_API_KEY');
 *     $ws  = new NewsdataWebSocket($api);
 *
 *     $registered = $ws->registerNews(['q' => 'bitcoin']);
 *     $id = $registered->results->registration_id;
 *
 *     foreach ($ws->stream($id) as $response) {
 *         foreach ($response->results as $article) {
 *             echo $article->title, PHP_EOL;
 *         }
 *     }
 *
 * For financial-market news, register with `registerMarket()` instead (for
 * example `['market_id' => ['aapl-us-vy', 'msft-us-vy']]`); it needs market
 * access on the plan.
 *
 * `stream()` is a generator: `break` out of the loop to stop, and the
 * connection is closed for you.
 *
 * Transient drops (network errors, server restarts, abnormal closes) are
 * reconnected automatically with a capped exponential backoff; pass
 * `'reconnect' => false` to stop on the first disconnect. A permanent
 * rejection always throws {@see NewsdataWebSocketAuthError} and is never
 * retried. The error response the server sends with a refusal is never
 * yielded: it becomes the thrown error's message, error code and response
 * body.
 *
 * A quiet stream is not a failure: when nothing arrives for `pingInterval`
 * seconds the client sends a ping, and only if nothing arrives within
 * `pingTimeout` more seconds is the connection treated as dead (and
 * reconnected).
 *
 * Streaming needs the optional `phrity/websocket` package (PHP 8.1+; tested
 * with 4.1):
 *
 *     composer require phrity/websocket:^4.1
 *
 * The REST management calls below work without it, on every supported PHP.
 */
class NewsdataWebSocket
{
    /** @var NewsdataApi */
    private $api;

    /** @var string */
    private $baseUrl;

    /** @var bool */
    private $reconnect;

    /** @var float */
    private $reconnectDelay;

    /** @var float */
    private $reconnectDelayMax;

    /** @var int */
    private $handshakeTimeout;

    /** @var float|null Seconds of silence before a keepalive ping; null turns keepalive off. */
    private $pingInterval;

    /** @var float Seconds to wait for anything after a keepalive ping. */
    private $pingTimeout;

    /** @var callable|null Injection point for tests. */
    private $connector;

    /** @var callable|null Injection point for tests: fn(float $seconds). */
    private $sleeper;

    /** @var bool */
    private $closed = false;

    /** @var mixed The live connection, while one is open. */
    private $connection;

    /** @var float How long the next read may wait, in seconds (applied after the handshake). */
    private $readTimeout = Constants::WS_PING_INTERVAL;

    /**
     * @param NewsdataApi $api     Supplies the API key and performs the
     *                             management HTTP calls. Not closed by this
     *                             class.
     * @param array       $options baseUrl, reconnect, reconnectDelay,
     *                             reconnectDelayMax, handshakeTimeout (the
     *                             opening handshake only), pingInterval and
     *                             pingTimeout (keepalive; pingInterval null
     *                             turns it off), connector and sleeper
     *                             (callables, for tests).
     */
    public function __construct(NewsdataApi $api, array $options = [])
    {
        $this->api = $api;
        $this->baseUrl = $options['baseUrl'] ?? Constants::WS_BASE_URL;
        $this->reconnect = $options['reconnect'] ?? true;
        $this->reconnectDelay = (float) ($options['reconnectDelay'] ?? Constants::WS_RECONNECT_DELAY);
        $this->reconnectDelayMax = (float) ($options['reconnectDelayMax'] ?? Constants::WS_RECONNECT_DELAY_MAX);
        $this->handshakeTimeout = (int) ($options['handshakeTimeout'] ?? Constants::WS_HANDSHAKE_TIMEOUT);
        $this->pingInterval = array_key_exists('pingInterval', $options)
            ? ($options['pingInterval'] === null ? null : (float) $options['pingInterval'])
            : Constants::WS_PING_INTERVAL;
        $this->pingTimeout = (float) ($options['pingTimeout'] ?? Constants::WS_PING_TIMEOUT);
        $this->connector = $options['connector'] ?? null;
        $this->sleeper = $options['sleeper'] ?? null;
    }

    // ---- query management -------------------------------------------------

    /**
     * Register a real-time news query.
     *
     * @see NewsdataApi::get_websocket_register_news()
     *
     * @param array $data
     *
     * @return array|object
     */
    public function registerNews(array $data = [])
    {
        return $this->api->get_websocket_register_news($data);
    }

    /**
     * Register a real-time financial-market query; needs market access on the
     * plan.
     *
     * @see NewsdataApi::get_websocket_register_market()
     *
     * @param array $data
     *
     * @return array|object
     */
    public function registerMarket(array $data = [])
    {
        return $this->api->get_websocket_register_market($data);
    }

    /**
     * Register a real-time news query, after raising an `E_USER_DEPRECATED`
     * notice on every call. Takes exactly the parameters of registerNews().
     *
     * @deprecated Use registerNews() instead, or registerMarket() for market
     *             news. register() will be removed in a future release.
     *
     * @see NewsdataApi::get_websocket_register_news()
     *
     * @param array $data
     *
     * @return array|object
     */
    public function register(array $data = [])
    {
        trigger_error(
            'NewsdataWebSocket::register() is deprecated and will be removed in a future release; '
            . 'use registerNews() instead, or registerMarket() for market news',
            E_USER_DEPRECATED
        );
        return $this->api->get_websocket_register_news($data);
    }

    /**
     * List the account's registered real-time queries.
     *
     * @see NewsdataApi::get_websocket_fetch()
     *
     * @return array|object
     */
    public function fetch()
    {
        return $this->api->get_websocket_fetch();
    }

    /**
     * Delete a registered real-time query.
     *
     * @see NewsdataApi::get_websocket_delete()
     *
     * @param string $registrationId
     *
     * @return array|object
     */
    public function delete(string $registrationId)
    {
        return $this->api->get_websocket_delete($registrationId);
    }

    // ---- streaming --------------------------------------------------------

    /**
     * Build the handshake URL.
     */
    private function url(string $registrationId): string
    {
        return $this->baseUrl
            . '?apikey=' . rawurlencode($this->api->apiKeyForWebSocket())
            . '&registration_id=' . rawurlencode($registrationId);
    }

    private function nextDelay(float $delay): float
    {
        return min($delay * 2, $this->reconnectDelayMax);
    }

    /**
     * Connect and yield each response for $registrationId as it arrives.
     *
     * Responses have `status`, `total_results` and `results` keys, and their
     * articles carry the same v2 layout as {@see NewsdataApi::get_news()}
     * results — or as {@see NewsdataApi::get_market()} results for a market
     * registration (with `market_id` and `ticker`, no `category` or
     * `ai.region`). They are decoded the same way the REST methods decode
     * theirs.
     *
     * @param string $registrationId
     *
     * @return \Generator<int, array|object>
     */
    public function stream(string $registrationId): \Generator
    {
        if ($registrationId === '') {
            throw new NewsdataValidationError(
                'registrationId must be a non-empty string',
                'registration_id'
            );
        }
        // Fail at once, not on every reconnect attempt.
        if ($this->connector === null && !self::phrityInstalled()) {
            throw new NewsdataWebSocketError(
                'Real-time streaming needs the phrity/websocket package (4.x): '
                . 'composer require phrity/websocket:^4.1'
            );
        }

        $url = $this->url($registrationId);
        $delay = $this->reconnectDelay;
        $this->closed = false;

        try {
            while (!$this->isClosed()) {
                $client = null;
                // The error response the server sends right before it closes a
                // refused connection. Never yielded: raised with that close.
                $errorResponse = null;

                try {
                    $client = $this->connect($url);
                    $this->connection = $client;
                    // reset after a successful connect, unless the server refuses it
                    $refusedDelay = $delay;
                    $delay = $this->reconnectDelay;

                    $closeStatus = null;
                    $closeReason = '';
                    $awaitingPong = false;
                    $this->readTimeout = $this->pingInterval ?? Constants::WS_IDLE_READ_TIMEOUT;

                    while (!$this->isClosed()) {
                        try {
                            $message = $client->receive();
                        } catch (\Exception $e) {
                            if (!self::isReadTimeout($e)) {
                                throw $e;
                            }
                            // Nothing arrived for a while. That is not a failure;
                            // check the connection is alive with a ping.
                            if ($this->pingInterval === null || !method_exists($client, 'ping')) {
                                continue;
                            }
                            if ($awaitingPong) {
                                throw new NewsdataWebSocketError(
                                    'connection lost: no reply to the keepalive ping',
                                    null,
                                    null,
                                    $e
                                );
                            }
                            $client->ping();
                            $awaitingPong = true;
                            $this->readTimeout = $this->pingTimeout;
                            continue;
                        }
                        // Anything at all (a pong included) shows the connection is alive.
                        $awaitingPong = false;
                        $this->readTimeout = $this->pingInterval ?? Constants::WS_IDLE_READ_TIMEOUT;

                        if ($message === null) {
                            break; // connection closed
                        }
                        [$kind, $payload, $status] = self::classify($message);
                        if ($kind === 'close') {
                            $closeStatus = $status;
                            $closeReason = $payload;
                            break;
                        }
                        if ($kind !== 'text') {
                            continue; // ping / pong / binary
                        }
                        $decoded = $this->decode($payload);
                        if ($decoded === null) {
                            continue; // skip malformed frames
                        }
                        if (self::field($decoded, 'status') === 'error') {
                            // sent right before the server closes the connection:
                            // raise it with that close, and keep backing off
                            $errorResponse = self::toArray($decoded);
                            $delay = $refusedDelay;
                            continue;
                        }
                        yield $decoded;
                    }

                    if ($closeStatus === Constants::WS_POLICY_VIOLATION) {
                        throw $this->authError($errorResponse, $closeReason);
                    }
                    if ($closeStatus !== null && !in_array($closeStatus, [1000, 1001], true)) {
                        // An abnormal close (1011 server error, 1013 slow client, ...): transient.
                        throw $this->streamError($errorResponse, "connection closed ({$closeStatus})");
                    }
                    // A normal close: reconnect, or end the stream when reconnect is off.
                } catch (\Exception $e) {
                    // Only \Exception: a programming error (\Error, \TypeError) is not
                    // a network problem and is never retried.
                    if ($this->isClosed()) {
                        return;
                    }
                    $auth = $this->permanentAuthError($e, $errorResponse);
                    if ($auth !== null) {
                        throw $auth;
                    }
                    if (!$this->reconnect) {
                        throw $this->transientError($e, $errorResponse);
                    }
                } finally {
                    $this->closeConnection($client);
                }

                if ($this->isClosed()) {
                    return;
                }
                if (!$this->reconnect) {
                    return;
                }
                $this->sleepSeconds($delay);
                $delay = $this->nextDelay($delay);
            }
        } finally {
            $this->close();
        }
    }

    /**
     * Open one connection. Uses the injected connector when present (tests),
     * otherwise the phrity/websocket client.
     *
     * @return mixed
     */
    private function connect(string $url)
    {
        if ($this->connector !== null) {
            return ($this->connector)($url);
        }

        // Referenced dynamically: phrity/websocket is an optional dependency,
        // so the classes need not exist for this file to load or analyse.
        $clientClass = 'WebSocket\\Client';
        $uriClass = 'Phrity\\Net\\Uri';
        $closeHandlerClass = 'WebSocket\\Middleware\\CloseHandler';
        $pingResponderClass = 'WebSocket\\Middleware\\PingResponder';
        $callbackClass = 'WebSocket\\Middleware\\Callback';

        if (
            !class_exists($clientClass)
            || !class_exists($uriClass)
            || !class_exists($closeHandlerClass)
            || !class_exists($pingResponderClass)
            || !class_exists($callbackClass)
        ) {
            throw new NewsdataWebSocketError(
                'Real-time streaming needs the phrity/websocket package (4.x): '
                . 'composer require phrity/websocket:^4.1'
            );
        }

        $client = new $clientClass(new $uriClass($url));
        // phrity applies this timeout to every read; it is meant for the
        // opening handshake only, so reads switch to $this->readTimeout below.
        $client->setTimeout($this->handshakeTimeout);
        // Acknowledge the server's close and answer its pings.
        $client->addMiddleware(new $closeHandlerClass());
        $client->addMiddleware(new $pingResponderClass());
        // Runs before each read of a message (not during the handshake), with
        // the live connection: that is where the read timeout can be set.
        $client->addMiddleware(new $callbackClass(function ($stack, $connection) {
            $connection->getStream()->setTimeout($this->readTimeout);
            return $stack->handleIncoming();
        }));
        $client->connect();
        return $client;
    }

    /**
     * Whether phrity/websocket 4.x is installed: the client and the 4.x
     * middleware classes connect() uses. An older version has the client but
     * not the middleware, and must fail here, before the reconnect loop.
     */
    private static function phrityInstalled(): bool
    {
        return class_exists('WebSocket\\Client')
            && class_exists('Phrity\\Net\\Uri')
            && class_exists('WebSocket\\Middleware\\CloseHandler')
            && class_exists('WebSocket\\Middleware\\PingResponder')
            && class_exists('WebSocket\\Middleware\\Callback');
    }

    /** Whether $e is phrity's read timeout (no data within the read timeout). */
    private static function isReadTimeout(\Throwable $e): bool
    {
        return is_a($e, 'WebSocket\\Exception\\ConnectionTimeoutException');
    }

    /**
     * Sort a received message into [kind, payload, close status]: kind is
     * "text", "close", "ping", "pong", "binary" or "other".
     *
     * phrity/websocket 4.x returns message objects with an opcode; a plain
     * string is a text frame.
     *
     * @param mixed $message
     *
     * @return array{0:string,1:string,2:int}
     */
    private static function classify($message): array
    {
        if (is_string($message)) {
            return ['text', $message, 0];
        }
        if (is_object($message) && method_exists($message, 'getOpcode')) {
            $opcode = (string) $message->getOpcode();
            $content = method_exists($message, 'getContent') ? (string) $message->getContent() : '';
            if ($opcode === 'close') {
                // 1005: "no status received"
                $status = method_exists($message, 'getCloseStatus') ? (int) $message->getCloseStatus() : 1005;
                return ['close', $content, $status];
            }
            return [$opcode, $content, 0];
        }
        if (is_object($message) && method_exists($message, 'getContent')) {
            return ['text', (string) $message->getContent(), 0];
        }
        return ['other', '', 0];
    }

    /**
     * Decode one frame, returning null when it isn't a JSON object.
     *
     * @return array|object|null
     */
    private function decode(string $payload)
    {
        $decoded = json_decode($payload, $this->api->isDecodingJsonAsArray());
        if (json_last_error() !== JSON_ERROR_NONE) {
            return null; // skip malformed frames
        }
        if (!is_array($decoded) && !($decoded instanceof \stdClass)) {
            return null;
        }
        return $decoded;
    }

    /**
     * @param mixed $body
     *
     * @return mixed
     */
    private static function field($body, string $name)
    {
        if (is_array($body)) {
            return $body[$name] ?? null;
        }
        if (is_object($body)) {
            return $body->{$name} ?? null;
        }
        return null;
    }

    /**
     * @param array|object $decoded
     */
    private static function toArray($decoded): ?array
    {
        if (is_array($decoded)) {
            return $decoded;
        }
        $array = json_decode((string) json_encode($decoded), true);
        return is_array($array) ? $array : null;
    }

    /** The human-readable message in a server error response, if any. */
    private static function frameMessage(?array $errorResponse): ?string
    {
        $results = $errorResponse['results'] ?? null;
        if (is_string($results) && $results !== '') {
            return $results;
        }
        $message = is_array($results) ? ($results['message'] ?? null) : null;
        return is_string($message) && $message !== '' ? $message : null;
    }

    /** The error code in a server error response (e.g. "Unauthorized"), if any. */
    private static function frameCode(?array $errorResponse): ?string
    {
        $results = $errorResponse['results'] ?? null;
        $code = is_array($results) ? ($results['code'] ?? null) : null;
        return is_string($code) && $code !== '' ? $code : null;
    }

    /**
     * The error for a permanent rejection: the server's message and code when
     * it sent an error response, else the close reason (the bare code).
     */
    private function authError(?array $errorResponse, string $reason, ?\Throwable $previous = null): NewsdataWebSocketAuthError
    {
        return new NewsdataWebSocketAuthError(
            self::frameMessage($errorResponse) ?? ($reason !== '' ? $reason : 'connection rejected'),
            $errorResponse,
            self::frameCode($errorResponse) ?? ($reason !== '' ? $reason : null),
            $previous
        );
    }

    /** A transient stream error, carrying the server's error response if any. */
    private function streamError(?array $errorResponse, string $fallback, ?\Throwable $previous = null): NewsdataWebSocketError
    {
        return new NewsdataWebSocketError(
            self::frameMessage($errorResponse) ?? $fallback,
            $errorResponse,
            self::frameCode($errorResponse),
            $previous
        );
    }

    /**
     * The auth error to throw if the failure is a permanent rejection,
     * else null (the caller then treats it as transient and reconnects).
     *
     * On a refusal the server accepts the handshake, sends one error response
     * ({"status":"error","results":{"message":...,"code":...}}) and closes.
     * Close 1008 is permanent: bad apikey, unknown registration_id, or no
     * market access for a market registration (Unauthorized,
     * InvalidRequest), exhausted credits (ApiLimitExceeded,
     * ApiKeyLimitExceeded), or too many devices on one registration_id
     * (DeviceLimitExceeded); the close reason is that bare code. 1011
     * (server error) and 1013 (the client read too slowly) are transient. A
     * handshake 401 / 403 is permanent too.
     *
     * When the connection drops without a readable close status, an error
     * response carrying one of the permanent codes still counts as permanent.
     */
    private function permanentAuthError(\Exception $e, ?array $errorResponse): ?NewsdataWebSocketAuthError
    {
        if ($e instanceof NewsdataWebSocketAuthError) {
            return $e;
        }
        if ($e instanceof NewsdataWebSocketError) {
            return null; // already classified as transient
        }
        if ($e->getCode() === Constants::WS_POLICY_VIOLATION) {
            return $this->authError($errorResponse, $e->getMessage(), $e);
        }
        $frameCode = self::frameCode($errorResponse);
        if ($frameCode !== null && in_array($frameCode, Constants::WS_PERMANENT_CODES, true)) {
            return $this->authError($errorResponse, '', $e);
        }
        $message = $e->getMessage();
        if (strpos($message, '401') !== false || strpos($message, '403') !== false) {
            return new NewsdataWebSocketAuthError('connection rejected', null, null, $e);
        }
        return null;
    }

    /** Wrap a transient failure; used only when reconnect is disabled. */
    private function transientError(\Exception $e, ?array $errorResponse): NewsdataWebSocketError
    {
        if ($e instanceof NewsdataWebSocketError) {
            return $e;
        }
        return $this->streamError($errorResponse, 'connection error: ' . $e->getMessage(), $e);
    }

    private function sleepSeconds(float $seconds): void
    {
        if ($this->sleeper !== null) {
            ($this->sleeper)($seconds);
            return;
        }
        if ($seconds > 0) {
            usleep((int) round($seconds * 1000000));
        }
    }

    /**
     * @param mixed $client
     */
    private function closeConnection($client): void
    {
        $this->connection = null;
        if ($client === null) {
            return;
        }
        try {
            // Already closed (e.g. the server closed it): phrity's close() would
            // first reconnect, since sending needs a connection.
            if (method_exists($client, 'isConnected') && !$client->isConnected()) {
                return;
            }
            if (method_exists($client, 'close')) {
                $client->close();
            }
            if (method_exists($client, 'disconnect')) {
                $client->disconnect();
            }
        } catch (\Throwable $ignored) {
            // already closing
        }
    }

    /**
     * Whether {@see close()} has been called.
     *
     * Marked impure so static analysis does not fold the flag to its last
     * assigned value: the stream loop yields, and the caller may close the
     * connection from outside between yields.
     *
     * @phpstan-impure
     */
    private function isClosed(): bool
    {
        return $this->closed;
    }

    /** Close the active connection, ending any in-flight {@see stream()}. */
    public function close(): void
    {
        $this->closed = true;
        $this->closeConnection($this->connection);
    }
}
