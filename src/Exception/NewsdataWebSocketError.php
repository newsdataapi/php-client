<?php

declare(strict_types=1);

namespace NewsdataIO\Exception;

/**
 * A real-time WebSocket stream failure.
 *
 * When the server explained the failure in an error response before closing
 * (`{"status":"error","results":{"message":...,"code":...}}`), the message is
 * the server's explanation, {@see getErrorCode()} its code (for example
 * `Unauthorized` or `ServerError`) and {@see getResponseBody()} the whole
 * response.
 *
 * @see \NewsdataIO\NewsdataWebSocket
 */
class NewsdataWebSocketError extends NewsdataException
{
    /** @var array|null */
    private $responseBody;

    /** @var string|null */
    private $errorCode;

    public function __construct(
        string $message = '',
        ?array $responseBody = null,
        ?string $errorCode = null,
        ?\Throwable $previous = null
    ) {
        parent::__construct($message, 0, $previous);
        $this->responseBody = $responseBody;
        $this->errorCode = $errorCode;
    }

    /**
     * The error response the server sent before closing, decoded to an
     * array regardless of the client's setDecodeJsonAsArray() setting, or
     * null when there was none.
     */
    public function getResponseBody(): ?array
    {
        return $this->responseBody;
    }

    /**
     * The server's error code (`Unauthorized`, `ApiLimitExceeded`,
     * `DeviceLimitExceeded`, `ServerError`, ...), or null when unknown.
     */
    public function getErrorCode(): ?string
    {
        return $this->errorCode;
    }
}
