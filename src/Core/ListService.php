<?php

namespace NewMeetings\Core;

use NewMeetings\Contracts\Cache;
use NewMeetings\Contracts\Clock;
use NewMeetings\Contracts\Lock;
use NewMeetings\Contracts\Logger;
use NewMeetings\Contracts\StateStore;
use Throwable;

/**
 * The read path for one list (build plan §2.4, L1 to L8; spec §Caching, §Failure handling):
 *
 *  L1  per-request memo, so every use of one query in a request sees the same list (one refresh at most);
 *  L2  unless forced: the list transient (list_{generation}_{key}, cache duration);
 *  L3  unless forced: the per-server failure flag (fail_{rootKey}, 10 minutes) serves the last good list from
 *      new_meetings_state, or nothing, without calling the server;
 *  L4  the single-refresh lock (lock_{key}, 60 s: more than the 20 s budget plus one 5 s timeout); when it is
 *      held, serve the last good list;
 *  L5  refresh;
 *  L6  success: merge the delta into a fresh read of the state, cache the list, clear the failure flag;
 *  L7  failure: set the failure flag (not for the time budget: the server is fine and the next view resumes
 *      from the cached lookups), record the error in status only, log, serve the last good list;
 *  L8  release the lock.
 *
 * The memo is an instance property: a new instance (Wp\Services::reset() in tests) starts empty.
 */
class ListService
{
    public const LOCK_TTL = 60;
    public const FAIL_TTL = 600;

    /** @var array<string, ListResult> */
    private array $memo = [];

    public function __construct(
        private Refresher $refresher,
        private Cache $cache,
        private Lock $lock,
        private StateStore $store,
        private Clock $clock,
        private Logger $log,
        private int $ttl,
        private int $generation
    ) {
    }

    public function get(Query $q, bool $force = false): ListResult
    {
        $key = $q->key();
        if (!$force && isset($this->memo[$key])) {
            return $this->memo[$key];
        }

        return $this->memo[$key] = $this->compute($q, $force);
    }

    public static function listKey(Query $q, int $generation): string
    {
        return 'list_' . $generation . '_' . $q->key();
    }

    /**
     * The single-refresh lock for one query (the WordPress adapter stores it as new_meetings_lock_{key}).
     */
    public static function lockKey(Query $q): string
    {
        return 'lock_' . $q->key();
    }

    public static function failKey(Query $q): string
    {
        return 'fail_' . $q->rootKey();
    }

    private function compute(Query $q, bool $force): ListResult
    {
        if ($q->root() === '' || $q->services() === []) {
            return new ListResult([], ListResult::UNCONFIGURED);
        }

        if (!$force) {
            $cached = $this->cachedList($q);
            if ($cached !== null) {
                return $cached;
            }
            if ($this->cache->get(self::failKey($q)) !== null) {
                return $this->lastGood($q, ListResult::STALE, ListResult::EMPTY_AFTER_FAILURE);
            }
        }

        $lockKey = self::lockKey($q);
        if (!$this->lock->acquire($lockKey, self::LOCK_TTL)) {
            return $this->lastGood($q, ListResult::LOCKED, ListResult::LOCKED);
        }
        try {
            return $this->refresh($q);
        } finally {
            $this->lock->release($lockKey);
        }
    }

    private function cachedList(Query $q): ?ListResult
    {
        $hit = $this->cache->get(self::listKey($q, $this->generation));
        if (!is_array($hit) || !is_array($hit['meetings'] ?? null)) {
            return null;
        }
        if (!empty($hit['aggregator'])) {
            return new ListResult([], ListResult::AGGREGATOR, (int) ($hit['computed_at'] ?? 0));
        }

        return new ListResult(
            $this->meetings($hit['meetings']),
            ListResult::CACHED,
            (int) ($hit['computed_at'] ?? 0),
            '',
            ListResult::unknownFrom($hit['unknown_services'] ?? [])
        );
    }

    private function refresh(Query $q): ListResult
    {
        try {
            $result = $this->refresher->refresh($q, $this->store->read());
        } catch (Throwable $e) {
            return $this->failed($q, $e);
        }

        $delta = $result->delta();
        $unknown = ListResult::unknownFrom($result->diagnostics()['unknown_services'] ?? []);
        $today = Window::dayOf($this->clock->now());
        try {
            $stored = $this->store->mutate(static fn (array $fresh): array => StateMerger::apply($fresh, $delta, $today));
            $evicted = StateMerger::evictedForSize($stored);
            if ($delta->list() !== null && isset($evicted[$delta->key()])) {
                // The new list alone is over the byte budget, so it can't be kept as the last good list.
                $this->log->error('Last good list not saved: over the new_meetings_state byte budget', [
                    'key' => $q->key(),
                    'bytes' => $evicted[$delta->key()],
                    'budget' => StateMerger::STATE_BYTE_BUDGET,
                ]);
            }
        } catch (Throwable $e) {
            // The list is still good for this view; the next refresh re-makes the watermark observation.
            $this->log->error('Could not save new_meetings_state: ' . $e->getMessage(), ['key' => $q->key()]);
        }

        $this->cache->set(self::listKey($q, $this->generation), [
            'computed_at' => $delta->at(),
            'aggregator' => $result->aggregator(),
            'meetings' => array_map(static fn (NewMeeting $m): array => $m->toArray(), $result->meetings()),
            'unknown_services' => $unknown,
        ], max(1, $this->ttl));
        $this->cache->delete(self::failKey($q));

        return new ListResult(
            $result->meetings(),
            $result->aggregator() ? ListResult::AGGREGATOR : ListResult::FRESH,
            $delta->at(),
            '',
            $unknown
        );
    }

    private function failed(Query $q, Throwable $e): ListResult
    {
        $failure = $e instanceof RefreshFailed ? $e : RefreshFailed::fromThrowable($e);
        $now = $this->clock->now();
        $message = $failure->getMessage();

        if ($failure->reason() === RefreshFailed::REASON_ERROR) {
            $this->cache->set(self::failKey($q), ['at' => $now, 'error' => $message], self::FAIL_TTL);
        }
        try {
            $key = $q->key();
            $root = $q->root();
            $this->store->mutate(static fn (array $fresh): array => StateMerger::recordFailure($fresh, $key, $root, $message, $now));
        } catch (Throwable $ignored) {
            // Logged below with the refresh error; the status panel just misses this one.
        }
        $this->log->error('Refresh failed: ' . $message, [
            'root' => $q->root(),
            'key' => $q->key(),
            'reason' => $failure->reason(),
        ]);

        return $this->lastGood($q, ListResult::STALE, ListResult::EMPTY_AFTER_FAILURE, $message);
    }

    private function lastGood(Query $q, string $withList, string $withoutList, string $error = ''): ListResult
    {
        try {
            $entry = StateMerger::lastGood($this->store->read(), $q->key());
        } catch (Throwable $e) {
            $entry = null;
        }
        if ($entry === null) {
            return new ListResult([], $withoutList, null, $error);
        }

        return new ListResult(
            $this->meetings($entry['meetings']),
            $withList,
            (int) $entry['computed_at'],
            $error,
            ListResult::unknownFrom($entry['unknown_services'] ?? [])
        );
    }

    /**
     * @param array<int, mixed> $rows
     *
     * @return NewMeeting[]
     */
    private function meetings(array $rows): array
    {
        $out = [];
        foreach ($rows as $row) {
            if (is_array($row)) {
                $out[] = NewMeeting::fromArray($row);
            }
        }

        return $out;
    }
}
