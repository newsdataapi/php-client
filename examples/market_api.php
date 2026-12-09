<?php

require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/config.php';

use NewsdataIO\Exception\NewsdataException;
use NewsdataIO\NewsdataApi;

// market_id takes a listing id (aapl-us-vy), not a bare ticker; each
// article's market_id field lists the ids it mentions.
$data = [
    'q'         => 'apple',
    'market_id' => 'aapl-us-vy',
];

try {
    $newsdataApiObj = new NewsdataApi(NEWSDATA_API_KEY);
    $response = $newsdataApiObj->get_market($data);
    var_dump($response);
} catch (NewsdataException $e) {
    echo 'Request failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
