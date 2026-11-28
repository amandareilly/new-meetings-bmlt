<?php
/**
 * Wp\Services wiring, and one list end to end on the real adapters: refresh, list transient, state option,
 * then an outage that sets the per-server failure transient and serves the last good list from the option.
 */

use NewMeetings\Core\ListResult;
use NewMeetings\Core\ListService;
use NewMeetings\Core\Query;
use NewMeetings\Options;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Wp\OptionStateStore;
use NewMeetings\Wp\Services;
use NewMeetings\Wp\TransientCache;

class ServicesTest extends WP_UnitTestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    private FixedClock $clock;
    private string $log = '';
    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
        Fixtures::liveOrSkip($this, '_meta.json');
        $this->clock = FixedClock::atCapture();
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nm-log');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    public function tear_down(): void
    {
        ini_set('error_log', $this->previousLog);
        @unlink($this->log);
        Services::reset();
        parent::tear_down();
    }

    /**
     * A new request: fresh services on the given client, the frozen clock.
     */
    private function request(FixtureApiClient $client): ListService
    {
        Services::reset();
        Services::useClock($this->clock);
        Services::useApiClient($client);

        return Services::listService();
    }

    private function query(): Query
    {
        return new Query(self::ROOT, [1155], true, 30, 12);
    }

    public function test_memoised_until_reset(): void
    {
        $a = Services::listService();
        $this->assertSame($a, Services::listService());
        $this->assertSame(Services::api(), Services::api());
        $this->assertSame(Services::cache(), Services::cache());

        Services::reset();
        $this->assertNotSame($a, Services::listService());
    }

    public function test_reads_cache_minutes_and_generation(): void
    {
        update_option(Options::OPTION, ['cache_minutes' => 15, 'cache_generation' => 3]);
        $client = new FixtureApiClient();
        $this->assertSame(ListResult::FRESH, $this->request($client)->get($this->query())->status());

        $name = TransientCache::PREFIX . ListService::listKey($this->query(), 3);
        $this->assertNotFalse(get_transient($name), 'the list transient carries generation 3');
        $this->assertEqualsWithDelta(time() + 15 * 60, (int) get_option('_transient_timeout_' . $name), 2);
    }

    public function test_refresh_then_outage_serves_last_good(): void
    {
        $q = $this->query();
        $ok = $this->request(new FixtureApiClient())->get($q);
        $this->assertSame(ListResult::FRESH, $ok->status());
        $this->assertSame([21480, 21479, 21430], $ok->ids());

        $state = (new OptionStateStore())->readFromDb();
        $this->assertSame([21480, 21479, 21430], array_column($state['lists'][$q->key()]['meetings'], 'id'));

        // The next request in the same hour reads the list transient: no call.
        $cached = new FixtureApiClient();
        $this->assertSame(ListResult::CACHED, $this->request($cached)->get($q)->status());
        $this->assertSame(0, $cached->callCount());

        // The list transient expires, and the server is down.
        delete_transient(TransientCache::PREFIX . ListService::listKey($q, 1));
        $down = (new FixtureApiClient())->failAll();
        $stale = $this->request($down)->get($q);
        $this->assertSame(ListResult::STALE, $stale->status());
        $this->assertSame([21480, 21479, 21430], $stale->ids(), 'the last good list, from new_meetings_state');
        $this->assertSame(1, $down->callCount());
        $fail = TransientCache::PREFIX . ListService::failKey($q);
        $this->assertNotFalse(get_transient($fail));
        $this->assertEqualsWithDelta(time() + ListService::FAIL_TTL, (int) get_option('_transient_timeout_' . $fail), 2);
        $this->assertStringContainsString('Simulated outage', (new OptionStateStore())->readFromDb()['status'][$q->key()]['last_error']);
        $logged = (string) file_get_contents($this->log);
        $this->assertStringContainsString('[new-meetings-bmlt] Refresh failed: Simulated outage', $logged, 'logged via error_log');
        $this->assertStringContainsString('"key":"' . $q->key() . '"', $logged);

        // While the flag exists, another query on the same server makes no call and has no last good list.
        $blocked = new FixtureApiClient();
        $other = $this->request($blocked)->get(new Query(self::ROOT, [1157], true, 30, 12));
        $this->assertSame(ListResult::EMPTY_AFTER_FAILURE, $other->status());
        $this->assertSame(0, $blocked->callCount());
    }
}
