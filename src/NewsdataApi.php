<?php

declare(strict_types=1);

namespace NewsdataIO;

/**
 * Official PHP client for the Newsdata.io REST API.
 *
 * The news, count, sources and register methods take an associative array of
 * parameters (a single value or an array of values per key);
 * get_websocket_fetch() takes none and get_websocket_delete() takes a
 * registration id. Each returns the decoded response body.
 * Parameters are validated client-side before the request is sent; failures
 * raise the typed exceptions in the {@see \NewsdataIO\Exception} namespace.
 *
 * Example:
 *
 *     use NewsdataIO\NewsdataApi;
 *
 *     $client = new NewsdataApi('YOUR_API_KEY');
 *     $response = $client->get_news(['q' => 'bitcoin', 'country' => 'us']);
 *
 * The news and count methods (not the sources ones) also page for you:
 * `'scroll' => true` (with an optional `'max_result' => N`)
 * follows the page cursor and returns one merged response, and
 * `'paginate' => true` (with an optional `'max_pages' => N`) returns a
 * generator yielding one response per page.
 *
 *     $merged = $client->get_news(['q' => 'bitcoin', 'scroll' => true, 'max_result' => 200]);
 *     foreach ($client->get_news(['q' => 'bitcoin', 'paginate' => true, 'max_pages' => 5]) as $page) { ... }
 */
class NewsdataApi extends NewsdataApiBase
{
    /**
     * @param string $api_key Your private Newsdata.io API key.
     */
    public function __construct(string $api_key)
    {
        parent::__construct($api_key);
    }

    // ---- configuration ----------------------------------------------------

    /**
     * Set the connect and overall response timeouts (seconds).
     */
    public function setTimeouts(int $connectionTimeout, int $timeout): void
    {
        $this->connectionTimeout = $connectionTimeout;
        $this->timeout = $timeout;
    }

    /**
     * Configure retry behaviour.
     *
     * @param int   $maxRetries   Total attempts (1 = no retry).
     * @param float $retryBackoff Base seconds for exponential backoff.
     */
    public function setRetries(int $maxRetries, float $retryBackoff = Constants::DEFAULT_RETRY_BACKOFF): void
    {
        $this->maxRetries = max(1, $maxRetries);
        $this->retryBackoff = $retryBackoff;
    }

    /**
     * Cap the longest single backoff sleep (seconds).
     */
    public function setRetryBackoffMax(float $seconds): void
    {
        $this->retryBackoffMax = $seconds;
    }

    /**
     * Seconds to sleep between pages in scroll / paginate mode (default 1).
     */
    public function setPaginationDelay(float $seconds): void
    {
        $this->paginationDelay = max(0.0, $seconds);
    }

    /**
     * Decode JSON responses as associative arrays instead of objects.
     */
    public function setDecodeJsonAsArray(bool $value): void
    {
        $this->decodeJsonAsArray = $value;
    }

    /**
     * @param array $proxy cURL proxy settings (CURLOPT_PROXY, CURLOPT_PROXYUSERPWD, CURLOPT_PROXYPORT).
     */
    public function setProxy(array $proxy): void
    {
        $this->proxy = $proxy;
    }

    /**
     * Attach a PSR-3 logger. The API key is redacted from logged URLs.
     *
     * @param \Psr\Log\LoggerInterface $logger
     */
    public function setLogger($logger): void
    {
        $this->logger = $logger;
    }

    // ---- endpoints --------------------------------------------------------

    /**
     * Latest news. GET /1/latest
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_latest_news(array $data = [])
    {
        return $this->request('latest', $data);
    }

    /**
     * Cryptocurrency news. GET /1/crypto
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_crypto_news(array $data = [])
    {
        return $this->request('crypto', $data);
    }

    /**
     * Historical news. GET /1/archive
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function news_archive(array $data = [])
    {
        return $this->request('archive', $data);
    }

    /**
     * Available news sources. GET /1/sources
     *
     * @param array $data
     *
     * @return array|object
     */
    public function news_sources(array $data = [])
    {
        return $this->request('sources', $data);
    }

    /**
     * Market / financial news. GET /1/market
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_market_news(array $data = [])
    {
        return $this->request('market', $data);
    }

    /**
     * News counts for a date range: one total, or one count per time interval
     * when `interval` is set. GET /1/count
     * Requires `from_date` and `to_date`.
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_news_count(array $data = [])
    {
        return $this->request('count', $data);
    }

    /**
     * Crypto news counts for a date range: one total, or one count per time
     * interval when `interval` is set. GET /1/crypto/count
     * Requires `from_date` and `to_date`.
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_crypto_count(array $data = [])
    {
        return $this->request('crypto_count', $data);
    }

    /**
     * Market news counts for a date range: one total, or one count per time
     * interval when `interval` is set. GET /1/market/count
     * Requires `from_date` and `to_date`.
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_market_count(array $data = [])
    {
        return $this->request('market_count', $data);
    }

    // ---- v2 endpoints -----------------------------------------------------
    //
    // v2 renames the filter vocabulary to snake_case (`q_in_title`,
    // `exclude_country`, `source_priority`, `content`, `remove_duplicate`, …)
    // and folds domain/domainurl/excludedomain/excludedomainurl into
    // `source_url` / `exclude_source_url`. Responses carry `total_results`
    // and `next_page` where v1 carries `totalResults` and `nextPage`.

    /**
     * Latest news, or historical news with `from_date` / `to_date`.
     * GET /2/news
     *
     * There is no /2/archive; this endpoint covers both.
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_news(array $data = [])
    {
        return $this->request('news_v2', $data);
    }

    /**
     * Market / financial news. GET /2/market
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_market(array $data = [])
    {
        return $this->request('market_v2', $data);
    }

    /**
     * Cryptocurrency news. GET /2/crypto
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_crypto(array $data = [])
    {
        return $this->request('crypto_v2', $data);
    }

    /**
     * Available news sources. GET /2/sources
     *
     * @param array $data
     *
     * @return array|object
     */
    public function get_sources(array $data = [])
    {
        return $this->request('sources_v2', $data);
    }

    /**
     * News counts per time interval; the overall count is in `total_results`.
     * GET /2/count/news
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_count_news(array $data = [])
    {
        return $this->request('count_news_v2', $data);
    }

    /**
     * Market news counts per time interval; the overall count is in
     * `total_results`. GET /2/count/market
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_count_market(array $data = [])
    {
        return $this->request('count_market_v2', $data);
    }

    /**
     * Crypto news counts per time interval; the overall count is in
     * `total_results`. GET /2/count/crypto
     *
     * @param array $data
     *
     * @return array|object|\Generator
     */
    public function get_count_crypto(array $data = [])
    {
        return $this->request('count_crypto_v2', $data);
    }

    // ---- real-time query management ---------------------------------------

    /**
     * Register a real-time WebSocket query for news.
     * POST /2/websocket/register/news.
     *
     * The real-time service is v2 only, so this takes the same filter names as
     * {@see NewsdataApi::get_news()} (`q`, `q_in_title`, `country`,
     * `exclude_country`, `source_url`, `content`, `exclude_field`, `timezone`,
     * …); the date, paging and sorting filters, `id` and `url` do not apply to
     * a standing query. The streamed articles have the get_news() layout. The
     * new query's id is at `results.registration_id` — pass it to
     * {@see NewsdataWebSocket::stream()}.
     *
     * Registering an identical query twice throws
     * {@see Exception\NewsdataAPIError} with status 409; the existing id is in
     * the response body.
     *
     * Replaces the deprecated {@see NewsdataApi::get_websocket_register()};
     * for financial-market news use
     * {@see NewsdataApi::get_websocket_register_market()}.
     *
     * @param array $data
     *
     * @return array|object
     */
    public function get_websocket_register_news(array $data = [])
    {
        return $this->request('websocket_register_news', $data);
    }

    /**
     * Register a real-time WebSocket query for financial-market news.
     * POST /2/websocket/register/market.
     *
     * Needs market access on the plan; without it the server answers 403,
     * which throws {@see Exception\NewsdataAuthError}. Takes the filters of
     * {@see NewsdataApi::get_market()} that apply to a standing query,
     * `market_id` included (listing ids such as `aapl-us-vy`); `category`,
     * `exclude_category` and `region` are not accepted and throw
     * {@see Exception\NewsdataValidationError} before any request. The
     * streamed articles have the get_market() layout: they carry `market_id`
     * and `ticker`, and no `category` or `ai.region`. The new query's id is at
     * `results.registration_id`; a duplicate throws a 409 as for
     * {@see NewsdataApi::get_websocket_register_news()}.
     *
     * @param array $data
     *
     * @return array|object
     */
    public function get_websocket_register_market(array $data = [])
    {
        return $this->request('websocket_register_market', $data);
    }

    /**
     * Register a real-time WebSocket query for news.
     * POST /2/websocket/register/news.
     *
     * Takes exactly the parameters of
     * {@see NewsdataApi::get_websocket_register_news()} and registers the same
     * news query, after raising an `E_USER_DEPRECATED` notice on every call.
     *
     * @deprecated Use get_websocket_register_news() instead, or
     *             get_websocket_register_market() for market news.
     *             get_websocket_register() will be removed in a future release.
     *
     * @param array $data
     *
     * @return array|object
     */
    public function get_websocket_register(array $data = [])
    {
        trigger_error(
            'NewsdataApi::get_websocket_register() is deprecated and will be removed in a future release; '
            . 'use get_websocket_register_news() instead, or get_websocket_register_market() for market news',
            E_USER_DEPRECATED
        );
        return $this->get_websocket_register_news($data);
    }

    /**
     * List the account's registered real-time queries.
     * GET /2/websocket/fetch. `results` is a list with one entry per query,
     * each carrying its `registration_id`, its `stream_type` (`news` or
     * `market`), the filters it was registered with (`query`), how many
     * devices are streaming it now (`active_clients`) and when one last
     * connected (`last_used`, UTC).
     *
     * @return array|object
     */
    public function get_websocket_fetch()
    {
        return $this->request('websocket_fetch', []);
    }

    /**
     * Delete a registered real-time query. DELETE /2/websocket/delete.
     *
     * @param string $registrationId
     *
     * @return array|object
     */
    public function get_websocket_delete(string $registrationId)
    {
        if ($registrationId === '') {
            throw new Exception\NewsdataValidationError(
                'registrationId must be a non-empty string',
                'registration_id'
            );
        }
        return $this->request('websocket_delete', ['registration_id' => $registrationId]);
    }

    /** The API key, for the WebSocket handshake URL. @internal */
    public function apiKeyForWebSocket(): string
    {
        return $this->apiKey;
    }

    /**
     * Whether responses decode to arrays rather than objects; the WebSocket
     * layer decodes frames the same way.
     *
     * @internal
     */
    public function isDecodingJsonAsArray(): bool
    {
        return $this->decodeJsonAsArray;
    }
}
