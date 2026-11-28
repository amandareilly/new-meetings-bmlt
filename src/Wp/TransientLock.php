<?php

namespace NewMeetings\Wp;

use NewMeetings\Contracts\Lock;
use Throwable;

/**
 * The single-refresh lock as a transient, new_meetings_{key} (ListService passes lock_{query key}), 60 s.
 *
 * Not atomic, by owner decision (Q10, Delta N2): acquire() is get_transient() then set_transient(), and
 * set_transient() is itself get-then-add_option(), so two requests can both take the lock. The cost is a
 * rare double refresh (duplicate HTTP calls) and no lost data, because every state write re-reads the
 * option and merges (OptionStateStore::mutate).
 *
 * Each acquire stores a random token. release() deletes the transient only while it still holds this
 * request's token, so a refresh that outlived its 60 s doesn't free a lock another request has since
 * taken. A shutdown function releases whatever this request still holds, so a fatal error in the refresh
 * doesn't leave the lock in place until it expires.
 */
class TransientLock implements Lock
{
    /** @var array<string, string> transient name => token, for every lock this request holds */
    private static array $held = [];

    private static bool $shutdownRegistered = false;

    public function acquire(string $key, int $ttl): bool
    {
        $name = TransientCache::PREFIX . $key;
        if (get_transient($name) !== false) {
            return false;
        }
        $token = bin2hex(random_bytes(8));
        // The result of set_transient() is not used: the lock is advisory, and a failed write only risks a
        // double refresh, which merges.
        set_transient($name, $token, max(1, $ttl));
        self::$held[$name] = $token;
        if (!self::$shutdownRegistered) {
            self::$shutdownRegistered = true;
            register_shutdown_function([self::class, 'releaseHeld']);
        }

        return true;
    }

    public function release(string $key): void
    {
        self::releaseName(TransientCache::PREFIX . $key);
    }

    /**
     * Release every lock this request still holds (the shutdown function; also callable directly).
     */
    public static function releaseHeld(): void
    {
        foreach (array_keys(self::$held) as $name) {
            try {
                self::releaseName($name);
            } catch (Throwable $e) {
                // At shutdown after a fatal error the database may be gone; the lock then just expires.
                unset(self::$held[$name]);
            }
        }
    }

    private static function releaseName(string $name): void
    {
        $token = self::$held[$name] ?? null;
        unset(self::$held[$name]);
        if ($token !== null && get_transient($name) === $token) {
            delete_transient($name);
        }
    }
}
