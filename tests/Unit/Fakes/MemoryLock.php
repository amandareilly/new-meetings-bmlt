<?php

namespace NewMeetings\Tests\Fakes;

use NewMeetings\Contracts\Clock;
use NewMeetings\Contracts\Lock;

/**
 * In-memory Lock with expiry by the given clock. Records every acquire and release.
 */
class MemoryLock implements Lock
{
    /** @var array<string, int> key => expires */
    private array $held = [];

    /** @var array<int, string> */
    public array $log = [];

    private Clock $clock;

    public function __construct(Clock $clock)
    {
        $this->clock = $clock;
    }

    public function acquire(string $key, int $ttl): bool
    {
        if (isset($this->held[$key]) && $this->held[$key] > $this->clock->now()) {
            $this->log[] = 'busy ' . $key;

            return false;
        }
        $this->held[$key] = $this->clock->now() + $ttl;
        $this->log[] = 'acquire ' . $key . ' ' . $ttl;

        return true;
    }

    public function release(string $key): void
    {
        unset($this->held[$key]);
        $this->log[] = 'release ' . $key;
    }

    public function isHeld(string $key): bool
    {
        return isset($this->held[$key]) && $this->held[$key] > $this->clock->now();
    }
}
