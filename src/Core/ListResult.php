<?php

namespace NewMeetings\Core;

/**
 * What the read path (ListService::get) returns: the meetings, newest first, and where they came from.
 *
 *  FRESH                computed in this request
 *  CACHED               from the list transient
 *  STALE                a refresh failed now or within the last 10 minutes: the last good list
 *  EMPTY_AFTER_FAILURE  as STALE, but there is no last good list
 *  LOCKED               another request is refreshing: the last good list, possibly empty
 *  AGGREGATOR           the root server is an aggregator, which keeps no change log: always empty
 *  UNCONFIGURED         no root server or no service bodies: nothing was called
 */
class ListResult
{
    public const FRESH = 'fresh';
    public const CACHED = 'cached';
    public const STALE = 'stale';
    public const EMPTY_AFTER_FAILURE = 'empty_after_failure';
    public const LOCKED = 'locked';
    public const AGGREGATOR = 'aggregator';
    public const UNCONFIGURED = 'unconfigured';

    /**
     * @param NewMeeting[] $meetings
     * @param int[]        $unknownServices
     */
    public function __construct(
        private array $meetings,
        private string $status,
        private ?int $computedAt = null,
        private string $error = '',
        private array $unknownServices = []
    ) {
    }

    /**
     * Configured service body IDs the root server doesn't have (they add no meetings), sorted.
     *
     * @return int[]
     */
    public function unknownServices(): array
    {
        return $this->unknownServices;
    }

    /**
     * The unknown_services value of a stored or cached list entry, as sorted positive ints.
     *
     * @param mixed $value
     *
     * @return int[]
     */
    public static function unknownFrom($value): array
    {
        $ids = [];
        foreach (is_array($value) ? $value : [] as $id) {
            if (is_int($id) && $id > 0) {
                $ids[$id] = $id;
            }
        }
        sort($ids);

        return array_values($ids);
    }

    /**
     * @return NewMeeting[]
     */
    public function meetings(): array
    {
        return $this->meetings;
    }

    /**
     * @return int[]
     */
    public function ids(): array
    {
        return array_map(static fn (NewMeeting $m): int => $m->id(), $this->meetings);
    }

    public function status(): string
    {
        return $this->status;
    }

    /**
     * When the list was computed, or null when there is none.
     */
    public function computedAt(): ?int
    {
        return $this->computedAt;
    }

    /**
     * The refresh error of this request, or '' (a flag set by an earlier request is not repeated here).
     */
    public function error(): string
    {
        return $this->error;
    }

    public function isEmpty(): bool
    {
        return $this->meetings === [];
    }
}
