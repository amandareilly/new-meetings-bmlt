<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\BmltApi;
use NewMeetings\Core\NewMeeting;
use NewMeetings\Core\Query;
use NewMeetings\Core\Refresher;
use NewMeetings\Core\RefreshFailed;
use NewMeetings\Core\RefreshResult;
use NewMeetings\Core\StateMerger;
use NewMeetings\Tests\Fakes\ArrayCache;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * Core\Refresher over the live capture, FixedClock frozen at captured_at (build plan §2.4 R0 to R7).
 *
 * Captured window: D = 2026-10-15, D - 1 = 2026-10-14, bootstrap 2026-09-15..2026-10-14 (max ID 21417).
 */
class RefresherTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';
    private const D_MINUS_1 = '2026-10-14';
    private const TODAY = '2026-11-14';
    private const GOLDEN = 'expected/new-1155.json';

    private FixedClock $clock;
    private ArrayCache $cache;

    protected function setUp(): void
    {
        Fixtures::liveOrSkip($this, '_meta.json');
        $this->clock = FixedClock::atCapture();
        $this->cache = new ArrayCache($this->clock);
    }

    private function refresher(FixtureApiClient $client, int $budget = Refresher::DEFAULT_BUDGET): Refresher
    {
        return new Refresher(new BmltApi($client), $this->cache, $this->clock, $budget);
    }

    /**
     * @param array<int, int> $services
     */
    private function query(array $services = [1155], bool $recursive = true, int $days = 30, int $months = 12, string $root = self::ROOT): Query
    {
        return new Query($root, $services, $recursive, $days, $months);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function refreshOnce(?FixtureApiClient $client = null, ?Query $q = null, array $state = []): RefreshResult
    {
        return $this->refresher($client ?? new FixtureApiClient())->refresh($q ?? $this->query(), $state);
    }

    /**
     * @return int[]
     */
    private function ids(RefreshResult $r): array
    {
        return array_map(static fn (NewMeeting $m): int => $m->id(), $r->meetings());
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function bootstrapCalls(FixtureApiClient $client): array
    {
        return array_values(array_filter(
            $client->callsTo('GetChanges'),
            static fn (array $c): bool => isset($c['params']['end_date'])
        ));
    }

    /**
     * @return int[]
     */
    private function lookupIds(FixtureApiClient $client): array
    {
        $ids = [];
        foreach ($client->callsTo('GetChanges') as $c) {
            if (isset($c['params']['meeting_id'])) {
                $ids[] = (int) $c['params']['meeting_id'];
            }
        }

        return $ids;
    }

    /**
     * A client whose whole-server bootstrap returns nothing: no boundary, so every created event is looked up.
     */
    private function emptyBootstrapClient(): FixtureApiClient
    {
        return (new FixtureApiClient())->route('GetChanges', ['end_date' => self::D_MINUS_1], 'derived/window-empty.json');
    }

    /**
     * @param array<string, int> $watermarks
     *
     * @return array<string, mixed>
     */
    private function stateWith(array $watermarks, int $maxDays = 30): array
    {
        return ['version' => 1, 'servers' => [self::ROOT => ['watermarks' => $watermarks, 'max_days' => $maxDays, 'last_seen' => 1]]];
    }

    public function test_golden_region_1155(): void
    {
        $client = new FixtureApiClient();
        $q = $this->query();
        $result = $this->refreshOnce($client, $q);

        $this->assertSame([21480, 21479, 21430], $this->ids($result), 'newest first');

        $actual = [
            '_about' => [
                'generated_by' => 'tests/Unit/RefresherTest.php test_golden_region_1155 (UPDATE_GOLDEN=1 rewrites it)',
                'fixtures' => 'tests/fixtures/live, FixedClock at _meta.json captured_at',
                'now_utc' => gmdate('Y-m-d H:i:s', $this->clock->now()),
                'query' => $q->toArray(),
            ],
            'earliest_new_id' => $result->diagnostics()['earliest_new_id'],
            'watermarks' => $result->delta()->watermarks(),
            'meetings' => array_map(static fn (NewMeeting $m): array => [
                'id' => $m->id(),
                'first_publish' => $m->firstPublishTs(),
                'first_publish_utc' => gmdate('Y-m-d H:i:s', $m->firstPublishTs()),
                'via_truncation' => $m->viaTruncation(),
                'row' => $m->row(),
            ], $result->meetings()),
        ];

        $path = Fixtures::path(self::GOLDEN);
        if (getenv('UPDATE_GOLDEN') === '1') {
            file_put_contents($path, json_encode($actual, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");
        }
        $this->assertFileExists($path, 'Run with UPDATE_GOLDEN=1 once, review, and commit ' . self::GOLDEN);
        $this->assertSame(json_decode((string) file_get_contents($path), true), $actual);

        $this->assertSame(21418, $result->diagnostics()['earliest_new_id']);
        $this->assertSame([self::D_MINUS_1 => 21417, self::TODAY => 21480], $result->delta()->watermarks());
        $this->assertSame([
            'GetServerInfo []',
            'GetServiceBodies []',
            'GetChanges {"start_date":"2026-09-15","end_date":"2026-10-14"}',
            'GetChanges {"start_date":"2026-10-14","service_body_id":1155}',
            'GetSearchResults {"services[]":[1155],"recursive":1,"advanced_published":0,"data_field_key":"id_bigint"}',
            'GetSearchResults {"meeting_ids[]":[21429,21430,21431,21479,21480]}',
        ], array_map(static fn (array $c): string => $c['switcher'] . ' ' . json_encode($c['params']), $client->calls()));
    }

    public function test_delta_carries_list_and_status(): void
    {
        $result = $this->refreshOnce();
        $delta = $result->delta();
        $now = $this->clock->now();

        $this->assertSame($this->query()->key(), $delta->key());
        $this->assertSame(self::ROOT, $delta->root());
        $this->assertSame(30, $delta->maxDays());
        $this->assertTrue($delta->touchesServer());
        $this->assertSame($now, $delta->list()['computed_at']);
        $this->assertSame($this->query()->toArray(), $delta->list()['query']);
        $this->assertSame([21480, 21479, 21430], array_column($delta->list()['meetings'], 'id'));
        $this->assertSame(3, $delta->status()['found']);
        $this->assertSame($now, $delta->status()['last_refresh']);
        $this->assertSame([1155], $delta->status()['diag']['query_bodies']);
        $this->assertSame(5, $delta->status()['diag']['cap']);
        $this->assertSame(5, $delta->status()['diag']['events']);
        $this->assertSame(0, $delta->status()['diag']['lookups']);
    }

    public function test_area_1163_uses_query_body_1155(): void
    {
        $client = new FixtureApiClient();
        $result = $this->refreshOnce($client, $this->query([1163]));

        $window = array_values(array_filter($client->callsTo('GetChanges'), static fn (array $c): bool => isset($c['params']['service_body_id'])));
        $this->assertCount(1, $window);
        $this->assertSame(['start_date' => self::D_MINUS_1, 'service_body_id' => 1155], $window[0]['params']);
        $this->assertSame([1155], $client->callsTo('GetSearchResults')[0]['params']['services[]']);
        // 1163 had no new meetings in the captured window; 21430 is in 1162, 21479/21480 in 1157.
        $this->assertSame([], $this->ids($result));
        $this->assertSame([21480, 21479], $this->ids($this->refreshOnce(null, $this->query([1157]))));
    }

    public function test_bootstrap_once_when_entry_missing(): void
    {
        $first = new FixtureApiClient();
        $result = $this->refreshOnce($first);
        $this->assertCount(1, $this->bootstrapCalls($first));
        $this->assertTrue($result->diagnostics()['bootstrapped']);

        // The next refresh reads the merged state: the D - 1 entry is there, so no bootstrap, even with a cold cache.
        $state = StateMerger::apply([], $result->delta(), self::TODAY);
        $this->cache = new ArrayCache($this->clock);
        $second = new FixtureApiClient();
        $again = $this->refreshOnce($second, null, $state);
        $this->assertSame([], $this->bootstrapCalls($second));
        $this->assertFalse($again->diagnostics()['bootstrapped']);
        $this->assertSame(21418, $again->diagnostics()['earliest_new_id']);

        // A refresh whose state was not saved (it failed later on) still finds the day's bootstrap in the cache.
        $third = new FixtureApiClient();
        $this->refreshOnce($third);
        $this->refreshOnce($third);
        $this->assertCount(1, $this->bootstrapCalls($third));
        $this->assertSame(['boot_' . $this->query()->rootKey() . '_20261014'], $this->cache->keys('boot_'));
    }

    public function test_bootstrap_has_end_date_no_service_body(): void
    {
        $client = new FixtureApiClient();
        $this->refreshOnce($client);

        $boot = $this->bootstrapCalls($client);
        $this->assertCount(1, $boot);
        $this->assertSame(['start_date' => '2026-09-15', 'end_date' => self::D_MINUS_1], $boot[0]['params']);
    }

    public function test_bootstrap_saved_as_d_minus_1(): void
    {
        $result = $this->refreshOnce();

        $this->assertSame(21417, $result->delta()->watermarks()[self::D_MINUS_1]);
        $this->assertSame([self::D_MINUS_1 => $this->clock->now()], $result->delta()->bootstrapped());

        // A later refresh that reuses the cached bootstrap (its state was not saved) keeps when the call ran.
        $at = $this->clock->now();
        $this->clock->advance(120);
        $again = $this->refreshOnce();
        $this->assertSame([self::D_MINUS_1 => $at], $again->delta()->bootstrapped());
        $this->assertSame(21417, $again->delta()->watermarks()[self::D_MINUS_1]);
    }

    public function test_no_bootstrap_when_entry_present(): void
    {
        $client = new FixtureApiClient();
        $result = $this->refreshOnce($client, null, $this->stateWith([self::D_MINUS_1 => 21417]));

        $this->assertSame([], $this->bootstrapCalls($client));
        $this->assertSame([], $result->delta()->bootstrapped());
        $this->assertSame([self::TODAY => 21480], $result->delta()->watermarks());
        $this->assertSame(21418, $result->diagnostics()['earliest_new_id']);
        $this->assertSame([21480, 21479, 21430], $this->ids($result));
    }

    public function test_empty_bootstrap_saves_no_entry(): void
    {
        $client = $this->emptyBootstrapClient();
        $result = $this->refreshOnce($client);

        $this->assertArrayNotHasKey(self::D_MINUS_1, $result->delta()->watermarks());
        $this->assertSame([self::TODAY => 21480], $result->delta()->watermarks());
        $this->assertSame([], $result->delta()->bootstrapped());
        $this->assertNull($result->diagnostics()['earliest_new_id'], 'no boundary');
        // Watermark::MAX_ID + 1 as the boundary: every created event gets the defensive restore lookup.
        $this->assertSame([21429, 21430, 21431, 21479, 21480], $this->lookupIds($client));
        $this->assertSame([21480, 21479, 21430], $this->ids($result));

        // The empty result is cached for the day too, so a quiet server is not bootstrapped on every refresh.
        $this->refreshOnce($client);
        $this->assertCount(1, $this->bootstrapCalls($client));
    }

    public function test_aggregator_short_circuit(): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', [], 'derived/server-info-aggregator.json');
        $result = $this->refreshOnce($client);

        $this->assertSame(['GetServerInfo'], array_column($client->calls(), 'switcher'));
        $this->assertTrue($result->aggregator());
        $this->assertSame([], $result->meetings());
        $this->assertNull($result->delta()->list(), 'no last good list for an aggregator');
        $this->assertSame([], $result->delta()->watermarks());
        $this->assertFalse($result->delta()->touchesServer());
        $this->assertTrue($result->delta()->status()['diag']['aggregator']);

        $live = Fixtures::meta()['aggregator_root'] ?? '';
        if (is_string($live) && $live !== '' && Fixtures::exists('live/aggregator-server-info.json')) {
            $captured = new FixtureApiClient();
            $this->assertTrue($this->refreshOnce($captured, $this->query([1], true, 30, 12, $live))->aggregator());
            $this->assertSame(1, $captured->callCount());
        }
    }

    public function test_stops_at_first_failed_call(): void
    {
        foreach (['golden' => [new FixtureApiClient(), 6], 'with lookups' => [$this->emptyBootstrapClient(), 11]] as $name => [$probe, $total]) {
            $this->cache = new ArrayCache($this->clock);
            $this->refreshOnce($probe);
            $this->assertSame($total, $probe->callCount(), $name);

            for ($n = 1; $n <= $total; $n++) {
                $this->cache = new ArrayCache($this->clock);
                $client = $name === 'golden' ? new FixtureApiClient() : $this->emptyBootstrapClient();
                $client->failOnCall($n);
                try {
                    $this->refreshOnce($client);
                    $this->fail($name . ': call ' . $n . ' failed, but the refresh returned a result');
                } catch (RefreshFailed $e) {
                    $this->assertSame(RefreshFailed::REASON_ERROR, $e->reason(), $name . ' call ' . $n);
                    $this->assertStringContainsString('Simulated failure on call ' . $n, $e->getMessage());
                    $this->assertSame($n, $client->callCount(), $name . ': no call after the failed call ' . $n);
                }
                $this->assertSame([], $this->cache->keys('list_'), 'the refresher never caches a list');
            }
        }
    }

    public function test_any_throwable_becomes_refresh_failed(): void
    {
        // A row that is not an object makes ChangeLog::parse() throw InvalidResponse; a broken invariant would be
        // a LogicException. Either way the caller sees one RefreshFailed with the cause kept.
        $client = (new FixtureApiClient())->route('GetChanges', ['service_body_id' => 1155], ['not a record']);
        try {
            $this->refreshOnce($client);
            $this->fail('expected RefreshFailed');
        } catch (RefreshFailed $e) {
            $this->assertSame(RefreshFailed::REASON_ERROR, $e->reason());
            $this->assertNotNull($e->getPrevious());
        }
    }

    public function test_garbled_bodies_fail_the_refresh(): void
    {
        $cases = [
            'empty' => [],
            'garbled' => [['id' => 'x', 'parent_id' => ''], ['id' => '', 'parent_id' => '']],
        ];
        foreach ($cases as $name => $rows) {
            $this->cache = new ArrayCache($this->clock);
            $client = (new FixtureApiClient())->route('GetServiceBodies', [], $rows);
            try {
                $this->refreshOnce($client);
                $this->fail($name . ': expected RefreshFailed');
            } catch (RefreshFailed $e) {
                $this->assertSame(RefreshFailed::REASON_ERROR, $e->reason(), $name);
                $this->assertStringContainsString('GetServiceBodies', $e->getMessage(), $name);
            }
            $this->assertSame(['GetServerInfo', 'GetServiceBodies'], array_column($client->calls(), 'switcher'), $name . ': stops there');
            $this->assertSame([], $this->cache->keys('bodies_'), $name . ': nothing cached');
        }
    }

    public function test_unknown_service_is_reported_not_a_failure(): void
    {
        // 9999 is not on the server; 1157 is. The refresh succeeds with 1157's meetings.
        $client = new FixtureApiClient();
        $result = $this->refreshOnce($client, $this->query([1157, 9999]));

        $this->assertSame([21480, 21479], $this->ids($result));
        $this->assertSame([9999], $result->diagnostics()['unknown_services']);
        $this->assertSame([9999], $result->delta()->status()['diag']['unknown_services']);
        $this->assertSame([9999], $result->delta()->list()['unknown_services']);
        $this->assertSame([1155], $result->diagnostics()['query_bodies'], 'only the known body is queried');
        $this->assertNotSame([], $this->cache->keys('bodies_'), 'the valid tree is cached');

        // A known-only query reports none.
        $this->assertSame([], $this->refreshOnce(null, $this->query([1155]))->diagnostics()['unknown_services']);
    }

    public function test_only_unknown_services_give_an_empty_success(): void
    {
        $client = new FixtureApiClient();
        $result = $this->refreshOnce($client, $this->query([9999, 9998]));

        $this->assertSame([], $result->meetings());
        $this->assertFalse($result->aggregator());
        $this->assertSame([9998, 9999], $result->diagnostics()['unknown_services']);
        $this->assertSame(['GetServerInfo', 'GetServiceBodies'], array_column($client->calls(), 'switcher'), 'no change-log or search call');
        $this->assertSame([], $result->delta()->list()['meetings'], 'an empty list, kept as last good');
        $this->assertSame([], $result->delta()->watermarks());
        $this->assertFalse($result->delta()->touchesServer());
    }

    public function test_cached_tree_without_a_configured_body_is_fetched_again(): void
    {
        // Yesterday's cached tree has only the zone; 1155 was added since.
        $this->cache->set(Refresher::bodiesKey($this->query()->rootKey()), [['id' => '1', 'parent_id' => '0', 'type' => 'ZF', 'name' => 'Zone']], 3600);
        $client = new FixtureApiClient();
        $result = $this->refreshOnce($client);

        $this->assertCount(1, $client->callsTo('GetServiceBodies'));
        $this->assertSame([21480, 21479, 21430], $this->ids($result));
        $this->assertSame(Fixtures::load('live/service-bodies.json'), $this->cache->get(Refresher::bodiesKey($this->query()->rootKey())));
    }

    public function test_errors_from_the_client_become_refresh_failed(): void
    {
        // Not only ApiException: an \Error or a TypeError at any call, including the window GetChanges whose
        // rows are parsed next (call 4), is one RefreshFailed with the cause kept.
        foreach ([\Error::class, \TypeError::class] as $class) {
            for ($n = 1; $n <= 6; $n++) {
                $this->cache = new ArrayCache($this->clock);
                $client = (new FixtureApiClient())->onCall(static function (int $call) use ($n, $class): void {
                    if ($call === $n) {
                        throw new $class('boom at ' . $call);
                    }
                });
                try {
                    $this->refreshOnce($client);
                    $this->fail($class . ' at call ' . $n . ': expected RefreshFailed');
                } catch (RefreshFailed $e) {
                    $this->assertSame(RefreshFailed::REASON_ERROR, $e->reason());
                    $this->assertInstanceOf($class, $e->getPrevious());
                    $this->assertStringContainsString((new \ReflectionClass($class))->getShortName() . ': boom at ' . $n, $e->getMessage());
                }
            }
        }
    }

    public function test_no_search_call_without_candidates(): void
    {
        $client = (new FixtureApiClient())->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');
        $result = $this->refreshOnce($client);

        $this->assertSame([], $result->meetings());
        $search = $client->callsTo('GetSearchResults');
        $this->assertCount(1, $search, 'only the ID-only watermark call');
        $this->assertArrayNotHasKey('meeting_ids[]', $search[0]['params']);
        $this->assertSame(0, $result->diagnostics()['candidates']);
    }

    public function test_search_chunks_of_100(): void
    {
        $template = null;
        foreach (Fixtures::load('live/changes-window-1155.json') as $row) {
            if ($row['change_type'] === 'comdef_change_type_new') {
                $template = $row;
                break;
            }
        }
        $this->assertNotNull($template);
        $rows = [];
        for ($i = 1; $i <= 150; $i++) {
            $rows[] = ['change_id' => (string) (90000 + $i), 'meeting_id' => (string) (30000 + $i)] + $template;
        }
        $client = (new FixtureApiClient())->route('GetChanges', ['service_body_id' => 1155], $rows);
        $this->refreshOnce($client, null, $this->stateWith([self::D_MINUS_1 => 21417]));

        $chunks = array_values(array_filter($client->callsTo('GetSearchResults'), static fn (array $c): bool => isset($c['params']['meeting_ids[]'])));
        $this->assertSame([100, 50], array_map(static fn (array $c): int => count($c['params']['meeting_ids[]']), $chunks));
    }

    public function test_lookup_cache_by_change_id(): void
    {
        $first = $this->emptyBootstrapClient();
        $result = $this->refreshOnce($first);
        $this->assertSame([21429, 21430, 21431, 21479, 21480], $this->lookupIds($first));
        $this->assertSame(5, $result->diagnostics()['lookups']);
        $keys = $this->cache->keys('rp_');
        $this->assertCount(5, $keys);
        foreach ($keys as $key) {
            $this->assertMatchesRegularExpression('/^rp_[0-9a-f]{12}_\d+$/', $key);
        }
        // Cached until the meeting leaves the window: event date + (max days + 1) days, at least an hour.
        foreach ($keys as $key) {
            $this->assertGreaterThanOrEqual(Refresher::LOOKUP_MIN_TTL, $this->cache->ttl($key));
            $this->assertLessThanOrEqual(31 * 86400, $this->cache->ttl($key));
        }

        $second = $this->emptyBootstrapClient();
        $again = $this->refreshOnce($second);
        $this->assertSame([], $this->lookupIds($second), 'second refresh: 0 lookups');
        $this->assertSame(5, $again->diagnostics()['lookups_cached']);
        $this->assertSame($this->ids($result), $this->ids($again));

        // A different dormancy period changes the verdict, so it has its own cache entries.
        $third = $this->emptyBootstrapClient();
        $this->refreshOnce($third, $this->query([1155], true, 30, 6));
        $this->assertCount(5, $this->lookupIds($third));
    }

    public function test_info_and_bodies_cached_for_a_day(): void
    {
        $client = new FixtureApiClient();
        $this->refreshOnce($client);
        $this->refreshOnce($client, null, $this->stateWith([self::D_MINUS_1 => 21417]));
        $this->assertCount(1, $client->callsTo('GetServerInfo'));
        $this->assertCount(1, $client->callsTo('GetServiceBodies'));

        // A day later D - 1 is 2026-10-15; the state has that entry, so only the two daily caches expire.
        $this->clock->advance(Refresher::INFO_TTL);
        $this->refreshOnce($client, null, $this->stateWith([self::D_MINUS_1 => 21417, '2026-10-15' => 21417]));
        $this->assertCount(1, $this->bootstrapCalls($client), 'only the first refresh, which had no state');
        $this->assertCount(2, $client->callsTo('GetServerInfo'));
        $this->assertCount(2, $client->callsTo('GetServiceBodies'));
    }

    public function test_multiple_query_bodies_merged_by_change_id(): void
    {
        $live = Fixtures::load('live/changes-window-1155.json');
        // Region 2001's response repeats five of 1155's records (same change_ids) and adds one of its own.
        $extra = ['change_id' => '99999', 'meeting_id' => '21001', 'change_type' => 'comdef_change_type_delete'] + $live[0];
        $other = array_merge(array_slice($live, 0, 5), [$extra]);

        $client = (new FixtureApiClient())
            ->route('GetServiceBodies', [], 'derived/bodies-two-regions.json')
            ->route('GetChanges', ['service_body_id' => 2001], $other)
            ->route('GetSearchResults', ['services[]' => [1155, 2001]], 'live/ids-1155-all.json');
        $result = $this->refreshOnce($client, $this->query([1155, 2002]));

        $window = array_values(array_filter($client->callsTo('GetChanges'), static fn (array $c): bool => isset($c['params']['service_body_id'])));
        $this->assertSame([1155, 2001], array_map(static fn (array $c): int => $c['params']['service_body_id'], $window));
        $this->assertSame([1155, 2001], $result->diagnostics()['query_bodies']);
        $this->assertSame(count($live) + 1, $result->diagnostics()['records'], 'duplicates merged by change_id');
        $this->assertSame(5, $result->diagnostics()['events']);
        $this->assertSame([21480, 21479, 21430], $this->ids($result));
        $this->assertSame([1155, 2001], $client->callsTo('GetSearchResults')[0]['params']['services[]']);
    }

    public function test_watermark_today_from_search_and_records(): void
    {
        // The search sees less than the window records: the records' max (21480) is today's entry.
        $low = (new FixtureApiClient())->route('GetSearchResults', ['services[]' => [1155]], [['id_bigint' => '21000']]);
        $this->assertSame(21480, $this->refreshOnce($low)->delta()->watermarks()[self::TODAY]);

        // The search sees a newer, unpublished meeting: its ID is today's entry.
        $ids = Fixtures::load('live/ids-1155-all.json');
        $ids[] = ['id_bigint' => '21490'];
        $high = (new FixtureApiClient())->route('GetSearchResults', ['services[]' => [1155]], $ids);
        $this->assertSame(21490, $this->refreshOnce($high)->delta()->watermarks()[self::TODAY]);

        // An empty window: the search alone.
        $quiet = (new FixtureApiClient())->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');
        $this->assertSame(21480, $this->refreshOnce($quiet)->delta()->watermarks()[self::TODAY]);
    }

    public function test_eni_reads_normalised_view(): void
    {
        // A dip at D - 1 (21417 after 21430 the day before) reads as 21430 in the normalised view: earliest new ID
        // 21431, so 21429 and 21430 (created published below it) get the restore lookup, and no bootstrap runs.
        $client = new FixtureApiClient();
        $result = $this->refreshOnce($client, null, $this->stateWith(['2026-10-13' => 21430, self::D_MINUS_1 => 21417]));

        $this->assertSame(21431, $result->diagnostics()['earliest_new_id']);
        $this->assertSame([], $this->bootstrapCalls($client));
        $this->assertSame([21429, 21430], $this->lookupIds($client));
        $this->assertSame([21480, 21479, 21430], $this->ids($result));
    }

    public function test_rejects_empty_root_or_services(): void
    {
        foreach ([$this->query([1155], true, 30, 12, ''), $this->query([])] as $q) {
            $client = new FixtureApiClient();
            try {
                $this->refreshOnce($client, $q);
                $this->fail('expected RefreshFailed');
            } catch (RefreshFailed $e) {
                $this->assertTrue($e->isConfig());
            }
            $this->assertSame(0, $client->callCount());
        }
    }

    public function test_budget_stops_then_resumes(): void
    {
        // Every call takes 6 s; the budget is 20 s, so four calls fit per refresh (checks at 0, 6, 12, 18 s).
        $client = $this->emptyBootstrapClient()->onCall(function (): void {
            $this->clock->advance(6);
        });
        $refresher = $this->refresher($client, 20);

        $attempts = 0;
        $perAttempt = [];
        $result = null;
        while ($result === null && $attempts < 10) {
            $attempts++;
            $before = $client->callCount();
            try {
                $result = $refresher->refresh($this->query(), []);
            } catch (RefreshFailed $e) {
                $this->assertTrue($e->isBudget(), $e->getMessage());
            }
            $perAttempt[] = $client->callCount() - $before;
        }

        $this->assertNotNull($result);
        $this->assertSame([4, 4, 4, 4], $perAttempt);
        // Server info, bodies, the bootstrap and each lookup ran once; later refreshes resumed from the cache.
        $this->assertCount(1, $client->callsTo('GetServerInfo'));
        $this->assertCount(1, $client->callsTo('GetServiceBodies'));
        $this->assertCount(1, $this->bootstrapCalls($client));
        $this->assertSame([21429, 21430, 21431, 21479, 21480], $this->lookupIds($client));
        $this->assertSame([21480, 21479, 21430], $this->ids($result));
        $this->assertSame(1, $result->diagnostics()['lookups']);
        $this->assertSame(4, $result->diagnostics()['lookups_cached']);
    }
}
