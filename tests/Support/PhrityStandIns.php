<?php

/**
 * Stand-in for phrity/websocket's read-timeout exception, declared only when
 * the real package is not installed (it needs PHP 8.1+, and CI also tests
 * PHP 7.4). The SDK recognises a read timeout by this class name.
 */

declare(strict_types=1);

namespace WebSocket\Exception;

if (!class_exists(ConnectionTimeoutException::class)) {
    class ConnectionTimeoutException extends \Exception
    {
    }
}
