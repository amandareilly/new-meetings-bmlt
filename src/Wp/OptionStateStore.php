<?php

namespace NewMeetings\Wp;

use NewMeetings\Contracts\StateStore;
use NewMeetings\Core\StateMerger;
use RuntimeException;

/**
 * new_meetings_state as one non-autoloaded option (build plan §3.2, §3.4; Deltas N2, N3).
 *
 * mutate() is merge-on-write:
 *
 *  1. read the option straight from the database: get_option() would return this request's cached copy,
 *     which another request may have overwritten since (Delta N3);
 *  2. pass it to $fn, then normalise the result and apply the count caps and the 256 KB byte budget;
 *  3. wp_cache_delete() before writing (the option, alloptions, and a cached "not an option"): update_option() compares the new value with the cached old one
 *     and returns early when they match, which would drop a write the database does not have;
 *  4. update_option(..., false) (not autoloaded: it holds full meeting rows), then delete the cache again;
 *  5. if update_option() reports no write and the database holds something else, throw.
 *
 * There is no lock: two writers can still interleave between the re-read and the write (milliseconds), and
 * a lost watermark observation is made again by the next refresh.
 */
class OptionStateStore implements StateStore
{
    public const OPTION = 'new_meetings_state';

    public function read(): array
    {
        $value = get_option(self::OPTION, []);

        return is_array($value) ? $value : [];
    }

    public function mutate(callable $fn): array
    {
        $next = StateMerger::enforceCaps(StateMerger::normalise($fn($this->readFromDb())));

        self::forgetCached();
        $written = update_option(self::OPTION, $next, false);
        self::forgetCached();
        if (!$written && maybe_serialize($this->readFromDb()) !== maybe_serialize($next)) {
            // update_option() wrote nothing and the database holds something else: say so, rather than
            // let the caller believe its watermark and last good list were saved.
            throw new RuntimeException('Could not write ' . self::OPTION . ': update_option() changed nothing.');
        }

        return $next;
    }

    /**
     * Drop this request's cached copy, and a cached "option does not exist" from before another request
     * created it, so update_option() compares against the database.
     */
    private static function forgetCached(): void
    {
        wp_cache_delete(self::OPTION, 'options');
        // The row may be autoloaded if something other than this store created it; then the copy
        // update_option() compares against sits in alloptions.
        wp_cache_delete('alloptions', 'options');
        $missing = wp_cache_get('notoptions', 'options');
        if (is_array($missing) && isset($missing[self::OPTION])) {
            unset($missing[self::OPTION]);
            wp_cache_set('notoptions', $missing, 'options');
        }
    }

    /**
     * The stored value as the database has it now, or [] when there is none.
     *
     * @return array<string, mixed>
     */
    public function readFromDb(): array
    {
        global $wpdb;

        $raw = $wpdb->get_var(
            $wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::OPTION)
        );
        if (!is_string($raw)) {
            return [];
        }
        $value = maybe_unserialize($raw);

        return is_array($value) ? $value : [];
    }
}
