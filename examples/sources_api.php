<?php

require_once __DIR__ . '/../autoload.php';
require_once __DIR__ . '/config.php';

use NewsdataIO\Exception\NewsdataException;
use NewsdataIO\NewsdataApi;

$data = [
    'country'  => 'us',
    'language' => 'en',
    'category' => 'business',
];

try {
    $newsdataApiObj = new NewsdataApi(NEWSDATA_API_KEY);
    $response = $newsdataApiObj->get_sources($data);
    var_dump($response);
} catch (NewsdataException $e) {
    echo 'Request failed: ' . $e->getMessage() . PHP_EOL;
    exit(1);
}
