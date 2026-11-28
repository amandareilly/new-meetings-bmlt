<?php

namespace NewMeetings\Core;

use RuntimeException;
use Throwable;

/**
 * A call to the root server failed: transport error, non-2xx status, empty body or invalid JSON.
 *
 * The URL is kept without its query string noise (root + switcher only), so it is safe to log and to
 * show in the status panel. getCode() is the HTTP status, or 0 when there was none.
 */
class ApiException extends RuntimeException
{
    private string $url;

    public function __construct(string $message, int $httpStatus = 0, string $url = '', ?Throwable $previous = null)
    {
        parent::__construct($message, $httpStatus, $previous);
        $this->url = $url;
    }

    public function getHttpStatus(): int
    {
        return (int) $this->getCode();
    }

    public function getUrl(): string
    {
        return $this->url;
    }
}
