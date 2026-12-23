<div align="center">

![Newsdata.io logo](https://raw.githubusercontent.com/newsdataapi/php-client/main/newsdata-logo.png)

# Newsdata.io PHP Client

[![Packagist Version](https://img.shields.io/packagist/v/newsdataio/newsdataapi?logo=packagist&color=f28d1a)](https://packagist.org/packages/newsdataio/newsdataapi)
[![CI](https://img.shields.io/github/actions/workflow/status/newsdataapi/php-client/ci.yml?branch=main&logo=github&label=CI)](https://github.com/newsdataapi/php-client/actions/workflows/ci.yml)
[![codecov](https://codecov.io/gh/newsdataapi/php-client/branch/main/graph/badge.svg)](https://codecov.io/gh/newsdataapi/php-client)
[![PHP](https://img.shields.io/badge/php-%5E7.3%20%7C%7C%20%5E8.0-green?logo=php)](https://github.com/newsdataapi/php-client/blob/main/LICENSE)
[![License](https://img.shields.io/badge/license-MIT-blue)](https://github.com/newsdataapi/php-client/blob/main/LICENSE)
[![OpenAPI](https://img.shields.io/badge/OpenAPI-3.1-85EA2D)](https://newsdata.io/openapi.json)

</div>

The official PHP client for the [Newsdata.io](https://newsdata.io) REST API. It
wraps every API v2 endpoint (`news`, `market`, `crypto`, `sources`,
`count/news`, `count/market`, `count/crypto`), plus the v1 endpoints, with
client-side parameter validation, automatic retries with exponential backoff,
and a typed exception hierarchy. It also covers the real-time WebSocket service:
register, list, and delete queries, and stream the matching news as it is
published.

## Requirements

PHP 7.3+ with the `curl` and `json` extensions.

## Installation

With [Composer](https://getcomposer.org/):

```bash
composer require newsdataio/newsdataapi
```

Without Composer, include the bundled autoloader:

```php
require_once '/path/to/php-client/autoload.php';
```

## Quickstart

```php
use NewsdataIO\NewsdataApi;
use NewsdataIO\Exception\NewsdataException;

$client = new NewsdataApi('YOUR_API_KEY');

try {
    $response = $client->get_news([
        'q'        => 'bitcoin',
        'country'  => ['us', 'gb'],   // string or array of strings
        'language' => 'en',
    ]);

    foreach ($response->results as $article) {
        echo $article->title, ' - ', $article->url, PHP_EOL;
    }
} catch (NewsdataException $e) {
    echo 'Request failed: ', $e->getMessage(), PHP_EOL;
}
```

Pass `['language' => ['en', 'fr']]` and the array is sent comma-separated.
By default the response is decoded to objects; call
`$client->setDecodeJsonAsArray(true)` to get associative arrays instead.

## Endpoints

The API has two versions. v2 is the current one; the v1 methods keep working
unchanged.

### v2

| Method | Endpoint | Notes |
|--------|----------|-------|
| `get_news($data)` | `/2/news` | Latest news, or historical with `from_date` / `to_date` |
| `get_market($data)` | `/2/market` | Market / financial news |
| `get_crypto($data)` | `/2/crypto` | Cryptocurrency news |
| `get_sources($data)` | `/2/sources` | Available sources |
| `get_count_news($data)` | `/2/count/news` | News counts per time interval |
| `get_count_market($data)` | `/2/count/market` | Market news counts per time interval |
| `get_count_crypto($data)` | `/2/count/crypto` | Crypto news counts per time interval |
| `get_websocket_register_news($data)` | `/2/websocket/register/news` | Register a real-time news query |
| `get_websocket_register_market($data)` | `/2/websocket/register/market` | Register a real-time market news query (needs market access) |
| `get_websocket_register($data)` | `/2/websocket/register/news` | Deprecated: use `get_websocket_register_news` (or `get_websocket_register_market` for market news) |
| `get_websocket_fetch()` | `/2/websocket/fetch` | List registered queries |
| `get_websocket_delete($id)` | `/2/websocket/delete` | Delete a registered query |

v2 renames the filter vocabulary to snake_case and folds the four domain
filters into two:

| v1 | v2 |
|----|----|
| `qInTitle`, `qInMeta` | `q_in_title`, `q_in_meta` |
| `excludecountry`, `excludecategory`, `excludelanguage` | `exclude_country`, `exclude_category`, `exclude_language` |
| `domain`, `domainurl`, `excludedomain`, `excludedomainurl` | `source_url`, `exclude_source_url` |
| `prioritydomain` | `source_priority` |
| `full_content` | `content` |
| `removeduplicate`, `excludefield` | `remove_duplicate`, `exclude_field` |

`coin` and `market_id` keep their names. v2 responses carry `total_results`
and `next_page` where v1 carries `totalResults` and `nextPage`.

```php
$response = $client->get_news([
    'q_in_title' => 'tesla',
    'source_url' => 'bbc.com',
    'content'    => true,
]);

// market_id takes a listing id (aapl-us-vy), not a bare ticker.
$client->get_market(['q' => 'apple', 'market_id' => 'aapl-us-vy']);

// from_date / to_date are optional on the v2 count endpoints.
$client->get_count_news([
    'from_date' => '2024-01-01',
    'to_date'   => '2024-01-31',
    'interval'  => 'day',
]);
```

There is no `/2/archive` — `get_news()` covers historical news through
`from_date` / `to_date`.

Each `$data` value may be a single string or an array of strings. Parameter
names are case-insensitive. See the
[Newsdata.io documentation](https://newsdata.io/documentation) — or the
[OpenAPI 3.1 spec](https://newsdata.io/openapi.json) — for the full
parameter reference per endpoint.

### v1

| Method | Endpoint | Notes |
|--------|----------|-------|
| `get_latest_news($data)` | `/1/latest` | Latest news |
| `news_archive($data)` | `/1/archive` | Historical news |
| `news_sources($data)` | `/1/sources` | Available sources |
| `get_crypto_news($data)` | `/1/crypto` | Cryptocurrency news |
| `get_market_news($data)` | `/1/market` | Market / financial news |
| `get_news_count($data)` | `/1/count` | News counts: one total, or per time interval with `interval` (requires `from_date`, `to_date`) |
| `get_crypto_count($data)` | `/1/crypto/count` | Crypto news counts: one total, or per time interval with `interval` (requires dates) |
| `get_market_count($data)` | `/1/market/count` | Market news counts: one total, or per time interval with `interval` (requires dates) |

The v1 methods are called the same way, with the v1 parameter names (the `v1`
column of the mapping table in the v2 section above) — e.g.
`$client->get_news_count(['from_date' => '2024-01-01', 'to_date' => '2024-01-31'])`.
The real-time service is v2 only — there are no v1 WebSocket methods.

### Raw query

To pass a query string or full URL verbatim, use `raw_query`. It is mutually
exclusive with every other parameter and is validated against the endpoint's
allowed keys (for the v1 count endpoints it must also carry `from_date` and
`to_date`):

```php
$client->get_news(['raw_query' => 'q=bitcoin&country=us&language=en']);
```

### Paging: scroll and paginate

The news and count methods (not the sources ones) can follow the page cursor
for you. Add the control keys to the parameter array — they are not sent to
the API:

```php
// scroll: one merged response, at most max_result results (optional).
$merged = $client->get_news(['q' => 'bitcoin', 'scroll' => true, 'max_result' => 200]);
count($merged->results);

// paginate: a generator yielding one response per page, at most max_pages pages (optional).
foreach ($client->get_news(['q' => 'bitcoin', 'paginate' => true, 'max_pages' => 5]) as $page) {
    echo count($page->results), PHP_EOL;
}
```

`scroll` and `paginate` are mutually exclusive. `scroll` truncates strictly to
`max_result`; `paginate` stops at `max_pages` or when there is no next page.
Version 2 methods follow `next_page` and return `total_results` / `next_page`;
version 1 methods follow `nextPage` and return `totalResults` / `nextPage`. A
version 2 count, and a version 1 count called with `interval`, returns a list of
per-interval counts, which `scroll` merges like articles. A version 1 count
called without `interval` answers with one aggregate object in `results`:
`scroll` returns it under `aggregate`, and `paginate` stops there. Parameters, a
`raw_query` included, are validated once, before the first request. The client
sleeps one second between pages; change it with
`$client->setPaginationDelay($seconds)`.

## Client-side validation

Before any request is sent, parameters are validated and normalized. A
`NewsdataValidationError` is raised (without spending API quota) when:

- a parameter is not accepted by that endpoint;
- mutually-exclusive parameters are set together — version 2:
  `q`/`q_in_title`/`q_in_meta`, `country`/`exclude_country`,
  `category`/`exclude_category`, `language`/`exclude_language`,
  `source_url`/`exclude_source_url`; version 1: the same groups under the
  version 1 names (the domain group is
  `domain`/`domainurl`/`excludedomain`/`excludedomainurl`);
- `size` is outside 1–50;
- `sentiment_score` is set without `sentiment`, or is not a finite number;
- a version 1 count endpoint is missing `from_date` or `to_date`.

Booleans (`content`, `image`, `video`, `remove_duplicate`, and the version 1
`full_content`, `removeduplicate`) are coerced to `1` / `0`.

## Real-time news (WebSocket)

The real-time service is part of API v2. Register a query first — the returned
`registration_id` identifies it from then on:

```php
use NewsdataIO\NewsdataApi;
use NewsdataIO\NewsdataWebSocket;

$api = new NewsdataApi('YOUR_API_KEY');
$ws  = new NewsdataWebSocket($api);

$registered = $ws->registerNews(['q' => 'bitcoin', 'language' => 'en']);
$registrationId = $registered->results->registration_id;
```

`registerNews()` takes the same filter names as `get_news()` (`q`,
`q_in_title`, `country`, `exclude_country`, `source_url`, `content`,
`exclude_field`, `timezone`, …) — the date, paging and sorting filters, `id`
and `url` don't apply to a standing query.

For financial-market news, `registerMarket()` takes the filters of
`get_market()` the same way — `market_id` included (listing ids such as
`aapl-us-vy`); `category`, `exclude_category` and `region` are not accepted and
throw a `NewsdataValidationError` before any request. It needs market access on
your plan; without it the server answers 403, which throws a
`NewsdataAuthError`:

```php
$registered = $ws->registerMarket(['market_id' => ['aapl-us-vy', 'msft-us-vy']]);
```

The original `register()` still registers a news query exactly as
`registerNews()` does, but it is deprecated: every call raises an
`E_USER_DEPRECATED` notice, and it will be removed in a future release.

Registering an identical query twice throws `NewsdataAPIError` with status 409;
the existing id is in the response body. `raw_query` works with both methods,
checked against that method's filters.

`fetch()` lists every registered query: `results` is a list with one entry per
query, carrying its `registration_id`, its `stream_type` (`news` or `market`),
the filters it was registered with (`query`), how many devices are streaming it
now (`active_clients`) and when one last connected (`last_used`, UTC).
`delete($id)` removes one. Once every registration the plan allows is in use,
registering another throws a 429
`NewsdataRateLimitError` carrying the code `RegistrationLimitExceeded`; it is
not retried, since only deleting a registration frees a slot.

These also exist directly on the API object as
`get_websocket_register_news()`, `get_websocket_register_market()`,
`get_websocket_fetch()` and `get_websocket_delete()`; the deprecated
`get_websocket_register()` also raises an `E_USER_DEPRECATED` notice on every
call.

Then stream. Each response has `status`, `total_results` and `results` keys,
and its articles carry the same v2 layout as `get_news()` results (`id`, `url`,
`published_at`, …, with related fields grouped under `media`, `source` and
`ai`) — or, for a market registration, the layout of `get_market()` results,
with `market_id` and `ticker` and no `category` or `ai.region`. `stream()` is a
generator — `break` out of the loop to stop, and the connection closes for you:

```php
foreach ($ws->stream($registrationId) as $response) {
    foreach ($response->results as $article) {
        echo $article->title, ' - ', $article->url, PHP_EOL;
    }
}
```

Transient drops (network errors, server restarts, abnormal closes) are
reconnected automatically with a capped exponential backoff. Pass
`'reconnect' => false` to stop on the first disconnect instead. A permanent
rejection — bad API key or unknown
`registration_id`, missing market access (for a market registration),
exhausted API credits, or too many simultaneous devices — throws
`NewsdataWebSocketAuthError` and is **not** retried.

When it refuses a connection, the server accepts the handshake, sends one error
response — `{"status":"error","results":{"message":"…","code":"…"}}` — and
closes. The stream never yields that response: it becomes the thrown error,
whose message is the server's explanation, `getErrorCode()` its code and
`getResponseBody()` the whole response. Close code **1008** is permanent; its
reason is the bare code: `Unauthorized` or `InvalidRequest` (bad key, unknown
`registration_id`, or no market access for a market registration),
`ApiLimitExceeded` or `ApiKeyLimitExceeded` (credits used
up), `DeviceLimitExceeded` (more than 5 devices on one `registration_id`).
Every other close code — `1011` (server error) and `1013` (the client read too
slowly) included — is transient and reconnects; with `'reconnect' => false` it
throws `NewsdataWebSocketError` carrying the server's message.

A quiet stream is not a failure: news can be minutes apart. When nothing
arrives for `pingInterval` seconds (default 20) the client sends a ping, and
only when nothing comes back within `pingTimeout` more seconds (default 20) is
the connection treated as dead and reconnected.

**Each delivered article consumes 1 API credit per connected device.**

Catch it like any other client error:

```php
use NewsdataIO\Exception\NewsdataWebSocketAuthError;
use NewsdataIO\Exception\NewsdataWebSocketError;

try {
    foreach ($ws->stream($registrationId) as $response) {
        // ...
    }
} catch (NewsdataWebSocketAuthError $e) {
    echo 'rejected (', $e->getErrorCode(), '): ', $e->getMessage(), PHP_EOL;
} catch (NewsdataWebSocketError $e) {
    echo 'stream error: ', $e->getMessage(), PHP_EOL;
}
```

All connection options are optional:

```php
$ws = new NewsdataWebSocket($api, [
    // baseUrl: the production default; change it only for a staging or
    // self-hosted server.
    'baseUrl'           => 'wss://ws.newsdata.io/ws/event',
    'reconnect'         => true,   // auto-reconnect on transient drops; default true
    'reconnectDelay'    => 1.0,    // seconds before the first reconnect (doubles each retry)
    'reconnectDelayMax' => 30.0,   // cap on the reconnect delay
    'handshakeTimeout'  => 10,     // seconds to wait for the opening handshake (only)
    'pingInterval'      => 20.0,   // seconds of silence before a keepalive ping; null = no keepalive
    'pingTimeout'       => 20.0,   // seconds to wait for anything after that ping
]);
```

> **Streaming needs one extra package.** PHP has no WebSocket client in core, so
> `stream()` requires [`phrity/websocket`](https://packagist.org/packages/phrity/websocket)
> version 4 (PHP 8.1+; tested with 4.1):
>
> ```bash
> composer require phrity/websocket:^4.1
> ```
>
> It is an **optional** dependency — everything else in this SDK, including the
> `websocket/*` management endpoints above, works without it on every
> supported PHP version. `stream()` throws a `NewsdataWebSocketError` at once,
> telling you to install it, if it is missing.

Runnable example: [`examples/websocket.php`](examples/websocket.php).

## Error handling

```php
use NewsdataIO\Exception\NewsdataValidationError;
use NewsdataIO\Exception\NewsdataAuthError;
use NewsdataIO\Exception\NewsdataRateLimitError;
use NewsdataIO\Exception\NewsdataAPIError;
use NewsdataIO\Exception\NewsdataNetworkError;

try {
    $client->get_news(['q' => 'news']);
} catch (NewsdataValidationError $e) {
    // bad parameter — $e->getParam()
} catch (NewsdataAuthError $e) {
    // 401 / 403
} catch (NewsdataRateLimitError $e) {
    // 429 — $e->getRetryAfter()
} catch (NewsdataAPIError $e) {
    // other API error — $e->getStatusCode(), $e->getResponseBody()
} catch (NewsdataNetworkError $e) {
    // cURL / connectivity failure
}
```

Hierarchy (all under the `NewsdataIO\Exception` namespace):

```
NewsdataException                       (catch-all base)
├── NewsdataValidationError             (getParam())
├── NewsdataAPIError                    (getStatusCode(), getResponseBody())
│   ├── NewsdataAuthError               (401 / 403)
│   ├── NewsdataRateLimitError          (429; getRetryAfter())
│   │   ├── NewsdataApiLimitExceededError     (account credits gone)
│   │   └── NewsdataApiKeyLimitExceededError  (this key's cap gone)
│   │   (RegistrationLimitExceeded stays on NewsdataRateLimitError —
│   │    real-time registration slots, not credits)
│   └── NewsdataServerError             (5xx)
├── NewsdataNetworkError                (cURL / connectivity)
└── NewsdataWebSocketError              (real-time stream; getErrorCode(), getResponseBody())
    └── NewsdataWebSocketAuthError      (policy-violation close 1008)
```

### Upgrading from 0.x

`NewsdataIO\NewsdataAPIException`, the single exception class of 0.x, is no longer thrown
(the class still exists, marked deprecated, so old code keeps loading). A
`catch (NewsdataAPIException $e)` block now silently stops catching API errors:
catch `NewsdataException` (everything the SDK throws) or the specific
`NewsdataAPIError` / `NewsdataNetworkError` / … subclasses above instead.

## Configuration

```php
$client->setTimeouts($connectSeconds = 10, $totalSeconds = 30);
$client->setRetries($maxAttempts = 5, $backoffBaseSeconds = 2.0);
$client->setRetryBackoffMax($seconds = 60.0);
$client->setDecodeJsonAsArray(true);
$client->setProxy([
    'CURLOPT_PROXY'        => 'proxy.example.com',
    'CURLOPT_PROXYPORT'    => 8080,
    'CURLOPT_PROXYUSERPWD' => 'user:pass',
]);
$client->setLogger($psr3Logger);   // API key is redacted from logged URLs
```

Retries cover network errors, HTTP 429, and 5xx responses. A 429 waits for its
`Retry-After` (integer seconds or HTTP-date) plus one second; without the
header, backoff is exponential (`2s → 4s → 8s …`, capped). When `Retry-After`
is longer than `setRetryBackoffMax()` (default 60 s), the call throws
`NewsdataRateLimitError` at once with `getRetryAfter()` set, leaving the wait
to you. Auth and other 4xx errors are never retried.

A 429 that waiting cannot fix is never retried.
`NewsdataApiLimitExceededError` means the account's whole credit pool is
exhausted, `NewsdataApiKeyLimitExceededError` means this one key hit its own
cap while the account may still have credits; both extend
`NewsdataRateLimitError`, so existing `catch` blocks keep working.
`RegistrationLimitExceeded` is also never retried, but keeps the plain
`NewsdataRateLimitError` class — it is about real-time registration slots, not
credits, and is fixed by deleting a registration.

Response metadata for the most recent call:

```php
$client->getLastResponse()->getHttpCode();
$client->getLastResponse()->getHeaders();
```

## Development

```bash
composer install
composer test        # or: vendor/bin/phpunit
```

The test suite (`tests/`) runs entirely offline — no API key required. It
covers the parameter validator, the v1 and v2 endpoint maps, `scroll` and
`paginate`, the retry and quota rules, and the WebSocket client (query
management, and streaming over a scripted connection).

## Related libraries

Official Newsdata.io clients across languages and runtimes:

- **Python** — [newsdataapi/python-client](https://github.com/newsdataapi/python-client) ([PyPI](https://pypi.org/project/newsdataapi/))
- **Node.js** — [newsdataapi/newsdata-nodejs-client](https://github.com/newsdataapi/newsdata-nodejs-client) ([npm](https://www.npmjs.com/package/newsdata-nodejs-client))
- **React (hooks)** — [newsdataapi/newsdata-reactjs-client](https://github.com/newsdataapi/newsdata-reactjs-client) ([npm](https://www.npmjs.com/package/newsdataapi))
- **Java** — [newsdataapi/newsdata-java-sdk](https://github.com/newsdataapi/newsdata-java-sdk) ([Maven Central](https://central.sonatype.com/artifact/io.newsdata/newsdataapi))
- **.NET** — [newsdataapi/newsdata-dotnet-sdk](https://github.com/newsdataapi/newsdata-dotnet-sdk) ([NuGet](https://www.nuget.org/packages/Newsdata.Api/))
- **Go** — [newsdataapi/newsdata-go-client](https://github.com/newsdataapi/newsdata-go-client) ([pkg.go.dev](https://pkg.go.dev/github.com/newsdataapi/newsdata-go-client))
- **Dart / Flutter** — [newsdataapi/newsdata-flutter-client](https://github.com/newsdataapi/newsdata-flutter-client) ([pub.dev](https://pub.dev/packages/newsdataapi))
- **MCP Server (AI assistants)** — [newsdataapi/newsdata.io-mcp](https://github.com/newsdataapi/newsdata.io-mcp) ([PyPI](https://pypi.org/project/newsdata-mcp/))

Also see [free news datasets](https://github.com/newsdataapi/newsdata.io-free-datasets) for ML / NLP work.

## License

[MIT](https://github.com/newsdataapi/php-client/blob/main/LICENSE).
