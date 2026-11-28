<?php

namespace NewMeetings\Tests\Fakes;

use NewMeetings\Contracts\Cache;
use NewMeetings\Contracts\Clock;

/**
 * In-memory Cache whose entries expire by the given clock (so a test can advance a FixedClock past a TTL).
 */
class ArrayCache implements Cache
{
    /** @var array<string, array{value: mixed, expires: int}> */
    private array $items = [];

    private Clock $clock;

    public function __construct(Clock $clock)
    {
        $this->clock = $clock;
    }

    public function get(string $key): mixed
    {
        if (!isset($this->items[$key])) {
            return null;
        }
        if ($this->items[$key]['expires'] <= $this->clock->now()) {
            unset($this->items[$key]);

            return null;
        }

        return $this->items[$key]['value'];
    }

    public function set(string $key, mixed $value, int $ttl): void
    {
        $this->items[$key] = ['value' => $value, 'expires' => $this->clock->now() + max(1, $ttl)];
    }

    public function delete(string $key): void
    {
        unset($this->items[$key]);
    }

    /**
     * Live keys, optionally only those starting with $prefix.
     *
     * @return string[]
     */
    public function keys(string $prefix = ''): array
    {
        $keys = [];
        foreach (array_keys($this->items) as $key) {
            if ($this->get($key) !== null && strpos($key, $prefix) === 0) {
                $keys[] = $key;
            }
        }
        sort($keys);

        return $keys;
    }

    public function ttl(string $key): ?int
    {
        return isset($this->items[$key]) ? $this->items[$key]['expires'] - $this->clock->now() : null;
    }
}
