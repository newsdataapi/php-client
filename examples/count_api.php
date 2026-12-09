<?php

require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/config.php';

use NewsdataIO\Exception\NewsdataException;
use NewsdataIO\NewsdataApi;

// from_date and to_date are optional on the v2 count endpoints.
$base = [
    'from_date' => '2024-01-01',
    'to_date'   => '2024-01-31',
    'interval'  => 'day',
];

try {
    $newsdataApiObj = new NewsdataApi(NEWSDATA_API_KEY);
    $news   = $newsdataApiObj->get_count_news($base + ['q' => 'election']);
    $crypto = $newsdataApiObj->get_count_crypto($base + ['coin' => 'btc']);
    // market_id takes a listing id (aapl-us-vy), not a bare ticker.
    $market = $newsdataApiObj->get_count_market($base + ['market_id' => 'aapl-us-vy']);

    var_dump($news, $crypto, $market);
} catch (NewsdataException $e) {
    echo 'Request failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
