<?php
/**
 * Two refreshes of one query that overlap (Delta N2, owner decision Q10): the transient lock is not atomic,
 * so both can take it. Each runs with its own state read, and each writes through
 * OptionStateStore::mutate(), which re-reads the option and merges. Whichever writes first, both watermark
 * observations, the newer last good list and the newer status survive.
 *
 * The overlap is staged with the real adapters: the outer refresh's last API call runs the inner refresh to
 * completion. The inner request's lock check is made to miss with the transient_{name} filter, as if its
 * get_transient() had run before the outer request's set_transient() landed.
 */

use NewMeetings\Core\BmltApi;
use NewMeetings\Core\ListResult;
use NewMeetings\Core\ListService;
use NewMeetings\Core\Query;
use NewMeetings\Core\Refresher;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\NullLogger;
use NewMeetings\Wp\OptionStateStore;
use NewMeetings\Wp\Services;
use NewMeetings\Wp\TransientCache;
use NewMeetings\Wp\TransientLock;

class OverlapTest extends WP_UnitTestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';
    private const D_MINUS_1 = '2026-10-14';
    private const TODAY = '2026-11-14';

    private FixedClock $clock;

    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
        Fixtures::liveOrSkip($this, '_meta.json');
        $this->clock = FixedClock::atCapture();
    }

    /**
     * One request: a new ListService on the real WordPress adapters.
     */
    private function request(FixtureApiClient $client): ListService
    {
        $cache = new TransientCache();

        return new ListService(
            new Refresher(new BmltApi($client), $cache, $this->clock),
            $cache,
            new TransientLock(),
            new OptionStateStore(),
            $this->clock,
            new NullLogger(),
            3600,
            1
        );
    }

    /**
     * A client whose ID-only search also sees an unpublished meeting 21490: today's observation is 21490.
     */
    private function highWatermarkClient(): FixtureApiClient
    {
        $ids = Fixtures::load('live/ids-1155-all.json');
        $ids[] = ['id_bigint' => '21490'];

        return (new FixtureApiClient())->route('GetSearchResults', ['services[]' => [1155]], $ids);
    }

    /**
     * Run $outer; at its last call (the meeting_ids[] search), 5 s later, run $inner from start to finish.
     * Returns [outer result, inner result].
     *
     * @return ListResult[]
     */
    private function overlap(FixtureApiClient $outer, FixtureApiClient $inner, Query $outerQuery, Query $innerQuery, bool $sameLock): array
    {
        $innerResult = null;
        $outer->onCall(function (int $n, string $switcher, array $params) use ($inner, $innerQuery, $sameLock, &$innerResult): void {
            if ($innerResult !== null || !isset($params['meeting_ids[]'])) {
                return;
            }
            $this->clock->advance(5);
            $filter = 'transient_' . TransientCache::PREFIX . ListService::lockKey($innerQuery);
            // One miss only: the inner lock check. Its later reads (release) see the real value.
            $miss = static function () use ($filter, &$miss) {
                remove_filter($filter, $miss);

                return false;
            };
            if ($sameLock) {
                $this->assertNotFalse(get_transient(TransientCache::PREFIX . ListService::lockKey($innerQuery)), 'the outer refresh holds the lock');
                add_filter($filter, $miss);
            }
            $innerResult = $this->request($inner)->get($innerQuery);
            remove_filter($filter, $miss);
        });
        $outerResult = $this->request($outer)->get($outerQuery);
        $this->assertNotNull($innerResult, 'the inner refresh ran');

        return [$outerResult, $innerResult];
    }

    /**
     * @return array<string, array{bool}>
     */
    public function orders(): array
    {
        return [
            'high observation writes last' => [true],
            'high observation writes first' => [false],
        ];
    }

    /**
     * @dataProvider orders
     */
    public function test_two_overlapping_refreshes_both_merge(bool $highIsOuter): void
    {
        $t0 = $this->clock->now();
        $high = $this->highWatermarkClient();
        $normal = new FixtureApiClient();
        $q = new Query(self::ROOT, [1155], true, 30, 12);
        [$outer, $inner] = $highIsOuter
            ? $this->overlap($high, $normal, $q, $q, true)
            : $this->overlap($normal, $high, $q, $q, true);

        // A double refresh: both computed the list and both searched by meeting_ids[] (Q10 accepts the cost).
        $this->assertSame(ListResult::FRESH, $outer->status());
        $this->assertSame(ListResult::FRESH, $inner->status());
        $this->assertSame([21480, 21479, 21430], $outer->ids());
        $this->assertSame([21480, 21479, 21430], $inner->ids());
        foreach ([$high, $normal] as $client) {
            $this->assertCount(1, array_filter($client->callsTo('GetSearchResults'), static fn (array $c): bool => isset($c['params']['meeting_ids[]'])));
        }

        $state = (new OptionStateStore())->readFromDb();
        $key = $q->key();
        // Both watermark observations: the bootstrap's D - 1 entry, and today the higher of 21490 and 21480.
        $this->assertSame([self::D_MINUS_1 => 21417, self::TODAY => 21490], $state['servers'][self::ROOT]['watermarks']);
        $this->assertSame([self::D_MINUS_1 => $t0], $state['servers'][self::ROOT]['bootstrapped']);
        $this->assertSame($t0 + 5, $state['servers'][self::ROOT]['last_seen']);
        // The newer last good list and status (the inner refresh, 5 s later) win, whichever wrote last.
        $this->assertSame($t0 + 5, $state['lists'][$key]['computed_at']);
        $this->assertSame([21480, 21479, 21430], array_column($state['lists'][$key]['meetings'], 'id'));
        $this->assertSame($t0 + 5, $state['status'][$key]['last_refresh']);
        $this->assertSame(3, $state['status'][$key]['found']);
        // Both released: the lock is free.
        $this->assertFalse(get_transient(TransientCache::PREFIX . ListService::lockKey($q)));
    }

    public function test_overlapping_refreshes_of_two_queries_both_merge(): void
    {
        $t0 = $this->clock->now();
        $region = new Query(self::ROOT, [1155], true, 30, 12);
        $area = new Query(self::ROOT, [1157], true, 30, 12);
        $this->overlap($this->highWatermarkClient(), new FixtureApiClient(), $region, $area, false);

        $state = (new OptionStateStore())->readFromDb();
        $this->assertEqualsCanonicalizing([$region->key(), $area->key()], array_keys($state['lists']));
        $this->assertEqualsCanonicalizing([$region->key(), $area->key()], array_keys($state['status']));
        $this->assertSame([21480, 21479, 21430], array_column($state['lists'][$region->key()]['meetings'], 'id'));
        $this->assertSame([21480, 21479], array_column($state['lists'][$area->key()]['meetings'], 'id'));
        $this->assertSame($t0, $state['status'][$region->key()]['last_refresh']);
        $this->assertSame($t0 + 5, $state['status'][$area->key()]['last_refresh']);
        $this->assertSame([self::D_MINUS_1 => 21417, self::TODAY => 21490], $state['servers'][self::ROOT]['watermarks']);
    }
}
