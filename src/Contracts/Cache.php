<?php

namespace NewMeetings\Contracts;

/**
 * Port for short-lived cached values (transients in WordPress).
 *
 * Keys are short and unprefixed ("list_1_3f9c0a1b2c3d4e5f"); the adapter adds the plugin prefix.
 */
interface Cache
{
    /**
     * The stored value, or null on a miss or after it expired. Never store null or false.
     */
    public function get(string $key): mixed;

    /**
     * Store $value for $ttl seconds (at least 1).
     */
    public function set(string $key, mixed $value, int $ttl): void;

    public function delete(string $key): void;
}
