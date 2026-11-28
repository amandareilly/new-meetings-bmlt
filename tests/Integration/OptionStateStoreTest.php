<?php
/**
 * Wp\OptionStateStore: merge-on-write re-reads the database, the write lands even when the cached copy
 * already equals the new value, and the option is not autoloaded (build plan §3.4; Deltas N2, N3).
 */

use NewMeetings\Core\StateDelta;
use NewMeetings\Core\StateMerger;
use NewMeetings\Wp\OptionStateStore;
use NewMeetings\Wp\Services;

class OptionStateStoreTest extends WP_UnitTestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';
    private const TODAY = '2026-11-14';
    private const T = 1794689730;

    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
    }

    /**
     * @param array<string, int> $watermarks
     */
    private function delta(string $key, int $at, array $watermarks, int $id = 21480, int $rowBytes = 0): StateDelta
    {
        $query = ['root' => self::ROOT, 'services' => [1155], 'recursive' => true, 'days' => 30, 'dormancy' => 12];
        $row = ['id_bigint' => (string) $id, 'meeting_name' => 'Meeting ' . $id, 'comments' => str_repeat('x', $rowBytes)];

        return new StateDelta(
            self::ROOT,
            $key,
            $at,
            $watermarks,
            [],
            30,
            ['query' => $query, 'computed_at' => $at, 'meetings' => [['id' => $id, 'first_publish' => $at - 86400, 'via_truncation' => false, 'row' => $row]]],
            ['root' => self::ROOT, 'last_refresh' => $at, 'found' => 1, 'diag' => []]
        );
    }

    /**
     * Another request's write: straight to the database, behind this request's option cache.
     *
     * @param array<string, mixed> $value
     */
    private function writeBehindCache(array $value): void
    {
        global $wpdb;
        $wpdb->update($wpdb->options, ['option_value' => maybe_serialize($value)], ['option_name' => OptionStateStore::OPTION]);
    }

    public function test_mutate_rereads_db(): void
    {
        $store = new OptionStateStore();
        $a = StateMerger::apply([], $this->delta('aaaa', self::T, ['2026-10-14' => 21417]), self::TODAY);
        update_option(OptionStateStore::OPTION, $a, false);
        $this->assertSame($a, $store->read(), 'this request now has A cached');

        // Another request merges B and writes it.
        $b = StateMerger::apply($a, $this->delta('bbbb', self::T + 10, ['2026-11-14' => 21480]), self::TODAY);
        $this->writeBehindCache($b);
        $this->assertSame($a, get_option(OptionStateStore::OPTION), 'get_option still returns the stale copy');

        $seen = null;
        $store->mutate(function (array $fresh) use (&$seen): array {
            $seen = $fresh;

            return StateMerger::apply($fresh, $this->delta('cccc', self::T + 20, ['2026-11-14' => 21481], 21481), self::TODAY);
        });

        $this->assertSame($b, $seen, 'mutate passes the database copy, not the cached one');
        $db = $store->readFromDb();
        $this->assertSame(['aaaa', 'bbbb', 'cccc'], array_keys($db['lists']), 'both writes survive');
        $this->assertSame(['2026-10-14' => 21417, '2026-11-14' => 21481], $db['servers'][self::ROOT]['watermarks']);
        $this->assertSame($db, get_option(OptionStateStore::OPTION), 'the cache is not left stale either');
    }

    public function test_write_lands_when_cache_matches_new_value(): void
    {
        $store = new OptionStateStore();
        $x = StateMerger::apply([], $this->delta('aaaa', self::T, ['2026-11-14' => 21480]), self::TODAY);
        $y = StateMerger::apply([], $this->delta('bbbb', self::T + 5, ['2026-11-14' => 21490], 21490), self::TODAY);
        update_option(OptionStateStore::OPTION, $x, false);
        get_option(OptionStateStore::OPTION);
        $this->writeBehindCache($y);

        // The trap: update_option() compares with the cached X, sees no change and writes nothing.
        $this->assertFalse(update_option(OptionStateStore::OPTION, $x, false));
        $this->assertSame($y, $store->readFromDb());

        // mutate() deletes the cached copy first, so the same value does land.
        $store->mutate(static fn (array $fresh): array => $x);
        $this->assertSame($x, $store->readFromDb());
    }

    public function test_write_lands_when_row_is_autoloaded(): void
    {
        global $wpdb;
        $store = new OptionStateStore();
        $x = StateMerger::apply([], $this->delta('aaaa', self::T, ['2026-11-14' => 21480]), self::TODAY);
        $y = StateMerger::apply([], $this->delta('bbbb', self::T + 5, ['2026-11-14' => 21490], 21490), self::TODAY);
        // Created by something else, autoloaded: this request's copy lives in alloptions.
        add_option(OptionStateStore::OPTION, $x, '', 'yes');
        wp_cache_delete('alloptions', 'options');
        $this->assertSame($x, maybe_unserialize(wp_load_alloptions()[OptionStateStore::OPTION] ?? null));
        $this->assertSame($x, get_option(OptionStateStore::OPTION), 'served from alloptions');
        $this->writeBehindCache($y);

        $store->mutate(static fn (array $fresh): array => $x);

        $this->assertSame($x, $store->readFromDb());
        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", OptionStateStore::OPTION));
        $this->assertContains($autoload, ['no', 'off'], 'the write also turns autoload off');
    }

    public function test_unwritten_value_throws(): void
    {
        $store = new OptionStateStore();
        $x = StateMerger::apply([], $this->delta('aaaa', self::T, []), self::TODAY);
        $y = StateMerger::apply([], $this->delta('bbbb', self::T + 5, []), self::TODAY);
        update_option(OptionStateStore::OPTION, $x, false);
        // A filter that keeps the old value makes update_option() write nothing.
        $keep = static fn ($value, $old) => $old;
        add_filter('pre_update_option_' . OptionStateStore::OPTION, $keep, 10, 2);
        try {
            $store->mutate(static fn (array $fresh): array => $y);
            $this->fail('expected RuntimeException');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('Could not write new_meetings_state', $e->getMessage());
        } finally {
            remove_filter('pre_update_option_' . OptionStateStore::OPTION, $keep, 10);
        }
        $this->assertSame($x, $store->readFromDb());

        // Writing the value the database already has is not an error.
        $this->assertSame($x, $store->mutate(static fn (array $fresh): array => $fresh));
    }

    public function test_not_autoloaded(): void
    {
        global $wpdb;
        $store = new OptionStateStore();
        $this->assertSame([], $store->read(), 'no option yet');

        $store->mutate(fn (array $fresh): array => StateMerger::apply($fresh, $this->delta('aaaa', self::T, []), self::TODAY));

        $autoload = $wpdb->get_var($wpdb->prepare("SELECT autoload FROM {$wpdb->options} WHERE option_name = %s", OptionStateStore::OPTION));
        $this->assertContains($autoload, ['no', 'off'], 'WordPress 6.6+ writes "off", older versions "no"');
        wp_cache_delete('alloptions', 'options');
        $this->assertArrayNotHasKey(OptionStateStore::OPTION, wp_load_alloptions());
        $this->assertSame(['aaaa'], array_keys($store->read()['lists']));
    }

    public function test_byte_budget_applied_on_write(): void
    {
        $store = new OptionStateStore();
        $store->mutate(function (array $fresh): array {
            $s = $fresh;
            for ($i = 1; $i <= 12; $i++) {
                // Each list about 30 KB; written without StateMerger::apply, so only the store's caps apply.
                $s['lists'][sprintf('big%02d', $i)] = $this->delta('x', self::T + $i, [], 21000 + $i, 30000)->list();
            }

            return $s;
        });

        $db = $store->readFromDb();
        $this->assertLessThanOrEqual(StateMerger::STATE_BYTE_BUDGET, strlen(serialize($db)));
        $this->assertArrayHasKey('big12', $db['lists']);
        $this->assertArrayNotHasKey('big01', $db['lists']);
    }

    public function test_garbage_in_the_option_reads_as_empty(): void
    {
        update_option(OptionStateStore::OPTION, 'not a state', false);
        $store = new OptionStateStore();

        $this->assertSame([], $store->read());
        $this->assertSame([], $store->readFromDb());
        $out = $store->mutate(static fn (array $fresh): array => $fresh);
        $this->assertSame(StateMerger::emptyState(), $out);
    }
}
