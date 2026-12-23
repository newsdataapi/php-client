<?php

/**
 * Real-time news streaming.
 *
 *   NEWSDATA_API_KEY=<your key> php examples/websocket.php
 *
 * Streaming needs the optional phrity/websocket package, version 4 (PHP 8.1+):
 *
 *   composer require phrity/websocket:^4.1
 *
 * Articles are matched by a registered query. If NEWSDATA_REGISTRATION_ID is
 * set, that query is streamed directly; otherwise this registers a demo query
 * first and prints the resulting registration_id so you can reuse it on the
 * next run — or remove it later with $ws->delete($id). The demo query is a
 * news query (q="pizza"); set NEWSDATA_WS_TYPE=market for a financial-market
 * query instead (market_id aapl-us-vy and msft-us-vy, which needs market
 * access on your plan). Market articles also carry the tickers they mention.
 *
 *   NEWSDATA_API_KEY=<your key> NEWSDATA_WS_TYPE=market php examples/websocket.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../vendor/autoload.php';

use NewsdataIO\Exception\NewsdataAPIError;
use NewsdataIO\Exception\NewsdataWebSocketAuthError;
use NewsdataIO\Exception\NewsdataWebSocketError;
use NewsdataIO\NewsdataApi;
use NewsdataIO\NewsdataWebSocket;

$apiKey = getenv('NEWSDATA_API_KEY');
if ($apiKey === false || $apiKey === '') {
    fwrite(STDERR, "Set NEWSDATA_API_KEY in your environment before running this example.\n");
    exit(1);
}

const DEMO_MARKET_IDS = ['aapl-us-vy', 'msft-us-vy']; // Apple and Microsoft listings

$api = new NewsdataApi($apiKey);
$ws = new NewsdataWebSocket($api);

/**
 * Register the demo query — a market query when NEWSDATA_WS_TYPE=market,
 * otherwise q="pizza" — and return its registration_id. Registering an
 * identical query again answers HTTP 409 with the existing id in the response
 * body — reuse it instead of failing.
 */
function registerDemoQuery(NewsdataWebSocket $ws): string
{
    try {
        if (getenv('NEWSDATA_WS_TYPE') === 'market') {
            $query = 'market_id=' . implode(',', DEMO_MARKET_IDS);
            $response = $ws->registerMarket(['market_id' => DEMO_MARKET_IDS]);
        } else {
            $query = 'q="pizza"';
            $response = $ws->registerNews(['q' => 'pizza']);
        }
        $id = $response->results->registration_id;
        echo "registered demo query {$query} -> {$id}\n";
        return $id;
    } catch (NewsdataAPIError $e) {
        // getResponseBody() decodes to an array regardless of the client's
        // setDecodeJsonAsArray() setting.
        $body = $e->getResponseBody();
        $existing = $body['results']['registration_id'] ?? null;
        if ($e->getStatusCode() === 409 && $existing !== null) {
            echo "query already registered; reusing {$existing}\n";
            return $existing;
        }
        throw $e;
    }
}

$registrationId = getenv('NEWSDATA_REGISTRATION_ID') ?: registerDemoQuery($ws);

echo "streaming {$registrationId} — Ctrl-C to stop\n";

try {
    foreach ($ws->stream($registrationId) as $response) {
        foreach ($response->results as $article) {
            // market articles also list the tickers they mention
            $tickers = isset($article->ticker) && is_array($article->ticker) && $article->ticker !== []
                ? '[' . implode(', ', $article->ticker) . '] '
                : '';
            echo $tickers, $article->title, ' - ', $article->url, PHP_EOL;
        }
    }
} catch (NewsdataWebSocketAuthError $e) {
    // A refusal is never yielded as news: the server's explanation arrives
    // here, with its code (Unauthorized, ApiLimitExceeded, DeviceLimitExceeded, ...),
    // also when a market query's plan has no market access.
    fwrite(STDERR, 'rejected (' . $e->getErrorCode() . '): ' . $e->getMessage() . PHP_EOL);
    exit(1);
} catch (NewsdataWebSocketError $e) {
    fwrite(STDERR, 'stream error: ' . $e->getMessage() . PHP_EOL);
    exit(1);
}
