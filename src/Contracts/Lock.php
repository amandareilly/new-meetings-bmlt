<?php

namespace NewMeetings\Contracts;

/**
 * Port for the single-refresh lock (spec §One refresh at a time).
 *
 * The WordPress adapter is a transient and is not atomic (Delta N2, owner decision Q10): two requests can
 * both acquire it. That only costs duplicate HTTP calls, because every state write re-reads and merges.
 */
interface Lock
{
    /**
     * Take the lock for $ttl seconds. False when someone else holds it.
     */
    public function acquire(string $key, int $ttl): bool;

    public function release(string $key): void;
}
