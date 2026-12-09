<?php

require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/config.php';

use NewsdataIO\Exception\NewsdataException;
use NewsdataIO\NewsdataApi;

// Historical news: get_news() with a from_date / to_date range.
$data = [
    'q'         => 'ronaldo',
    'from_date' => '2024-01-01',
    'to_date'   => '2024-01-31',
];

try {
    $newsdataApiObj = new NewsdataApi(NEWSDATA_API_KEY);
    $response = $newsdataApiObj->get_news($data);
    var_dump($response);
} catch (NewsdataException $e) {
    echo 'Request failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
