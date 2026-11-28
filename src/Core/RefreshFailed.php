<?php

namespace NewMeetings\Core;

use RuntimeException;
use Throwable;

/**
 * A refresh did not finish, so it produced no list and no state delta (spec §Failure handling).
 *
 * reason() tells the caller what to do:
 *
 *  - REASON_ERROR:  a call failed or a response was unusable. The server may be down, so the caller sets the
 *                   per-server failure flag. getPrevious() holds the original exception.
 *  - REASON_BUDGET: the time budget ran out between calls. The server is fine and every lookup done so far
 *                   is cached, so the next view resumes; no failure flag.
 *  - REASON_CONFIG: no root server or no service bodies; nothing was called.
 */
class RefreshFailed extends RuntimeException
{
    public const REASON_ERROR = 'error';
    public const REASON_BUDGET = 'budget';
    public const REASON_CONFIG = 'config';

    private string $reason;

    public function __construct(string $reason, string $message, ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
        $this->reason = $reason;
    }

    public static function budget(int $seconds): self
    {
        return new self(
            self::REASON_BUDGET,
            'The refresh time budget (' . $seconds . ' s) ran out; the next view resumes from the cached lookups.'
        );
    }

    public static function config(string $message): self
    {
        return new self(self::REASON_CONFIG, $message);
    }

    /**
     * Wrap any failure (ApiException, InvalidResponse, a LogicException from a broken invariant, an Error),
     * keeping a message that is safe to log and show: an ApiException's URL has no query string.
     */
    public static function fromThrowable(Throwable $e): self
    {
        $message = $e->getMessage() !== '' ? $e->getMessage() : get_class($e);
        if ($e instanceof ApiException) {
            if ($e->getUrl() !== '' && strpos($message, $e->getUrl()) === false) {
                $message .= ' (' . $e->getUrl() . ')';
            }
        } else {
            $message = (new \ReflectionClass($e))->getShortName() . ': ' . $message;
        }

        return new self(self::REASON_ERROR, $message, $e);
    }

    public function reason(): string
    {
        return $this->reason;
    }

    public function isBudget(): bool
    {
        return $this->reason === self::REASON_BUDGET;
    }

    public function isConfig(): bool
    {
        return $this->reason === self::REASON_CONFIG;
    }
}
