<?php

namespace NewMeetings\Core;

/**
 * What one successful refresh adds to new_meetings_state. StateMerger::apply() merges it into a freshly
 * read state, so two overlapping refreshes both land (merge-on-write, Delta N2/N3).
 *
 *  - watermarks:   UTC day => highest meeting ID seen (the bootstrap's D - 1 entry and today's observation);
 *  - bootstrapped: UTC day => when it came from the bootstrap (diagnostics);
 *  - maxDays:      the window this refresh used (the server keeps the longest one seen);
 *  - list:         the last good list for the query key, or null (an aggregator writes none);
 *  - status:       root, last_refresh, found, diag for the query key;
 *  - touchesServer false: leave servers[root] alone (aggregator: no watermark, no LRU entry).
 */
class StateDelta
{
    /**
     * @param array<string, int>        $watermarks
     * @param array<string, int>        $bootstrapped
     * @param array<string, mixed>|null $list         {query, computed_at, meetings}
     * @param array<string, mixed>      $status       {root, last_refresh, found, diag}
     */
    public function __construct(
        private string $root,
        private string $key,
        private int $at,
        private array $watermarks,
        private array $bootstrapped,
        private int $maxDays,
        private ?array $list,
        private array $status,
        private bool $touchesServer = true
    ) {
    }

    public function root(): string
    {
        return $this->root;
    }

    public function key(): string
    {
        return $this->key;
    }

    /**
     * When the refresh ran (Unix time): list computed_at, status last_refresh, server last_seen.
     */
    public function at(): int
    {
        return $this->at;
    }

    /**
     * @return array<string, int>
     */
    public function watermarks(): array
    {
        return $this->watermarks;
    }

    /**
     * @return array<string, int>
     */
    public function bootstrapped(): array
    {
        return $this->bootstrapped;
    }

    public function maxDays(): int
    {
        return $this->maxDays;
    }

    /**
     * @return array<string, mixed>|null
     */
    public function list(): ?array
    {
        return $this->list;
    }

    /**
     * @return array<string, mixed>
     */
    public function status(): array
    {
        return $this->status;
    }

    public function touchesServer(): bool
    {
        return $this->touchesServer;
    }
}
