<?php

namespace NewMeetings\Wp;

use NewMeetings\Contracts\Clock;

/**
 * Production clock: the server's current time.
 */
class SystemClock implements Clock
{
    public function now(): int
    {
        return time();
    }
}
