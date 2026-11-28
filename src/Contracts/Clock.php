<?php

namespace NewMeetings\Contracts;

/**
 * Port for the current time, so Core code never calls time() or date() itself.
 */
interface Clock
{
    /**
     * Current Unix timestamp (seconds, UTC).
     */
    public function now(): int;
}
