<?php

namespace NewMeetings\Core;

use NewMeetings\Contracts\Cache;
use NewMeetings\Contracts\Clock;
use Throwable;

/**
 * One refresh of one query (build plan §2.4, steps R0 to R7). Reads the state it is given, returns the list
 * and a StateDelta, and never writes the state itself.
 *
 * It stops at the first failed call and throws RefreshFailed: nothing is returned, so no list is cached or
 * saved and the watermark is untouched (spec §Failure handling). Before every call it checks a deadline
 * (now + budget, default 20 s, under PHP's usual 30 s limit); when it has passed it throws
 * RefreshFailed::budget(). What was fetched so far that can be reused is cached (server info, service
 * bodies, the bootstrap result, republish lookups), so the next refresh resumes.
 *
 *  R0  GetServerInfo (cached a day): changesPerMeeting and aggregator mode. An aggregator keeps no change
 *      log: return an empty list at once (spec §Aggregator).
 *  R1  GetServiceBodies (cached a day): query bodies (nearest RS ancestor-or-self) and allowed bodies. A
 *      configured ID the server lacks adds nothing and is reported as unknown_services (not a failure).
 *  R2  Earliest new ID from the stored watermark's D - 1 entry (normalised view). No entry: bootstrap with
 *      one whole-server GetChanges&start_date=D-30&end_date=D-1 (no service_body_id), at most once per UTC
 *      day per server (the result is cached until D - 1 changes). An empty bootstrap means no boundary: no
 *      entry is saved, and the earliest new ID is Watermark::MAX_ID + 1, so the truncated-new rule passes
 *      nothing and every created event gets the defensive restore lookup.
 *  R3  GetChanges&start_date=D-1&service_body_id=B per query body, merged by change_id; candidate events,
 *      truncated meetings.
 *  R4  GetSearchResults ID-only call on the query bodies (advanced_published=0): today's watermark entry is
 *      the higher of its max ID and the window records' max ID.
 *  R5  Republish lookups (GetChanges&meeting_id=M), cached per root, dormancy, cap and change_id until the
 *      meeting leaves the window.
 *  R6  First-publish dates; then GetSearchResults&meeting_ids[]=... in chunks of 100, skipped when there is
 *      no candidate (Delta N1); confirm and sort.
 *  R7  The delta: watermark entries, max_days, last good list, status.
 */
class Refresher
{
    public const DEFAULT_BUDGET = 20;
    public const INFO_TTL = 86400;
    public const BODIES_TTL = 86400;
    public const BOOTSTRAP_TTL = 86400;
    public const LOOKUP_MIN_TTL = 3600;

    private BmltApi $api;
    private Cache $cache;
    private Clock $clock;
    private int $budget;

    private int $deadline = 0;
    private int $calls = 0;

    public function __construct(BmltApi $api, Cache $cache, Clock $clock, int $budgetSeconds = self::DEFAULT_BUDGET)
    {
        $this->api = $api;
        $this->cache = $cache;
        $this->clock = $clock;
        $this->budget = max(1, $budgetSeconds);
    }

    /**
     * @param array<string, mixed> $state new_meetings_state as read (any shape; it is normalised).
     *
     * @throws RefreshFailed On any failure: a failed call (REASON_ERROR, with the cause as getPrevious()),
     *                       the time budget (REASON_BUDGET), or no root or services (REASON_CONFIG).
     */
    public function refresh(Query $q, array $state): RefreshResult
    {
        if ($q->root() === '') {
            throw RefreshFailed::config('No root server is set.');
        }
        if ($q->services() === []) {
            throw RefreshFailed::config('No service bodies are set.');
        }

        $now = $this->clock->now();
        $this->deadline = $now + $this->budget;
        $this->calls = 0;

        try {
            return $this->run($q, StateMerger::normalise($state), $now);
        } catch (RefreshFailed $e) {
            throw $e;
        } catch (Throwable $e) {
            throw RefreshFailed::fromThrowable($e);
        }
    }

    /**
     * Cache key of the server info for a root key.
     */
    public static function infoKey(string $rootKey): string
    {
        return 'info_' . $rootKey;
    }

    public static function bodiesKey(string $rootKey): string
    {
        return 'bodies_' . $rootKey;
    }

    /**
     * Cache key of the bootstrap result for one D - 1 day.
     */
    public static function bootstrapKey(string $rootKey, string $day): string
    {
        return 'boot_' . $rootKey . '_' . str_replace('-', '', $day);
    }

    /**
     * Cache key of a republish lookup: per root, dormancy and cap (they change the verdict) and change_id.
     */
    public static function lookupKey(string $root, int $dormancyMonths, int $cap, int $changeId): string
    {
        return 'rp_' . substr(md5((string) json_encode([$root, $dormancyMonths, $cap])), 0, 12) . '_' . $changeId;
    }

    /**
     * @param array<string, mixed> $state Normalised.
     */
    private function run(Query $q, array $state, int $now): RefreshResult
    {
        $root = $q->root();
        $rootKey = $q->rootKey();

        // R0
        $info = $this->serverInfo($root, $rootKey);
        $cap = $info['changesPerMeeting'];
        if ($info['aggregator']) {
            $diag = ['aggregator' => true, 'cap' => $cap, 'calls' => $this->calls];
            $delta = new StateDelta(
                $root,
                $q->key(),
                $now,
                [],
                [],
                $q->days(),
                null,
                ['root' => $root, 'last_refresh' => $now, 'found' => 0, 'diag' => $diag],
                false
            );

            return new RefreshResult([], $delta, true, $diag);
        }

        // R1. Configured IDs the server doesn't have contribute no meetings (as crouton and the sibling
        // plugins behave); they are reported in the status and list entries, not treated as a failure.
        $tree = $this->serviceBodyTree($root, $rootKey, $q->services());
        $unknown = self::missingBodies($tree, $q->services());
        $known = array_values(array_diff($q->services(), $unknown));
        if ($known === []) {
            return $this->onlyUnknown($q, $now, $cap, $unknown);
        }
        $queryBodies = $tree->queryBodiesFor($known);
        $allowed = $tree->expand($known, $q->recursive());

        // R2
        $window = new Window($now, $q->days());
        $boundaryDay = $window->boundaryDay();
        $stored = StateMerger::watermarks($state, $root);
        $maxDays = max(StateMerger::maxDays($state, $root), $q->days());
        $observed = [];
        $bootstrapped = [];
        $didBootstrap = false;
        $eni = Watermark::earliestNewId($stored, $boundaryDay);
        if ($eni === null) {
            $didBootstrap = true;
            [$bootMax, $bootAt] = $this->bootstrap($root, $rootKey, $window, $now);
            if ($bootMax !== null) {
                $observed[$boundaryDay] = $bootMax;
                $bootstrapped[$boundaryDay] = $bootAt;
                $eni = Watermark::earliestNewId(Watermark::merge($stored, $observed), $boundaryDay);
            }
        }
        $boundary = $eni ?? Watermark::MAX_ID + 1;

        // R3
        $rows = [];
        foreach ($queryBodies as $body) {
            $params = ['start_date' => $window->changesStartDate(), 'service_body_id' => $body];
            foreach ($this->call(fn (): array => $this->api->changes($root, $params)) as $row) {
                $rows[] = $row;
            }
        }
        $records = ChangeLog::parse($rows);
        $events = ChangeLog::candidateEvents($records, $window->start());
        $byMeeting = ChangeLog::byMeeting($records);
        $truncated = Truncation::truncatedMeetingIds($byMeeting, $cap);

        // R4
        $ids = $this->call(fn (): array => $this->api->idsInBodies($root, $queryBodies));
        $todayMax = max(Watermark::maxIdInSearch($ids), Watermark::maxIdInRecords($records) ?? 0);
        if ($todayMax > 0) {
            $observed[$window->today()] = max($observed[$window->today()] ?? 0, $todayMax);
        }
        $view = Watermark::merge($stored, $observed);

        // R5
        $verdicts = [];
        $lookups = 0;
        $cachedLookups = 0;
        $months = $q->dormancyMonths();
        foreach ($events as $e) {
            if (!RepublishCheck::needsLookup($e, $boundary) || isset($verdicts[$e->changeId()])) {
                continue;
            }
            $key = self::lookupKey($root, $months, $cap, $e->changeId());
            $hit = $this->cache->get($key);
            if (is_array($hit) && array_key_exists('published_before', $hit)) {
                $verdicts[$e->changeId()] = HistoryVerdict::fromArray($hit);
                $cachedLookups++;
                continue;
            }
            $params = RepublishCheck::lookupParams($e, $months);
            $history = ChangeLog::parse($this->call(fn (): array => $this->api->changes($root, $params)));
            $verdict = RepublishCheck::evaluate($history, $e, $months, $cap);
            $lookups++;
            $ttl = max(self::LOOKUP_MIN_TTL, $e->dateInt() + ($maxDays + 1) * Window::DAY - $now);
            $this->cache->set($key, $verdict->toArray(), $ttl);
            $verdicts[$e->changeId()] = $verdict;
        }

        // R6
        $found = NewMeetingFinder::find($events, $verdicts, $truncated, $byMeeting, $boundary, $view, $window->start(), $months);
        $firstPublish = array_map(static fn (array $f): int => $f['first_publish'], $found);
        $search = [];
        foreach (array_chunk(array_keys($firstPublish), BmltApi::SEARCH_CHUNK) as $chunk) {
            foreach ($this->call(fn (): array => $this->api->searchByIds($root, $chunk)) as $row) {
                $search[] = $row;
            }
        }
        $meetings = Confirmer::confirm($search, $allowed, $firstPublish, NewMeetingFinder::viaTruncation($found));

        // R7
        $diag = [
            'aggregator' => false,
            'cap' => $cap,
            'query_bodies' => $queryBodies,
            'earliest_new_id' => $eni,
            'bootstrapped' => $didBootstrap,
            'records' => count($records),
            'events' => count($events),
            'truncated' => array_values(array_map('intval', $truncated)),
            'lookups' => $lookups,
            'lookups_cached' => $cachedLookups,
            'candidates' => count($firstPublish),
            'unknown_services' => $unknown,
            'calls' => $this->calls,
        ];
        $list = [
            'query' => $q->toArray(),
            'computed_at' => $now,
            'meetings' => array_map(static fn (NewMeeting $m): array => $m->toArray(), $meetings),
            'unknown_services' => $unknown,
        ];
        $delta = new StateDelta(
            $root,
            $q->key(),
            $now,
            $observed,
            $bootstrapped,
            $q->days(),
            $list,
            ['root' => $root, 'last_refresh' => $now, 'found' => count($meetings), 'diag' => $diag]
        );

        return new RefreshResult($meetings, $delta, false, $diag);
    }

    /**
     * @return array{changesPerMeeting: int, aggregator: bool, version: string}
     */
    private function serverInfo(string $root, string $rootKey): array
    {
        $hit = $this->cache->get(self::infoKey($rootKey));
        if (is_array($hit) && is_int($hit['changesPerMeeting'] ?? null) && is_bool($hit['aggregator'] ?? null)) {
            return $hit + ['version' => ''];
        }
        $info = $this->call(fn (): array => $this->api->serverInfo($root));
        $this->cache->set(self::infoKey($rootKey), $info, self::INFO_TTL);

        return $info;
    }

    /**
     * A successful refresh in which no configured body is on the server: an empty list (cached and kept as
     * the last good one like any other), no watermark observation, and the unknown IDs in the status.
     *
     * @param int[] $unknown
     */
    private function onlyUnknown(Query $q, int $now, int $cap, array $unknown): RefreshResult
    {
        $diag = ['aggregator' => false, 'cap' => $cap, 'query_bodies' => [], 'unknown_services' => $unknown, 'calls' => $this->calls];
        $delta = new StateDelta(
            $q->root(),
            $q->key(),
            $now,
            [],
            [],
            $q->days(),
            ['query' => $q->toArray(), 'computed_at' => $now, 'meetings' => [], 'unknown_services' => $unknown],
            ['root' => $q->root(), 'last_refresh' => $now, 'found' => 0, 'diag' => $diag],
            false
        );

        return new RefreshResult([], $delta, false, $diag);
    }

    /**
     * The body tree, from the daily cache or GetServiceBodies (BmltApi rejects an empty or garbled response,
     * which fails the refresh). A cached tree that lacks a configured body is fetched again, since the body
     * may be new today; a body still missing after that is reported by the caller as unknown.
     *
     * @param int[] $services
     */
    private function serviceBodyTree(string $root, string $rootKey, array $services): ServiceBodyTree
    {
        $hit = $this->cache->get(self::bodiesKey($rootKey));
        if (is_array($hit) && $hit !== []) {
            $tree = ServiceBodyTree::fromApi($hit);
            if (self::missingBodies($tree, $services) === []) {
                return $tree;
            }
        }
        $rows = $this->call(fn (): array => $this->api->serviceBodies($root));
        $this->cache->set(self::bodiesKey($rootKey), $rows, self::BODIES_TTL);

        return ServiceBodyTree::fromApi($rows);
    }

    /**
     * @param int[] $services
     *
     * @return int[]
     */
    private static function missingBodies(ServiceBodyTree $tree, array $services): array
    {
        return array_values(array_filter($services, static fn (int $id): bool => !$tree->has($id)));
    }

    /**
     * The highest meeting ID in the whole-server change log from D - 30 through D - 1 23:59:59, or null when
     * there is none, and when that call ran. Cached per server and D - 1, so a failed or budget-stopped
     * refresh, or an overlapping one, does not repeat it.
     *
     * @return array{0: ?int, 1: int}
     */
    private function bootstrap(string $root, string $rootKey, Window $window, int $now): array
    {
        $key = self::bootstrapKey($rootKey, $window->boundaryDay());
        $hit = $this->cache->get($key);
        if (is_array($hit) && array_key_exists('max', $hit)) {
            $at = is_int($hit['at'] ?? null) && $hit['at'] > 0 ? $hit['at'] : $now;

            return [is_int($hit['max']) && $hit['max'] > 0 ? $hit['max'] : null, $at];
        }

        [$from, $to] = $window->bootstrapRange();
        $records = ChangeLog::parse($this->call(
            fn (): array => $this->api->changes($root, ['start_date' => $from, 'end_date' => $to])
        ));
        $max = Watermark::maxIdInRecords($records, $window->boundaryEnd());
        $this->cache->set($key, ['max' => $max, 'at' => $now], self::BOOTSTRAP_TTL);

        return [$max, $now];
    }

    /**
     * One API call, after the deadline check.
     *
     * @template T
     *
     * @param callable(): T $fn
     *
     * @return T
     */
    private function call(callable $fn)
    {
        if ($this->clock->now() > $this->deadline) {
            throw RefreshFailed::budget($this->budget);
        }
        $this->calls++;

        return $fn();
    }
}
