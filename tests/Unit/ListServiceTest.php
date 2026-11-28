<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\BmltApi;
use NewMeetings\Core\ListResult;
use NewMeetings\Core\ListService;
use NewMeetings\Core\Query;
use NewMeetings\Core\Refresher;
use NewMeetings\Core\StateMerger;
use NewMeetings\Tests\Fakes\ArrayCache;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\MemoryLock;
use NewMeetings\Tests\Fakes\MemoryStateStore;
use NewMeetings\Tests\Fakes\NullLogger;
use PHPUnit\Framework\TestCase;

/**
 * Core\ListService: memo, list cache, failure flag, lock, last good list (build plan §2.4 L1 to L8).
 *
 * Each service() call is a new request: a new instance, so an empty memo. The cache, lock and state are shared.
 */
class ListServiceTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';
    private const TTL = 3600;
    private const GOLDEN_IDS = [21480, 21479, 21430];

    private FixedClock $clock;
    private ArrayCache $cache;
    private MemoryLock $lock;
    private MemoryStateStore $store;
    private NullLogger $log;
    private FixtureApiClient $client;

    protected function setUp(): void
    {
        Fixtures::liveOrSkip($this, '_meta.json');
        $this->clock = FixedClock::atCapture();
        $this->cache = new ArrayCache($this->clock);
        $this->lock = new MemoryLock($this->clock);
        $this->store = new MemoryStateStore();
        $this->log = new NullLogger();
        $this->client = new FixtureApiClient();
    }

    private function service(?FixtureApiClient $client = null, int $budget = Refresher::DEFAULT_BUDGET, int $generation = 1): ListService
    {
        $refresher = new Refresher(new BmltApi($client ?? $this->client), $this->cache, $this->clock, $budget);

        return new ListService($refresher, $this->cache, $this->lock, $this->store, $this->clock, $this->log, self::TTL, $generation);
    }

    /**
     * @param array<int, int> $services
     */
    private function query(array $services = [1155], int $days = 30, string $root = self::ROOT): Query
    {
        return new Query($root, $services, true, $days, 12);
    }

    /**
     * One successful refresh, then a view after the list transient expired, with the server down.
     */
    private function primeThenOutage(): FixtureApiClient
    {
        $this->assertSame(ListResult::FRESH, $this->service()->get($this->query())->status());
        $this->clock->advance(self::TTL + 1);
        $down = (new FixtureApiClient())->failAll();

        return $down;
    }

    public function test_cache_hit_no_calls(): void
    {
        $first = $this->service()->get($this->query());
        $this->assertSame(ListResult::FRESH, $first->status());
        $this->assertSame(self::GOLDEN_IDS, $first->ids());
        $calls = $this->client->callCount();

        $second = $this->service()->get($this->query());
        $this->assertSame(ListResult::CACHED, $second->status());
        $this->assertSame(self::GOLDEN_IDS, $second->ids());
        $this->assertSame($first->computedAt(), $second->computedAt());
        $this->assertSame($calls, $this->client->callCount(), 'a cache hit makes no call');
        $this->assertSame(self::TTL, $this->cache->ttl(ListService::listKey($this->query(), 1)));
    }

    public function test_generation_is_part_of_the_list_key(): void
    {
        $this->service()->get($this->query());
        $calls = $this->client->callCount();

        // Refresh now bumps the generation (Delta N14): every list key changes, so the next view recomputes.
        $this->assertSame(ListResult::FRESH, $this->service(null, Refresher::DEFAULT_BUDGET, 2)->get($this->query())->status());
        $this->assertGreaterThan($calls, $this->client->callCount());
    }

    public function test_success_saves_state(): void
    {
        $this->service()->get($this->query());
        $state = $this->store->read();
        $key = $this->query()->key();

        $this->assertSame(['2026-10-14' => 21417, '2026-11-14' => 21480], $state['servers'][self::ROOT]['watermarks']);
        $this->assertSame(30, $state['servers'][self::ROOT]['max_days']);
        $this->assertSame(self::GOLDEN_IDS, array_column($state['lists'][$key]['meetings'], 'id'));
        $this->assertSame(3, $state['status'][$key]['found']);
        $this->assertSame(1, $this->store->writes);
        $lock = ListService::lockKey($this->query());
        $this->assertSame('lock_' . $key, $lock);
        $this->assertSame(['acquire ' . $lock . ' 60', 'release ' . $lock], $this->lock->log);
    }

    public function test_failure_sets_flag_serves_last_good(): void
    {
        $down = $this->primeThenOutage();
        $result = $this->service($down)->get($this->query());

        $this->assertSame(ListResult::STALE, $result->status());
        $this->assertSame(self::GOLDEN_IDS, $result->ids());
        $this->assertStringContainsString('Simulated outage', $result->error());
        $this->assertSame(1, $down->callCount(), 'stops at the first failed call');
        $flag = 'fail_' . $this->query()->rootKey();
        $this->assertSame([$flag], $this->cache->keys('fail_'));
        $this->assertSame(ListService::FAIL_TTL, $this->cache->ttl($flag));
        $this->assertCount(1, $this->log->errors);
        $this->assertStringContainsString('Refresh failed', $this->log->errors[0]['message']);
        $this->assertFalse($this->lock->isHeld(ListService::lockKey($this->query())), 'lock released after a failure');
    }

    public function test_flag_blocks_calls_until_expiry(): void
    {
        $down = $this->primeThenOutage();
        $this->service($down)->get($this->query());

        // Within 10 minutes: no call, for this query and for another one on the same server (Delta N15).
        $this->clock->advance(ListService::FAIL_TTL - 1);
        $blocked = $this->service($down)->get($this->query());
        $this->assertSame(ListResult::STALE, $blocked->status());
        $this->assertSame('', $blocked->error());
        $other = $this->service($down)->get($this->query([1157], 7));
        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $other->status());
        $this->assertSame(1, $down->callCount());
        $this->assertCount(1, $this->log->errors);

        // A different server is not blocked.
        $elsewhere = $this->service($down)->get($this->query([1155], 30, 'https://other.example.org/main_server'));
        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $elsewhere->status());
        $this->assertSame(2, $down->callCount());

        // After the flag expires, the next view calls the server again.
        $this->clock->advance(2);
        $up = new FixtureApiClient();
        $this->assertSame(ListResult::FRESH, $this->service($up)->get($this->query())->status());
        $this->assertGreaterThan(0, $up->callCount());
        $this->assertSame([], $this->cache->keys('fail_' . $this->query()->rootKey()));
    }

    public function test_empty_bodies_keep_last_good(): void
    {
        $key = $this->query()->key();
        $this->service()->get($this->query());
        $before = $this->store->read();
        // The list and the daily bodies cache expire; the next GetServiceBodies answers [].
        $this->clock->advance(self::TTL + 1);
        $this->cache->delete(Refresher::bodiesKey($this->query()->rootKey()));

        $empty = (new FixtureApiClient())->route('GetServiceBodies', [], []);
        $result = $this->service($empty)->get($this->query());

        $this->assertSame(ListResult::STALE, $result->status(), 'not a fresh empty list');
        $this->assertSame(self::GOLDEN_IDS, $result->ids());
        $this->assertSame($before['lists'], $this->store->read()['lists'], 'last good list kept');
        $this->assertNotSame([], $this->cache->keys('fail_'));
    }

    public function test_unknown_service_is_cached_without_failure_flag(): void
    {
        $q = $this->query([1157, 9999]);
        $first = $this->service()->get($q);
        $this->assertSame(ListResult::FRESH, $first->status());
        $this->assertSame([21480, 21479], $first->ids());
        $this->assertSame([9999], $first->unknownServices());
        $this->assertSame([], $this->cache->keys('fail_'), 'no failure transient');
        $this->assertSame([], $this->log->errors);
        $this->assertSame([9999], $this->store->read()['status'][$q->key()]['diag']['unknown_services']);

        // Cached like any list, with the unknown IDs.
        $calls = $this->client->callCount();
        $cached = $this->service()->get($q);
        $this->assertSame(ListResult::CACHED, $cached->status());
        $this->assertSame([9999], $cached->unknownServices());
        $this->assertSame($calls, $this->client->callCount());

        // Another query on the server isn't blocked.
        $this->assertSame(ListResult::FRESH, $this->service()->get($this->query([1155]))->status());

        // The last good list carries them too.
        $this->clock->advance(self::TTL + 1);
        $stale = $this->service((new FixtureApiClient())->failAll())->get($q);
        $this->assertSame(ListResult::STALE, $stale->status());
        $this->assertSame([9999], $stale->unknownServices());
    }

    public function test_no_last_good_returns_empty(): void
    {
        $result = $this->service((new FixtureApiClient())->failAll())->get($this->query());

        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $result->status());
        $this->assertSame([], $result->meetings());
        $this->assertCount(1, $this->log->errors);
    }

    public function test_failure_leaves_watermark_and_last_good(): void
    {
        $this->service()->get($this->query());
        $before = $this->store->read();
        $key = $this->query()->key();

        // A later refresh fails at its last call (the meeting_ids search), after the window and ID calls succeeded.
        $this->clock->advance(86400);
        $state = $before;
        $state['servers'][self::ROOT]['watermarks']['2026-10-15'] = 21417;   // so the next day needs no bootstrap
        ksort($state['servers'][self::ROOT]['watermarks']);
        $this->store = new MemoryStateStore($state);
        $failing = new FixtureApiClient();
        $failing->onCall(function (int $n, string $switcher, array $params) use ($failing): void {
            if (isset($params['meeting_ids[]'])) {
                $failing->failAll();
            }
        });
        $result = $this->service($failing)->get($this->query());
        $this->assertSame(ListResult::STALE, $result->status());

        $after = $this->store->read();
        $this->assertSame($state['servers'], $after['servers'], 'watermark untouched');
        $this->assertSame($before['lists'], $after['lists'], 'last good list untouched');
        $this->assertSame($before['status'][$key]['last_refresh'], $after['status'][$key]['last_refresh']);
        $this->assertSame($before['status'][$key]['found'], $after['status'][$key]['found']);
        $this->assertSame($this->clock->now(), $after['status'][$key]['last_error_at']);
        $this->assertStringContainsString('Simulated outage', $after['status'][$key]['last_error']);
    }

    public function test_lock_held_serves_last_good(): void
    {
        $this->service()->get($this->query());
        $this->clock->advance(self::TTL + 1);
        $this->lock->acquire(ListService::lockKey($this->query()), 60);
        $calls = $this->client->callCount();

        $result = $this->service()->get($this->query());
        $this->assertSame(ListResult::LOCKED, $result->status());
        $this->assertSame(self::GOLDEN_IDS, $result->ids());
        $this->assertSame($calls, $this->client->callCount());

        // Without a last good list the locked view is empty.
        $empty = $this->query([1157]);
        $this->lock->acquire(ListService::lockKey($empty), 60);
        $this->assertSame([], $this->service()->get($empty)->meetings());

        // The lock expires after 60 s even if its holder died.
        $this->clock->advance(61);
        $this->assertSame(ListResult::FRESH, $this->service()->get($this->query())->status());
    }

    public function test_force_bypasses_flag(): void
    {
        $down = $this->primeThenOutage();
        $this->service($down)->get($this->query());
        $this->assertNotSame([], $this->cache->keys('fail_'));

        $up = new FixtureApiClient();
        $result = $this->service($up)->get($this->query(), true);
        $this->assertSame(ListResult::FRESH, $result->status());
        $this->assertGreaterThan(0, $up->callCount());
        $this->assertSame([], $this->cache->keys('fail_'), 'success clears the flag');

        // force also skips a valid list transient.
        $calls = $up->callCount();
        $this->assertSame(ListResult::FRESH, $this->service($up)->get($this->query(), true)->status());
        $this->assertGreaterThan($calls, $up->callCount());
    }

    public function test_memo_one_refresh_per_request(): void
    {
        $service = $this->service();
        $a = $service->get($this->query());
        $calls = $this->client->callCount();
        $this->cache->delete(ListService::listKey($this->query(), 1));
        $b = $service->get($this->query());

        $this->assertSame($a, $b);
        $this->assertSame($calls, $this->client->callCount());
        $this->assertSame(1, $this->store->writes);
    }

    public function test_budget_failure_sets_no_flag(): void
    {
        $slow = (new FixtureApiClient())->onCall(function (): void {
            $this->clock->advance(30);
        });
        $result = $this->service($slow, 20)->get($this->query());

        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $result->status());
        $this->assertSame([], $this->cache->keys('fail_'), 'the server is fine: no failure flag');
        $this->assertSame(['info_' . $this->query()->rootKey()], $this->cache->keys('info_'), 'what was fetched stays cached');
        $this->assertStringContainsString('budget', $result->error());
        $this->assertCount(1, $this->log->errors);
        $this->assertSame('budget', $this->log->errors[0]['context']['reason']);
    }

    public function test_unconfigured_makes_no_calls(): void
    {
        $this->assertSame(ListResult::UNCONFIGURED, $this->service()->get($this->query([], 30))->status());
        $this->assertSame(ListResult::UNCONFIGURED, $this->service()->get($this->query([1155], 30, ''))->status());
        $this->assertSame(0, $this->client->callCount());
        $this->assertSame([], $this->log->errors);
    }

    public function test_aggregator_cached_as_aggregator(): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', [], 'derived/server-info-aggregator.json');
        $this->assertSame(ListResult::AGGREGATOR, $this->service($client)->get($this->query())->status());

        $again = $this->service($client)->get($this->query());
        $this->assertSame(ListResult::AGGREGATOR, $again->status());
        $this->assertSame([], $again->meetings());
        $this->assertSame(1, $client->callCount());
        $this->assertArrayNotHasKey($this->query()->key(), $this->store->read()['lists'] ?? []);
        $this->assertSame([], $this->store->read()['servers'] ?? []);
    }

    public function test_store_read_error_is_a_failed_refresh(): void
    {
        $this->store->readError = new \TypeError('state is not an array');
        $result = $this->service()->get($this->query());

        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $result->status());
        $this->assertStringContainsString('TypeError: state is not an array', $result->error());
        $this->assertSame(0, $this->client->callCount(), 'nothing called before the state was read');
        $this->assertCount(1, $this->log->errors);
        $this->assertFalse($this->lock->isHeld(ListService::lockKey($this->query())));
    }

    public function test_store_errors_never_escape(): void
    {
        // A successful refresh whose state write throws an \Error: the list is still served.
        $this->store->writeError = new \Error('disk full');
        $this->assertSame(ListResult::FRESH, $this->service()->get($this->query())->status());
        $this->assertStringContainsString('disk full', $this->log->errors[0]['message']);

        // A failed refresh whose failure write and last good read both throw: an empty result, logged.
        $this->clock->advance(self::TTL + 1);
        $this->store->readError = null;
        $down = (new FixtureApiClient())->onCall(static function (): void {
            throw new \Error('client crashed');
        });
        $this->store = new MemoryStateStore();
        $this->store->writeError = new \TypeError('bad write');
        $result = $this->service($down)->get(new Query(self::ROOT, [1157], true, 30, 12));
        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $result->status());
        $this->assertStringContainsString('Error: client crashed', $result->error());

        $this->store->readError = new \Error('bad read');
        $this->clock->advance(ListService::FAIL_TTL + 1);
        $again = $this->service($down)->get(new Query(self::ROOT, [1157], true, 30, 12));
        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $again->status());
    }

    public function test_list_over_byte_budget_is_logged(): void
    {
        // Search rows padded so the list alone is over 256 KB.
        $rows = Fixtures::load('live/search-candidates.json');
        foreach ($rows as $i => $row) {
            $rows[$i]['comments'] = str_repeat('x', 100000);
        }
        $client = (new FixtureApiClient())->route('GetSearchResults', ['meeting_ids[]' => [21429, 21430, 21431, 21479, 21480]], $rows);
        $result = $this->service($client)->get($this->query());

        $this->assertSame(ListResult::FRESH, $result->status(), 'still served from this refresh');
        $key = $this->query()->key();
        $state = $this->store->read();
        $this->assertArrayNotHasKey($key, $state['lists']);
        $this->assertSame('byte_budget', $state['status'][$key]['diag']['evicted']['reason']);
        $this->assertCount(1, $this->log->errors);
        $this->assertStringContainsString('byte budget', $this->log->errors[0]['message']);
        $this->assertGreaterThan(StateMerger::STATE_BYTE_BUDGET, $this->log->errors[0]['context']['bytes']);
    }

    public function test_state_write_failure_still_serves_list(): void
    {
        $this->store->failWrites = true;
        $result = $this->service()->get($this->query());

        $this->assertSame(ListResult::FRESH, $result->status());
        $this->assertSame(self::GOLDEN_IDS, $result->ids());
        $this->assertCount(1, $this->log->errors);
        $this->assertStringContainsString('new_meetings_state', $this->log->errors[0]['message']);
    }
}
