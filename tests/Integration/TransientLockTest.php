<?php
/**
 * Wp\TransientLock and Wp\TransientCache: the new_meetings_ prefix, the 60 s lock and its expiry.
 * The lock is not atomic by owner decision (Q10, Delta N2); OverlapTest shows a double refresh merges.
 */

use NewMeetings\Core\ListService;
use NewMeetings\Wp\Services;
use NewMeetings\Wp\TransientCache;
use NewMeetings\Wp\TransientLock;

class TransientLockTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
    }

    /**
     * Make a stored transient look expired, as if its TTL had passed.
     */
    private function expire(string $transient): void
    {
        update_option('_transient_timeout_' . $transient, time() - 1, false);
        wp_cache_delete('_transient_timeout_' . $transient, 'options');
        wp_cache_delete('_transient_' . $transient, 'options');
        wp_cache_delete('alloptions', 'options');
    }

    public function test_second_acquire_fails_while_held(): void
    {
        $lock = new TransientLock();
        $this->assertTrue($lock->acquire('lock_abc', ListService::LOCK_TTL));
        $this->assertNotFalse(get_transient('new_meetings_lock_abc'), 'stored as new_meetings_lock_{key}');
        $this->assertEqualsWithDelta(time() + 60, (int) get_option('_transient_timeout_new_meetings_lock_abc'), 2);

        $this->assertFalse($lock->acquire('lock_abc', ListService::LOCK_TTL), 'held');
        $this->assertFalse((new TransientLock())->acquire('lock_abc', ListService::LOCK_TTL), 'held for another request too');
        $this->assertTrue($lock->acquire('lock_other', ListService::LOCK_TTL), 'locks are per key');

        $lock->release('lock_abc');
        $this->assertFalse(get_transient('new_meetings_lock_abc'));
        $this->assertTrue($lock->acquire('lock_abc', ListService::LOCK_TTL), 'free again after release');
    }

    public function test_expired_lock_reacquired(): void
    {
        $lock = new TransientLock();
        $this->assertTrue($lock->acquire('lock_abc', ListService::LOCK_TTL));
        // The holder died without releasing; after 60 s the lock has expired.
        $this->expire('new_meetings_lock_abc');

        $this->assertTrue($lock->acquire('lock_abc', ListService::LOCK_TTL));
        $this->assertFalse($lock->acquire('lock_abc', ListService::LOCK_TTL));
    }

    public function test_release_only_frees_this_requests_lock(): void
    {
        $lock = new TransientLock();
        $this->assertTrue($lock->acquire('lock_abc', ListService::LOCK_TTL));
        // This refresh outlived its 60 s; another request took the lock.
        $this->expire('new_meetings_lock_abc');
        set_transient('new_meetings_lock_abc', 'someone-else', 60);

        $lock->release('lock_abc');
        $this->assertSame('someone-else', get_transient('new_meetings_lock_abc'), 'not ours any more: left alone');
    }

    public function test_held_locks_released_at_shutdown(): void
    {
        $lock = new TransientLock();
        $this->assertTrue($lock->acquire('lock_one', ListService::LOCK_TTL));
        $this->assertTrue($lock->acquire('lock_two', ListService::LOCK_TTL));
        $lock->release('lock_two');
        set_transient('new_meetings_lock_two', 'someone-else', 60);

        TransientLock::releaseHeld();   // what the shutdown function runs

        $this->assertFalse(get_transient('new_meetings_lock_one'));
        $this->assertSame('someone-else', get_transient('new_meetings_lock_two'));
    }

    /**
     * A fatal error during the refresh, in a separate PHP process with stub transient functions: the
     * shutdown function deletes the lock, unless another request has taken it since.
     */
    public function test_fatal_error_releases_lock(): void
    {
        foreach (['ours' => ['deleted new_meetings_lock_x', 'free'], 'taken' => ['held']] as $case => $expected) {
            $script = '$GLOBALS["t"] = [];'
                . ' function get_transient($n) { return $GLOBALS["t"][$n] ?? false; }'
                . ' function set_transient($n, $v, $e) { $GLOBALS["t"][$n] = $v; return true; }'
                . ' function delete_transient($n) { unset($GLOBALS["t"][$n]); echo "deleted $n\n"; return true; }'
                . ' require ' . var_export(dirname(__DIR__, 2) . '/src/autoload.php', true) . ';'
                . ' (new NewMeetings\\Wp\\TransientLock())->acquire("lock_x", 60);'
                . ($case === 'taken' ? ' $GLOBALS["t"]["new_meetings_lock_x"] = "other";' : '')
                . ' register_shutdown_function(function () { echo isset($GLOBALS["t"]["new_meetings_lock_x"]) ? "held" : "free", "\n"; });'
                . ' nm_undefined_function();';
            $output = [];
            exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=stderr -r ' . escapeshellarg($script) . ' 2>/dev/null', $output, $code);

            $this->assertSame($expected, $output, $case);
            $this->assertSame(255, $code, $case . ': the fatal error happened');
        }
    }

    public function test_cache_prefix_ttl_and_miss(): void
    {
        $cache = new TransientCache();
        $this->assertNull($cache->get('list_1_abc'), 'a miss is null, not false');

        $cache->set('list_1_abc', ['meetings' => [1, 2]], 3600);
        $this->assertSame(['meetings' => [1, 2]], $cache->get('list_1_abc'));
        $this->assertSame(['meetings' => [1, 2]], get_transient('new_meetings_list_1_abc'));
        $this->assertEqualsWithDelta(time() + 3600, (int) get_option('_transient_timeout_new_meetings_list_1_abc'), 2);

        $this->expire('new_meetings_list_1_abc');
        $this->assertNull($cache->get('list_1_abc'), 'expired');

        $cache->set('fail_x', ['at' => 1], 600);
        $cache->delete('fail_x');
        $this->assertNull($cache->get('fail_x'));
    }
}
