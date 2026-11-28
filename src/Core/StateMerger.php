<?php

namespace NewMeetings\Core;

/**
 * Pure operations on new_meetings_state (build plan §3.2, §3.4).
 *
 * apply() merges one refresh's delta into a state that was just read fresh from the database. It is
 * commutative: two overlapping refreshes give the same state whichever writes first.
 *
 *  - watermarks: per day the higher entry, normalised (never decreasing), pruned to max_days + 1 + 7;
 *  - max_days: the longest window seen, at most 365; last_seen: the latest refresh;
 *  - lists[key]: the newer computed_at wins; status[key]: per part, the newer timestamp wins
 *    (last_refresh for root/found/diag, last_error_at for last_error);
 *  - caps: at most 20 lists (oldest computed_at dropped) and 5 servers (least recently seen dropped, with
 *    their lists and status), then a byte budget that drops the oldest lists until serialize() of the state
 *    fits. Watermarks and servers are never dropped for size.
 *
 * Shape:
 *   version 1
 *   servers[root] = {watermarks: {day: id}, max_days, last_seen, bootstrapped: {day: ts}}
 *   lists[key]    = {query: {...}, computed_at, meetings: [NewMeeting::toArray(), ...]}
 *   status[key]   = {root, last_refresh, found, diag, last_error, last_error_at}
 */
class StateMerger
{
    public const VERSION = 1;
    public const MAX_LISTS = 20;
    public const MAX_SERVERS = 5;
    public const MAX_DAYS = 365;
    /** 256 KB: the option holds full search rows, and it is read on every refresh. */
    public const STATE_BYTE_BUDGET = 262144;

    /**
     * @return array{version: int, servers: array<string, mixed>, lists: array<string, mixed>, status: array<string, mixed>}
     */
    public static function emptyState(): array
    {
        return ['version' => self::VERSION, 'servers' => [], 'lists' => [], 'status' => []];
    }

    /**
     * Whatever was stored (possibly nothing, or garbage), in the documented shape. Malformed entries are dropped.
     *
     * @param mixed $state
     *
     * @return array{version: int, servers: array<string, mixed>, lists: array<string, mixed>, status: array<string, mixed>}
     */
    public static function normalise($state): array
    {
        $out = self::emptyState();
        if (!is_array($state)) {
            return $out;
        }
        foreach (is_array($state['servers'] ?? null) ? $state['servers'] : [] as $root => $srv) {
            if (!is_string($root) || $root === '' || !is_array($srv)) {
                continue;
            }
            $out['servers'][$root] = [
                'watermarks' => Watermark::normalise(is_array($srv['watermarks'] ?? null) ? $srv['watermarks'] : []),
                'max_days' => min(self::MAX_DAYS, max(0, (int) ($srv['max_days'] ?? 0))),
                'last_seen' => max(0, (int) ($srv['last_seen'] ?? 0)),
                'bootstrapped' => self::dayInts(is_array($srv['bootstrapped'] ?? null) ? $srv['bootstrapped'] : []),
            ];
        }
        foreach (is_array($state['lists'] ?? null) ? $state['lists'] : [] as $key => $list) {
            if (is_string($key) && is_array($list) && is_array($list['meetings'] ?? null)) {
                $list['computed_at'] = (int) ($list['computed_at'] ?? 0);
                $list['query'] = is_array($list['query'] ?? null) ? $list['query'] : [];
                $out['lists'][$key] = $list;
            }
        }
        foreach (is_array($state['status'] ?? null) ? $state['status'] : [] as $key => $status) {
            if (is_string($key) && is_array($status)) {
                $out['status'][$key] = $status;
            }
        }

        return $out;
    }

    /**
     * Merge one refresh into a freshly read state. $today (UTC Y-m-d) drives watermark pruning.
     *
     * @param mixed $fresh
     *
     * @return array<string, mixed>
     */
    public static function apply($fresh, StateDelta $d, string $today): array
    {
        $s = self::normalise($fresh);
        $root = $d->root();

        if ($d->touchesServer()) {
            $srv = $s['servers'][$root] ?? ['watermarks' => [], 'max_days' => 0, 'last_seen' => 0, 'bootstrapped' => []];
            $srv['max_days'] = min(self::MAX_DAYS, max($srv['max_days'], $d->maxDays()));
            $srv['last_seen'] = max($srv['last_seen'], $d->at());
            $keep = Watermark::keepDays($srv['max_days']);
            $srv['watermarks'] = Watermark::prune(Watermark::merge($srv['watermarks'], $d->watermarks()), $today, $keep);
            $boot = $srv['bootstrapped'];
            foreach (self::dayInts($d->bootstrapped()) as $day => $ts) {
                $boot[$day] = max($boot[$day] ?? 0, $ts);
            }
            $oldest = Window::addDays($today, -$keep);
            $boot = array_filter($boot, static fn (string $day): bool => strcmp($day, $oldest) >= 0, ARRAY_FILTER_USE_KEY);
            ksort($boot, SORT_STRING);
            $srv['bootstrapped'] = $boot;
            $s['servers'][$root] = $srv;
        }

        $key = $d->key();
        $list = $d->list();
        if ($list !== null) {
            $list['computed_at'] = (int) ($list['computed_at'] ?? $d->at());
            $s['lists'][$key] = self::newer($s['lists'][$key] ?? null, $list, 'computed_at');
        }

        $incoming = $d->status();
        $incoming['last_refresh'] = (int) ($incoming['last_refresh'] ?? $d->at());
        $s['status'][$key] = self::mergeStatus($s['status'][$key] ?? [], $incoming);

        return self::enforceCaps($s, $key, $d->touchesServer() ? $root : null);
    }

    /**
     * Record a failed refresh in status[key] only: the watermark and the last good list stay untouched.
     *
     * @param mixed $state
     *
     * @return array<string, mixed>
     */
    public static function recordFailure($state, string $key, string $root, string $message, int $ts): array
    {
        $s = self::normalise($state);
        $s['status'][$key] = self::mergeStatus($s['status'][$key] ?? [], [
            'root' => $root,
            'last_error' => $message,
            'last_error_at' => $ts,
        ]);

        return self::enforceCaps($s, $key);
    }

    /**
     * Remove a root server's entry and every list and status whose root it is (Settings calls this when the
     * root server changes, Q4).
     *
     * @param mixed $state
     *
     * @return array<string, mixed>
     */
    public static function clearServer($state, string $root): array
    {
        $s = self::normalise($state);

        return self::dropServer($s, Url::normaliseRoot($root));
    }

    /**
     * The last good list for a query key: {query, computed_at, meetings}, or null.
     *
     * @param mixed $state
     *
     * @return array<string, mixed>|null
     */
    public static function lastGood($state, string $key): ?array
    {
        return self::normalise($state)['lists'][$key] ?? null;
    }

    /**
     * Query keys whose last good list the byte budget dropped, with the size of each: key => bytes. Read
     * from the status notes enforceCaps() leaves.
     *
     * @param mixed $state
     *
     * @return array<string, int>
     */
    public static function evictedForSize($state): array
    {
        $s = self::normalise($state);
        $out = [];
        foreach ($s['status'] as $key => $status) {
            $note = $status['diag']['evicted'] ?? null;
            if (!isset($s['lists'][$key]) && is_array($note) && ($note['reason'] ?? '') === 'byte_budget') {
                $out[$key] = (int) ($note['bytes'] ?? 0);
            }
        }

        return $out;
    }

    /**
     * The stored (normalised) watermark entries for a root, or [].
     *
     * @param mixed $state
     *
     * @return array<string, int>
     */
    public static function watermarks($state, string $root): array
    {
        return self::normalise($state)['servers'][$root]['watermarks'] ?? [];
    }

    /**
     * The longest window used on a root, or 0.
     *
     * @param mixed $state
     */
    public static function maxDays($state, string $root): int
    {
        return self::normalise($state)['servers'][$root]['max_days'] ?? 0;
    }

    /**
     * Apply the count caps and the byte budget.
     *
     * Ties on the timestamp (two lists computed in the same second, two servers seen in the same second) go
     * to the entry being written now, $key and $root: the just-written list is never the one evicted for a
     * tie. Other ties are broken by key, so the result doesn't depend on array order.
     *
     * A list dropped for the byte budget leaves a note in its status diag:
     * evicted = {reason: "byte_budget", bytes: <its serialized size>}; see evictedForSize().
     *
     * @param array<string, mixed> $s A normalised state.
     *
     * @return array<string, mixed>
     */
    public static function enforceCaps(array $s, ?string $writingKey = null, ?string $root = null): array
    {
        // Servers: least recently seen first.
        if (count($s['servers']) > self::MAX_SERVERS) {
            $seen = array_map(static fn (array $srv): int => $srv['last_seen'], $s['servers']);
            foreach (self::oldestFirst($seen, $root) as $oldRoot) {
                if (count($s['servers']) <= self::MAX_SERVERS) {
                    break;
                }
                $s = self::dropServer($s, (string) $oldRoot);
            }
        }

        // Lists: oldest computed_at first. Their status goes with them.
        while (count($s['lists']) > self::MAX_LISTS) {
            $key = self::oldestList($s, $writingKey);
            unset($s['lists'][$key], $s['status'][$key]);
        }

        // Byte budget: drop the oldest lists until the state fits. A dropped list keeps its (small) status,
        // with a note saying why its last good list is gone.
        while ($s['lists'] !== [] && strlen(serialize($s)) > self::STATE_BYTE_BUDGET) {
            $key = self::oldestList($s, $writingKey);
            $bytes = strlen(serialize($s['lists'][$key]));
            unset($s['lists'][$key]);
            if (isset($s['status'][$key])) {
                $diag = is_array($s['status'][$key]['diag'] ?? null) ? $s['status'][$key]['diag'] : [];
                $diag['evicted'] = ['reason' => 'byte_budget', 'bytes' => $bytes];
                $s['status'][$key]['diag'] = $diag;
            }
        }

        // Status entries without a list (failures only, or lists dropped for size): keep the newest.
        if (count($s['status']) > self::MAX_LISTS) {
            $latest = [];
            foreach ($s['status'] as $key => $status) {
                if (!isset($s['lists'][$key])) {
                    $latest[$key] = max((int) ($status['last_refresh'] ?? 0), (int) ($status['last_error_at'] ?? 0));
                }
            }
            foreach (self::oldestFirst($latest, $writingKey) as $key) {
                if (count($s['status']) <= self::MAX_LISTS) {
                    break;
                }
                unset($s['status'][$key]);
            }
        }

        ksort($s['servers'], SORT_STRING);
        ksort($s['lists'], SORT_STRING);
        ksort($s['status'], SORT_STRING);

        return $s;
    }

    /**
     * @param array<string, mixed> $s
     *
     * @return array<string, mixed>
     */
    private static function dropServer(array $s, string $root): array
    {
        unset($s['servers'][$root]);
        foreach ($s['lists'] as $key => $list) {
            if (($list['query']['root'] ?? null) === $root) {
                unset($s['lists'][$key], $s['status'][$key]);
            }
        }
        foreach ($s['status'] as $key => $status) {
            if (($status['root'] ?? null) === $root) {
                unset($s['status'][$key]);
            }
        }

        return $s;
    }

    /**
     * @param array<string, mixed> $s
     */
    private static function oldestList(array $s, ?string $writing): string
    {
        $at = array_map(static fn (array $list): int => (int) $list['computed_at'], $s['lists']);

        return (string) self::oldestFirst($at, $writing)[0];
    }

    /**
     * Keys ordered by value ascending. On a tie $last (the entry being written) comes after the others, and
     * the rest are ordered by key, so the result never depends on insertion order.
     *
     * @param array<int|string, int> $values
     *
     * @return array<int, int|string>
     */
    private static function oldestFirst(array $values, ?string $last = null): array
    {
        $keys = array_keys($values);
        usort($keys, static fn ($a, $b): int => [$values[$a], (string) $a === $last ? 1 : 0, (string) $a]
            <=> [$values[$b], (string) $b === $last ? 1 : 0, (string) $b]);

        return $keys;
    }

    /**
     * The entry with the larger $field; on a tie the larger serialisation, so the choice is order-independent.
     *
     * @param array<string, mixed>|null $a
     * @param array<string, mixed>      $b
     *
     * @return array<string, mixed>
     */
    private static function newer(?array $a, array $b, string $field): array
    {
        if ($a === null) {
            return $b;
        }
        $cmp = [(int) ($a[$field] ?? 0), serialize($a)] <=> [(int) ($b[$field] ?? 0), serialize($b)];

        return $cmp >= 0 ? $a : $b;
    }

    /**
     * Per part, the newer timestamp wins: {root, last_refresh, found, diag} by last_refresh, and
     * {last_error, last_error_at} by last_error_at.
     *
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     *
     * @return array<string, mixed>
     */
    private static function mergeStatus(array $a, array $b): array
    {
        $refresh = static function (array $s): ?array {
            if (!isset($s['last_refresh'])) {
                return null;
            }

            return [
                'last_refresh' => (int) $s['last_refresh'],
                'found' => (int) ($s['found'] ?? 0),
                'diag' => is_array($s['diag'] ?? null) ? $s['diag'] : [],
            ];
        };
        $error = static function (array $s): ?array {
            if (!isset($s['last_error_at'])) {
                return null;
            }

            return ['last_error_at' => (int) $s['last_error_at'], 'last_error' => (string) ($s['last_error'] ?? '')];
        };

        $out = ['root' => (string) ($b['root'] ?? $a['root'] ?? '')];
        if (isset($a['root'], $b['root']) && $a['root'] !== $b['root']) {
            // Same key means same query, so the same root; keep the choice order-independent anyway.
            $out['root'] = max((string) $a['root'], (string) $b['root']);
        }

        $ra = $refresh($a);
        $rb = $refresh($b);
        $r = $ra === null ? $rb : ($rb === null ? $ra : self::newer($ra, $rb, 'last_refresh'));
        $out += $r ?? ['last_refresh' => 0, 'found' => 0, 'diag' => []];

        $ea = $error($a);
        $eb = $error($b);
        $e = $ea === null ? $eb : ($eb === null ? $ea : self::newer($ea, $eb, 'last_error_at'));
        $out += $e ?? ['last_error_at' => 0, 'last_error' => ''];

        return $out;
    }

    /**
     * Valid Y-m-d keys with positive int values, sorted.
     *
     * @param array<mixed> $entries
     *
     * @return array<string, int>
     */
    private static function dayInts(array $entries): array
    {
        $out = [];
        foreach ($entries as $day => $ts) {
            if (is_string($day) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) === 1 && is_numeric($ts) && (int) $ts > 0) {
                $out[$day] = (int) $ts;
            }
        }
        ksort($out, SORT_STRING);

        return $out;
    }
}
