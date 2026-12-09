<?php

declare(strict_types=1);

namespace NewsdataIO;

use NewsdataIO\Exception\NewsdataAPIError;
use NewsdataIO\Exception\NewsdataAuthError;
use NewsdataIO\Exception\NewsdataException;
use NewsdataIO\Exception\NewsdataNetworkError;
use NewsdataIO\Exception\NewsdataRateLimitError;
use NewsdataIO\Exception\NewsdataServerError;

/**
 * Transport layer for the Newsdata.io client.
 *
 * Owns the HTTP concerns: validating parameters, building the request URL,
 * executing it with retries and exponential backoff, parsing the response,
 * and mapping failures onto the typed exception hierarchy. The public
 * endpoint methods live in {@see NewsdataApi}.
 */
class NewsdataApiBase
{
    /** @var string */
    protected $apiKey;

    /** @var Response Details of the most recent request. */
    protected $response;

    /** @var int Seconds to wait for a complete response. */
    protected $timeout = Constants::DEFAULT_REQUEST_TIMEOUT;

    /** @var int Seconds to wait while connecting. */
    protected $connectionTimeout = Constants::DEFAULT_CONNECT_TIMEOUT;

    /** @var int Total request attempts (1 = no retry). */
    protected $maxRetries = Constants::DEFAULT_MAX_RETRIES;

    /** @var float Base seconds for exponential backoff. */
    protected $retryBackoff = Constants::DEFAULT_RETRY_BACKOFF;

    /** @var float Cap on a single backoff sleep, in seconds. */
    protected $retryBackoffMax = Constants::DEFAULT_RETRY_BACKOFF_MAX;

    /** @var float Seconds slept between pages in scroll / paginate mode. */
    protected $paginationDelay = Constants::DEFAULT_PAGINATION_DELAY;

    /** @var bool Decode JSON responses as associative arrays. */
    protected $decodeJsonAsArray = false;

    /** @var array cURL proxy configuration. */
    protected $proxy = [];

    /** @var \Psr\Log\LoggerInterface|null Optional PSR-3 logger. */
    protected $logger;

    /**
     * @param string $apiKey
     */
    public function __construct(string $apiKey)
    {
        if ($apiKey === '') {
            throw new Exception\NewsdataValidationError('apikey must be a non-empty string', 'apikey');
        }
        $this->apiKey = $apiKey;
        $this->response = new Response();
    }

    /**
     * Metadata (status code, headers) of the most recent request.
     */
    public function getLastResponse(): Response
    {
        return $this->response;
    }

    /**
     * Validate parameters and execute a request against the named endpoint.
     *
     * On the endpoints in {@see Constants::PAGEABLE_ENDPOINTS}, `$data` may
     * also carry the paging control keys: `'scroll' => true`
     * (follow the page cursor and return one merged response, at most
     * `max_result` results) or `'paginate' => true` (return a generator
     * yielding one response per page, at most `max_pages` pages). They are
     * not sent to the API. Parameters are validated once, before the first
     * request.
     *
     * @param string               $endpoint One of {@see Constants::ENDPOINTS}.
     * @param array                $data     Raw user parameters.
     * @param array<string,string> $fixed    Parameters the client itself adds
     *                                       after validation.
     *
     * @return array|object|\Generator Decoded response body; the merged
     *                                 response (scroll); or a generator (paginate).
     */
    protected function request(string $endpoint, array $data, array $fixed = [])
    {
        if (!isset(Constants::ENDPOINTS[$endpoint])) {
            throw new Exception\NewsdataValidationError("Unknown endpoint: {$endpoint}");
        }
        $mode = in_array($endpoint, Constants::PAGEABLE_ENDPOINTS, true)
            ? $this->takePagingControls($data)
            : ['scroll' => false, 'paginate' => false, 'max_result' => null, 'max_pages' => null];

        $params = array_merge(ParamValidator::validate($endpoint, $data), $fixed);
        $baseUrl = Constants::BASE_URL . Constants::ENDPOINTS[$endpoint];

        if ($mode['scroll']) {
            return $this->scrollAll($baseUrl, $params, $endpoint, $mode['max_result']);
        }
        if ($mode['paginate']) {
            return $this->paginatePages($baseUrl, $params, $endpoint, $mode['max_pages']);
        }
        return $this->execute($baseUrl, $params, $endpoint);
    }

    /**
     * Remove the scroll / paginate control keys from $data and return them.
     *
     * @return array{scroll:bool,paginate:bool,max_result:int|null,max_pages:int|null}
     *
     * @throws Exception\NewsdataValidationError
     */
    private function takePagingControls(array &$data): array
    {
        $mode = ['scroll' => false, 'paginate' => false, 'max_result' => null, 'max_pages' => null];
        foreach ($data as $key => $value) {
            $name = strtolower((string) $key);
            if (!array_key_exists($name, $mode)) {
                continue;
            }
            unset($data[$key]);
            if ($name === 'scroll' || $name === 'paginate') {
                if (!is_bool($value)) {
                    throw new Exception\NewsdataValidationError("{$name} must be a boolean", $name);
                }
                $mode[$name] = $value;
            } elseif ($value !== null) {
                if (!is_int($value) || $value < 1) {
                    throw new Exception\NewsdataValidationError("{$name} must be a positive integer", $name);
                }
                $mode[$name] = $value;
            }
        }
        if ($mode['scroll'] && $mode['paginate']) {
            throw new Exception\NewsdataValidationError('scroll and paginate are mutually exclusive', 'scroll');
        }
        return $mode;
    }

    /**
     * Follow the page cursor and return one merged response (scroll mode).
     *
     * Version 1 endpoints read and return `totalResults` / `nextPage`,
     * version 2 `total_results` / `next_page`. List results are merged, which
     * covers every version 2 count and a version 1 count called with
     * `interval`. Only a version 1 count called without `interval` answers
     * with one aggregate object in `results`; that is returned under
     * `aggregate`.
     *
     * @param array<string,string> $params Validated parameters.
     *
     * @return array|object
     */
    private function scrollAll(string $baseUrl, array $params, string $endpoint, ?int $maxResult)
    {
        [$totalKey, $nextKey] = $this->pagingKeys($endpoint);
        $isCount = in_array($endpoint, Constants::REQUIRES_DATE_RANGE, true);
        $accumulated = [];
        $total = null;
        $next = null;
        $aggregate = null;
        $request = $params;

        while (true) {
            $response = $this->execute($baseUrl, $request, $endpoint);
            $total = $this->field($response, $totalKey) ?? $total;
            $results = $this->field($response, 'results');
            if (is_array($results) && self::isList($results)) {
                $accumulated = array_merge($accumulated, $results);
            } elseif ($isCount && (is_array($results) || is_object($results))) {
                $aggregate = $results;
            }
            $next = $this->field($response, $nextKey);

            if ($maxResult !== null && count($accumulated) >= $maxResult) {
                $accumulated = array_slice($accumulated, 0, $maxResult);
                $next = null;
                break;
            }
            if ($next === null || $next === '') {
                break;
            }
            $request['page'] = (string) $next;
            $this->sleepSeconds($this->paginationDelay);
        }

        $merged = [$totalKey => $total, 'results' => $accumulated, $nextKey => $next];
        if ($aggregate !== null) {
            $merged['aggregate'] = $aggregate;
        }
        return $this->decodeJsonAsArray ? $merged : (object) $merged;
    }

    /**
     * Yield one response per page, up to $maxPages (paginate mode).
     *
     * @param array<string,string> $params Validated parameters.
     *
     * @return \Generator<int, array|object>
     */
    private function paginatePages(string $baseUrl, array $params, string $endpoint, ?int $maxPages): \Generator
    {
        $nextKey = $this->pagingKeys($endpoint)[1];
        $isCount = in_array($endpoint, Constants::REQUIRES_DATE_RANGE, true);
        $request = $params;
        $pages = 0;

        while (true) {
            $response = $this->execute($baseUrl, $request, $endpoint);
            yield $response;
            $pages++;

            // A version 1 count called without interval answers with one
            // aggregate object, not a list; there is no further page.
            $results = $this->field($response, 'results');
            if ($isCount && $results !== null && !(is_array($results) && self::isList($results))) {
                return;
            }
            if ($maxPages !== null && $pages >= $maxPages) {
                return;
            }
            $next = $this->field($response, $nextKey);
            if ($next === null || $next === '') {
                return;
            }
            $request['page'] = (string) $next;
            $this->sleepSeconds($this->paginationDelay);
        }
    }

    /**
     * The total and cursor keys of an endpoint's responses.
     *
     * @return array{0:string,1:string}
     */
    private function pagingKeys(string $endpoint): array
    {
        return substr($endpoint, -3) === '_v2'
            ? ['total_results', 'next_page']
            : ['totalResults', 'nextPage'];
    }

    /**
     * A top-level field of a decoded response, in either decode mode.
     *
     * @param mixed $body
     *
     * @return mixed
     */
    private function field($body, string $name)
    {
        if (is_array($body)) {
            return $body[$name] ?? null;
        }
        if (is_object($body)) {
            return $body->{$name} ?? null;
        }
        return null;
    }

    /** Whether $value is a list (sequential keys 0..n-1), not a JSON object. */
    private static function isList(array $value): bool
    {
        return $value === [] || array_keys($value) === range(0, count($value) - 1);
    }

    /**
     * Execute a single GET with retries and backoff.
     *
     * @param string                $baseUrl
     * @param array<string,string>  $params  Validated, url-encodable params.
     *
     * @return array|object
     */
    private function execute(string $baseUrl, array $params, string $endpoint = '')
    {
        $this->response = new Response();
        $this->response->setApiPath($baseUrl);

        $query = Util::buildHttpQuery($params);
        $fullUrl = $baseUrl . '?apikey=' . rawurlencode($this->apiKey)
            . ($query !== '' ? '&' . $query : '');
        $logUrl = Util::redactApiKey($fullUrl);

        $attempts = max(1, $this->maxRetries);
        $method = Constants::ENDPOINT_METHODS[$endpoint] ?? 'GET';

        for ($attempt = 1; $attempt <= $attempts; $attempt++) {
            $this->log('info', "{$method} {$logUrl} (attempt {$attempt}/{$attempts})");

            try {
                [$status, $headers, $rawBody] = $this->httpGet($fullUrl, $method);
            } catch (NewsdataNetworkError $e) {
                if ($attempt >= $attempts) {
                    throw $e;
                }
                $this->log('warning', "network error: {$e->getMessage()}");
                $this->sleepSeconds($this->backoff($attempt));
                continue;
            }

            $this->response->setHttpCode($status);
            $this->response->setHeaders($headers);

            $body = $this->jsonDecode($rawBody);
            if (json_last_error() !== JSON_ERROR_NONE) {
                if ($status >= 500 && $attempt < $attempts) {
                    $this->log('warning', "non-JSON response (status {$status})");
                    $this->sleepSeconds($this->backoff($attempt));
                    continue;
                }
                throw new NewsdataAPIError(
                    "Non-JSON response from API (status {$status})",
                    $status
                );
            }
            $this->response->setBody($body);

            if ($status === 200 && $this->isSuccessBody($body, $endpoint)) {
                return $body;
            }

            if ($status === 429) {
                $retryAfter = $this->parseRetryAfter(
                    isset($headers['retry_after']) ? $headers['retry_after'] : null
                );
                if (isset($headers['x_apikey_limit_remaining'])) {
                    $this->log(
                        'warning',
                        'X-APIKEY-Limit-Remaining: ' . $headers['x_apikey_limit_remaining']
                    );
                }
                // A 429 covers a burst limit, a rate limit, and exhausted API
                // credits. Only the first two are worth retrying.
                $quotaError = $this->quotaExhaustedError($body);
                // A wait longer than retryBackoffMax is left to the caller.
                $waitTooLong = $retryAfter !== null && $retryAfter > $this->retryBackoffMax;
                if ($quotaError !== null || $attempt >= $attempts || $waitTooLong) {
                    $errorClass = $quotaError !== null ? $quotaError : NewsdataRateLimitError::class;

                    throw new $errorClass(
                        $this->errorMessage($body, $status),
                        429,
                        $this->toArray($body),
                        $retryAfter
                    );
                }
                // Retry-After is in whole seconds: one second more keeps the
                // retry from arriving just before the limit resets.
                $sleep = $retryAfter !== null ? (float) $retryAfter + 1.0 : $this->backoff($attempt);
                $this->log('warning', "429 rate limit (attempt {$attempt}/{$attempts}); sleeping {$sleep}s");
                $this->sleepSeconds($sleep);
                continue;
            }

            if ($status >= 500) {
                if ($attempt >= $attempts) {
                    throw new NewsdataServerError(
                        $this->errorMessage($body, $status),
                        $status,
                        $this->toArray($body)
                    );
                }
                $this->log('warning', "{$status} server error");
                $this->sleepSeconds($this->backoff($attempt));
                continue;
            }

            if ($status === 401 || $status === 403) {
                throw new NewsdataAuthError(
                    $this->errorMessage($body, $status),
                    $status,
                    $this->toArray($body)
                );
            }

            // Any other 4xx — never retried.
            throw new NewsdataAPIError(
                $this->errorMessage($body, $status),
                $status,
                $this->toArray($body)
            );
        }

        // Defensive: the loop always returns or throws above.
        throw new NewsdataException(
            "Request to {$baseUrl} did not complete (maxRetries={$this->maxRetries})"
        );
    }

    /**
     * Perform one cURL GET.
     *
     * @param string $url
     *
     * @return array{0:int,1:array,2:string} [status, headers, body]
     *
     * @throws NewsdataNetworkError
     */
    protected function httpGet(string $url, string $method = 'GET'): array
    {
        $ch = curl_init();
        curl_setopt_array($ch, $this->curlOptions($url, $method));

        $raw = curl_exec($ch);

        if ($raw === false || curl_errno($ch) > 0) {
            $errNo = curl_errno($ch);
            $errMsg = curl_error($ch);
            curl_close($ch);
            throw new NewsdataNetworkError(
                "cURL error ({$errNo}): {$errMsg}",
                $errNo
            );
        }

        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $headerSize = (int) curl_getinfo($ch, CURLINFO_HEADER_SIZE);
        curl_close($ch);

        $rawHeaders = substr((string) $raw, 0, $headerSize);
        $body = substr((string) $raw, $headerSize);

        return [$status, $this->parseHeaders($rawHeaders), $body];
    }

    /**
     * @param string $url
     *
     * @return array
     */
    private function curlOptions(string $url, string $method = 'GET'): array
    {
        $options = [
            CURLOPT_URL            => $url,
            CURLOPT_CUSTOMREQUEST  => $method,
            CURLOPT_HTTPHEADER     => ['Accept: application/json'],
            CURLOPT_CONNECTTIMEOUT => $this->connectionTimeout,
            CURLOPT_TIMEOUT        => $this->timeout,
            CURLOPT_HEADER         => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_SSL_VERIFYHOST => 2,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_ENCODING       => '',
        ];

        if (!empty($this->proxy)) {
            $options[CURLOPT_PROXY]        = $this->proxy['CURLOPT_PROXY'] ?? '';
            $options[CURLOPT_PROXYUSERPWD] = $this->proxy['CURLOPT_PROXYUSERPWD'] ?? '';
            $options[CURLOPT_PROXYPORT]    = $this->proxy['CURLOPT_PROXYPORT'] ?? 0;
            $options[CURLOPT_PROXYAUTH]    = CURLAUTH_BASIC;
            $options[CURLOPT_PROXYTYPE]    = CURLPROXY_HTTP;
        }

        return $options;
    }

    /**
     * Parse a raw header block into a lowercase, underscore-keyed map.
     *
     * @param string $header
     *
     * @return array
     */
    private function parseHeaders(string $header): array
    {
        $headers = [];
        foreach (explode("\r\n", $header) as $line) {
            if (strpos($line, ':') !== false) {
                [$key, $value] = explode(':', $line, 2);
                $key = str_replace('-', '_', strtolower(trim($key)));
                $headers[$key] = trim($value);
            }
        }
        return $headers;
    }

    /**
     * @param string $json
     *
     * @return array|object|null
     */
    private function jsonDecode(string $json)
    {
        if (
            version_compare(PHP_VERSION, '5.4.0', '>=')
            && !(defined('JSON_C_VERSION') && PHP_INT_SIZE > 4)
        ) {
            return json_decode($json, $this->decodeJsonAsArray, 512, JSON_BIGINT_AS_STRING);
        }
        return json_decode($json, $this->decodeJsonAsArray);
    }

    /**
     * A successful payload is HTTP 200 with status="success" and non-null
     * results, in either array or object decode mode.
     *
     * @param mixed $body
     */
    private function isSuccessBody($body, string $endpoint = ''): bool
    {
        // The websocket management endpoints may answer without `results`.
        $resultsOptional = in_array($endpoint, Constants::RESULTS_OPTIONAL, true);

        if (is_array($body)) {
            return ($body['status'] ?? null) === 'success'
                && ($resultsOptional
                    || (array_key_exists('results', $body) && $body['results'] !== null));
        }
        if ($body instanceof \stdClass) {
            return isset($body->status) && $body->status === 'success'
                && ($resultsOptional
                    || (property_exists($body, 'results') && $body->results !== null));
        }
        return false;
    }

    /**
     * @param mixed $body
     *
     * @return array|null
     */
    private function toArray($body): ?array
    {
        if (is_array($body)) {
            return $body;
        }
        if ($body instanceof \stdClass) {
            $decoded = json_decode((string) json_encode($body), true);
            return is_array($decoded) ? $decoded : null;
        }
        return null;
    }

    /**
     * Extract a human-readable error message from an API error body.
     *
     * @param mixed $body
     * @param int   $status
     */
    /**
     * The exception class for a 429 whose body says the API credits are
     * exhausted, or null when the 429 is a transient rate limit worth
     * retrying.
     *
     * @param mixed $body
     *
     * @return class-string<NewsdataRateLimitError>|null
     */
    private function quotaExhaustedError($body): ?string
    {
        $results = null;
        if (is_array($body)) {
            $results = $body['results'] ?? null;
        } elseif ($body instanceof \stdClass) {
            $results = $body->results ?? null;
        }

        $code = null;
        if (is_array($results)) {
            $code = $results['code'] ?? null;
        } elseif ($results instanceof \stdClass) {
            $code = $results->code ?? null;
        }

        if (!is_string($code) || !in_array($code, Constants::QUOTA_EXHAUSTED_CODES, true)) {
            return null;
        }

        // Every code in QUOTA_EXHAUSTED_CODES has an entry in the map; the
        // QuotaExhaustedTest pins that invariant.
        return Constants::QUOTA_EXHAUSTED_ERRORS[$code];
    }

    private function errorMessage($body, int $status): string
    {
        $arr = $this->toArray($body);
        if (is_array($arr)) {
            if (isset($arr['results']['message'])) {
                return (string) $arr['results']['message'];
            }
            if (isset($arr['message'])) {
                return (string) $arr['message'];
            }
        }
        return "API request failed with HTTP {$status}";
    }

    /**
     * Parse a Retry-After header (integer seconds or HTTP-date) into seconds.
     *
     * @param string|null $value
     *
     * @return int|null
     */
    private function parseRetryAfter(?string $value): ?int
    {
        if ($value === null) {
            return null;
        }
        $value = trim($value);
        if ($value === '') {
            return null;
        }
        if (ctype_digit($value)) {
            return max(0, (int) $value);
        }
        $timestamp = strtotime($value);
        if ($timestamp === false) {
            return null;
        }
        return max(0, $timestamp - time());
    }

    /**
     * Exponential backoff for the given attempt, capped at the configured max.
     */
    private function backoff(int $attempt): float
    {
        $delay = $this->retryBackoff * (2 ** ($attempt - 1));
        return min($delay, $this->retryBackoffMax);
    }

    protected function sleepSeconds(float $seconds): void
    {
        if ($seconds > 0) {
            usleep((int) round($seconds * 1000000));
        }
    }

    /**
     * @param string $level   PSR-3 log level.
     * @param string $message
     */
    private function log(string $level, string $message): void
    {
        if ($this->logger !== null) {
            $this->logger->log($level, '[newsdataapi] ' . $message);
        }
    }
}
