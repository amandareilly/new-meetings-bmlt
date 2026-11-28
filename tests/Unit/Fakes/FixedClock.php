<?php

namespace NewMeetings\Tests\Fakes;

use NewMeetings\Contracts\Clock;

/**
 * A clock that only moves when the test says so.
 *
 * Tests that use live fixtures freeze it at the capture time: FixedClock::atCapture().
 */
class FixedClock implements Clock
{
    private int $now;

    public function __construct(int $now)
    {
        $this->now = $now;
    }

    /**
     * Frozen at tests/fixtures/live/_meta.json captured_at, so windows line up with the captured data.
     */
    public static function atCapture(): self
    {
        return new self(Fixtures::capturedAt());
    }

    public function now(): int
    {
        return $this->now;
    }

    public function set(int $now): void
    {
        $this->now = $now;
    }

    public function advance(int $seconds): void
    {
        $this->now += $seconds;
    }
}
