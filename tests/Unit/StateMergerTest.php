<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\StateDelta;
use NewMeetings\Core\StateMerger;
use PHPUnit\Framework\TestCase;

/**
 * Core\StateMerger: merge-on-write of new_meetings_state (build plan §3.2, §3.4).
 */
class StateMergerTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';
    private const TODAY = '2026-11-14';
    private const T = 1794689730;

    /**
     * @param array<string, int> $watermarks
     * @param array<int, int>    $ids
     */
    private function delta(string $key, int $at, array $watermarks, array $ids = [21480], int $days = 30, string $root = self::ROOT, int $rowBytes = 0): StateDelta
    {
        $meetings = array_map(static fn (int $id): array => [
            'id' => $id,
            'first_publish' => $at - 86400,
            'via_truncation' => false,
            'row' => ['id_bigint' => (string) $id, 'meeting_name' => 'Meeting ' . $id, 'comments' => str_repeat('x', $rowBytes)],
        ], $ids);

        return new StateDelta(
            $root,
            $key,
            $at,
            $watermarks,
            [],
            $days,
            ['query' => ['root' => $root, 'services' => [1155], 'recursive' => true, 'days' => $days, 'dormancy' => 12], 'computed_at' => $at, 'meetings' => $meetings],
            ['root' => $root, 'last_refresh' => $at, 'found' => count($ids), 'diag' => ['at' => $at]]
        );
    }

    /**
     * @param StateDelta[]         $deltas
     * @param array<string, mixed> $start
     *
     * @return array<string, mixed>
     */
    private function applyAll(array $deltas, array $start = []): array
    {
        $s = $start;
        foreach ($deltas as $d) {
            $s = StateMerger::apply($s, $d, self::TODAY);
        }

        return $s;
    }

    public function test_concurrent_deltas_commute(): void
    {
        $start = StateMerger::apply([], $this->delta('aaaa', self::T - 3600, ['2026-10-14' => 21417, '2026-11-13' => 21478]), self::TODAY);
        $a = $this->delta('aaaa', self::T, ['2026-11-14' => 21480], [21480, 21479]);
        $b = $this->delta('bbbb', self::T + 30, ['2026-11-14' => 21481, '2026-10-14' => 21410], [21481], 7);
        $c = $this->delta('aaaa', self::T + 5, ['2026-11-14' => 21479], [21479]);

        $orders = [[$a, $b, $c], [$c, $b, $a], [$b, $a, $c], [$b, $c, $a]];
        $results = array_map(fn (array $o): array => $this->applyAll($o, $start), $orders);
        foreach ($results as $i => $r) {
            $this->assertSame($results[0], $r, 'order ' . $i);
        }

        $s = $results[0];
        // Both watermark observations survive, per day the higher, never decreasing.
        $this->assertSame(['2026-10-14' => 21417, '2026-11-13' => 21478, '2026-11-14' => 21481], $s['servers'][self::ROOT]['watermarks']);
        $this->assertSame(30, $s['servers'][self::ROOT]['max_days']);
        $this->assertSame(self::T + 30, $s['servers'][self::ROOT]['last_seen']);
        $this->assertSame(['aaaa', 'bbbb'], array_keys($s['lists']));
        $this->assertSame(['aaaa', 'bbbb'], array_keys($s['status']));
        $this->assertSame(self::T + 5, $s['lists']['aaaa']['computed_at'], 'the newer list wins, not the last write');
    }

    public function test_newer_last_good_wins(): void
    {
        $old = $this->delta('aaaa', self::T, [], [21430]);
        $new = $this->delta('aaaa', self::T + 60, [], [21480]);

        foreach ([[$old, $new], [$new, $old]] as $order) {
            $s = $this->applyAll($order);
            $this->assertSame([21480], array_column($s['lists']['aaaa']['meetings'], 'id'));
            $this->assertSame(self::T + 60, $s['status']['aaaa']['last_refresh']);
            $this->assertSame(1, $s['status']['aaaa']['found']);
        }
        $this->assertSame(StateMerger::lastGood($this->applyAll([$old, $new]), 'aaaa'), $this->applyAll([$new, $old])['lists']['aaaa']);
        $this->assertNull(StateMerger::lastGood([], 'aaaa'));
    }

    public function test_failure_touches_status_only(): void
    {
        $s = $this->applyAll([$this->delta('aaaa', self::T, ['2026-11-14' => 21480])]);
        $failed = StateMerger::recordFailure($s, 'aaaa', self::ROOT, 'HTTP 500 from GetChanges', self::T + 100);

        $this->assertSame($s['servers'], $failed['servers']);
        $this->assertSame($s['lists'], $failed['lists']);
        $this->assertSame('HTTP 500 from GetChanges', $failed['status']['aaaa']['last_error']);
        $this->assertSame(self::T + 100, $failed['status']['aaaa']['last_error_at']);
        $this->assertSame(self::T, $failed['status']['aaaa']['last_refresh']);

        // An older success landing after the failure keeps the newer error, and vice versa.
        $late = StateMerger::apply($failed, $this->delta('aaaa', self::T + 50, []), self::TODAY);
        $this->assertSame('HTTP 500 from GetChanges', $late['status']['aaaa']['last_error']);
        $this->assertSame(self::T + 50, $late['status']['aaaa']['last_refresh']);
        $older = StateMerger::recordFailure($late, 'aaaa', self::ROOT, 'older error', self::T + 10);
        $this->assertSame('HTTP 500 from GetChanges', $older['status']['aaaa']['last_error']);
    }

    public function test_lru_caps(): void
    {
        $deltas = [];
        for ($i = 1; $i <= StateMerger::MAX_LISTS + 5; $i++) {
            $deltas[] = $this->delta(sprintf('list%02d', $i), self::T + $i, []);
        }
        $s = $this->applyAll($deltas);
        $this->assertCount(StateMerger::MAX_LISTS, $s['lists']);
        $this->assertArrayNotHasKey('list05', $s['lists'], 'the oldest five are dropped');
        $this->assertArrayHasKey('list06', $s['lists']);
        $this->assertSame(array_keys($s['lists']), array_keys($s['status']), 'status goes with its list');

        $servers = [];
        for ($i = 1; $i <= StateMerger::MAX_SERVERS + 2; $i++) {
            $servers[] = $this->delta('srv' . $i, self::T + $i, ['2026-11-14' => 100 + $i], [1], 30, 'https://s' . $i . '.example.org/main_server');
        }
        $s = $this->applyAll($servers);
        $this->assertCount(StateMerger::MAX_SERVERS, $s['servers']);
        $this->assertArrayNotHasKey('https://s1.example.org/main_server', $s['servers']);
        $this->assertArrayNotHasKey('https://s2.example.org/main_server', $s['servers']);
        $this->assertArrayNotHasKey('srv1', $s['lists'], 'a dropped server takes its lists');
        $this->assertArrayNotHasKey('srv2', $s['status']);
        $this->assertArrayHasKey('srv3', $s['lists']);

        // Failure-only status entries are capped too, oldest first.
        $f = [];
        for ($i = 1; $i <= StateMerger::MAX_LISTS + 3; $i++) {
            $f = StateMerger::recordFailure($f, 'fail' . $i, self::ROOT, 'down', self::T + $i);
        }
        $this->assertCount(StateMerger::MAX_LISTS, $f['status']);
        $this->assertArrayNotHasKey('fail3', $f['status']);
        $this->assertArrayHasKey('fail4', $f['status']);
    }

    public function test_byte_budget_evicts_oldest_lists(): void
    {
        $deltas = [];
        for ($i = 1; $i <= 12; $i++) {
            // About 30 KB per list: twelve of them are well over 256 KB.
            $deltas[] = $this->delta(sprintf('big%02d', $i), self::T + $i, ['2026-11-14' => 21480 + $i], [21000 + $i], 30, self::ROOT, 30000);
        }
        $s = $this->applyAll($deltas);

        $this->assertLessThanOrEqual(StateMerger::STATE_BYTE_BUDGET, strlen(serialize($s)));
        $this->assertArrayHasKey('big12', $s['lists'], 'the newest list is kept');
        $this->assertArrayNotHasKey('big01', $s['lists'], 'the oldest list is dropped');
        $kept = array_keys($s['lists']);
        $this->assertSame(range(13 - count($kept), 12), array_map(static fn (string $k): int => (int) substr($k, 3), $kept), 'only the oldest go');
        $this->assertGreaterThan(5, count($kept));
        // Watermarks and status are never dropped for size.
        $this->assertSame(['2026-11-14' => 21492], $s['servers'][self::ROOT]['watermarks']);
        $this->assertCount(12, $s['status']);
    }

    public function test_byte_budget_note_on_evicted_list(): void
    {
        // One list alone over the budget is dropped outright; its status says so.
        $s = $this->applyAll([$this->delta('huge', self::T, ['2026-11-14' => 21480], [21480], 30, self::ROOT, StateMerger::STATE_BYTE_BUDGET + 1000)]);

        $this->assertArrayNotHasKey('huge', $s['lists']);
        $note = $s['status']['huge']['diag']['evicted'];
        $this->assertSame('byte_budget', $note['reason']);
        $this->assertGreaterThan(StateMerger::STATE_BYTE_BUDGET, $note['bytes']);
        $this->assertSame(['huge' => $note['bytes']], StateMerger::evictedForSize($s));
        $this->assertSame(['2026-11-14' => 21480], $s['servers'][self::ROOT]['watermarks'], 'the watermark is kept');

        // The next refresh of that query fits: the list is back and the note gone.
        $s = StateMerger::apply($s, $this->delta('huge', self::T + 60, []), self::TODAY);
        $this->assertArrayHasKey('huge', $s['lists']);
        $this->assertArrayNotHasKey('evicted', $s['status']['huge']['diag']);
        $this->assertSame([], StateMerger::evictedForSize($s));
    }

    public function test_lru_ties_keep_the_entry_being_written(): void
    {
        // Twenty lists computed in the same second; a twenty-first in that second whose key sorts first.
        $deltas = [];
        for ($i = 1; $i <= StateMerger::MAX_LISTS; $i++) {
            $deltas[] = $this->delta(sprintf('m%02d', $i), self::T, []);
        }
        $deltas[] = $this->delta('a000', self::T, []);
        $s = $this->applyAll($deltas);
        $this->assertCount(StateMerger::MAX_LISTS, $s['lists']);
        $this->assertArrayHasKey('a000', $s['lists'], 'the list just written is not the tie loser');
        $this->assertArrayNotHasKey('m01', $s['lists']);

        // The same for servers seen in the same second.
        $servers = [];
        for ($i = 1; $i <= StateMerger::MAX_SERVERS; $i++) {
            $servers[] = $this->delta('s' . $i, self::T, [], [1], 30, 'https://s' . $i . '.example.org/main_server');
        }
        $servers[] = $this->delta('s0', self::T, [], [1], 30, 'https://a.example.org/main_server');
        $s = $this->applyAll($servers);
        $this->assertArrayHasKey('https://a.example.org/main_server', $s['servers']);
        $this->assertArrayNotHasKey('https://s1.example.org/main_server', $s['servers']);

        // Byte budget ties too: the newest-written of equal-age big lists survives.
        $big = [];
        for ($i = 1; $i <= 12; $i++) {
            $big[] = $this->delta(sprintf('z%02d', $i), self::T, [], [21000 + $i], 30, self::ROOT, 30000);
        }
        $big[] = $this->delta('b000', self::T, [], [22000], 30, self::ROOT, 30000);
        $this->assertArrayHasKey('b000', $this->applyAll($big)['lists']);

        // Failure-only status entries: the one being recorded survives a tie.
        $f = [];
        for ($i = 1; $i <= StateMerger::MAX_LISTS; $i++) {
            $f = StateMerger::recordFailure($f, sprintf('f%02d', $i), self::ROOT, 'down', self::T);
        }
        $f = StateMerger::recordFailure($f, 'a-fail', self::ROOT, 'down', self::T);
        $this->assertArrayHasKey('a-fail', $f['status']);
    }

    public function test_clear_server(): void
    {
        $other = 'https://other.example.org/main_server';
        $s = $this->applyAll([
            $this->delta('aaaa', self::T, ['2026-11-14' => 21480]),
            $this->delta('bbbb', self::T, ['2026-11-14' => 99], [1], 30, $other),
        ]);
        $s = StateMerger::recordFailure($s, 'cccc', self::ROOT, 'down', self::T);

        $cleared = StateMerger::clearServer($s, self::ROOT . '/');
        $this->assertSame([$other], array_keys($cleared['servers']));
        $this->assertSame(['bbbb'], array_keys($cleared['lists']));
        $this->assertSame(['bbbb'], array_keys($cleared['status']), 'failure-only status of the root goes too');
    }

    public function test_max_days_capped(): void
    {
        $s = $this->applyAll([$this->delta('aaaa', self::T, [], [1], 400)]);
        $this->assertSame(StateMerger::MAX_DAYS, $s['servers'][self::ROOT]['max_days']);

        $s = $this->applyAll([$this->delta('aaaa', self::T, [], [1], 90), $this->delta('bbbb', self::T, [], [1], 7)]);
        $this->assertSame(90, $s['servers'][self::ROOT]['max_days'], 'the longest window is kept');
    }

    public function test_watermarks_pruned_to_max_days_plus_eight(): void
    {
        // max_days 30: keep from today - 38 days (2026-10-07) on.
        $s = $this->applyAll([$this->delta('aaaa', self::T, ['2026-10-06' => 21300, '2026-10-07' => 21310, '2026-11-14' => 21480])]);
        $this->assertSame(['2026-10-07' => 21310, '2026-11-14' => 21480], $s['servers'][self::ROOT]['watermarks']);
    }

    public function test_normalise_garbage(): void
    {
        $this->assertSame(StateMerger::emptyState(), StateMerger::normalise('not an array'));
        $this->assertSame(StateMerger::emptyState(), StateMerger::normalise(['servers' => 'x', 'lists' => [1, 2], 'status' => null]));
        $s = StateMerger::normalise(['servers' => [self::ROOT => ['watermarks' => ['2026-11-14' => '21480', 'bad' => 5, '2026-11-13' => 0]]]]);
        $this->assertSame(['2026-11-14' => 21480], $s['servers'][self::ROOT]['watermarks']);
    }

    public function test_aggregator_delta_leaves_servers_alone(): void
    {
        $d = new StateDelta(self::ROOT, 'aaaa', self::T, [], [], 30, null, ['root' => self::ROOT, 'last_refresh' => self::T, 'found' => 0, 'diag' => ['aggregator' => true]], false);
        $s = StateMerger::apply([], $d, self::TODAY);

        $this->assertSame([], $s['servers']);
        $this->assertSame([], $s['lists']);
        $this->assertTrue($s['status']['aaaa']['diag']['aggregator']);
    }
}
