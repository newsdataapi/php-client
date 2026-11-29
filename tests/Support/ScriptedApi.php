<?php

declare(strict_types=1);

namespace NewsdataIO\Tests\Support;

use NewsdataIO\NewsdataApi;

/**
 * A NewsdataApi whose HTTP layer is scripted: each request takes the next
 * [status, headers, body] from the script, the requested URLs are recorded,
 * and sleeps are recorded instead of slept. Nothing touches the network.
 */
class ScriptedApi extends NewsdataApi
{
    /** @var array<int,array{0:int,1:array<string,string>,2:string}> */
    private $script;

    /** @var array<int,string> */
    public $urls = [];

    /** @var array<int,string> */
    public $methods = [];

    /** @var array<int,float> */
    public $sleeps = [];

    /**
     * @param array<int,array{0:int,1:array<string,string>,2:array|string}> $script
     *        Bodies given as arrays are JSON-encoded.
     */
    public function __construct(array $script)
    {
        parent::__construct('key');
        $this->setRetries(1, 0.0); // tests that exercise retries set their own
        $this->script = array_map(function (array $step): array {
            [$status, $headers, $body] = $step;
            return [$status, $headers, is_string($body) ? $body : (string) json_encode($body)];
        }, $script);
    }

    /** @return array{0:int,1:array<string,string>,2:string} */
    protected function httpGet(string $url, string $method = 'GET'): array
    {
        $this->urls[] = $url;
        $this->methods[] = $method;
        if ($this->script === []) {
            throw new \LogicException("unexpected request: {$url}");
        }
        return array_shift($this->script);
    }

    protected function sleepSeconds(float $seconds): void
    {
        $this->sleeps[] = $seconds;
    }

    /** The query parameters of the n-th request (0-based). */
    public function query(int $n): array
    {
        parse_str((string) parse_url($this->urls[$n], PHP_URL_QUERY), $params);
        return $params;
    }
}
