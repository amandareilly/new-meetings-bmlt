<?php

namespace NewMeetings\Wp;

/**
 * Deletes everything the plugin stored (spec §Stored state; build plan §3.3): the two options and every
 * new_meetings_ transient, on each site of a multisite network. Transients held in an external object
 * cache can't be listed; they expire on their own.
 *
 * The prefixes go through $wpdb->esc_like(), because "_" is a LIKE wildcard: an unescaped new_meetings_%
 * also matches newXmeetingsXstate.
 */
class Uninstaller
{
    /** option_name prefixes: our options, and the transient value and timeout rows. */
    public const PREFIXES = ['new_meetings_', '_transient_new_meetings_', '_transient_timeout_new_meetings_'];

    public static function run(): void
    {
        if (!is_multisite()) {
            self::deleteSite();

            return;
        }
        foreach (get_sites(['fields' => 'ids', 'number' => 0]) as $siteId) {
            switch_to_blog((int) $siteId);
            try {
                self::deleteSite();
            } finally {
                restore_current_blog();
            }
        }
    }

    /**
     * Delete this site's rows and drop them from the object cache.
     */
    public static function deleteSite(): void
    {
        global $wpdb;

        $where = [];
        $args = [];
        foreach (self::PREFIXES as $prefix) {
            $where[] = 'option_name LIKE %s';
            $args[] = $wpdb->esc_like($prefix) . '%';
        }
        $condition = implode(' OR ', $where);

        $names = $wpdb->get_col($wpdb->prepare("SELECT option_name FROM {$wpdb->options} WHERE {$condition}", $args));
        $wpdb->query($wpdb->prepare("DELETE FROM {$wpdb->options} WHERE {$condition}", $args));

        foreach ($names as $name) {
            wp_cache_delete((string) $name, 'options');
        }
        wp_cache_delete('alloptions', 'options');
        wp_cache_delete('notoptions', 'options');
    }
}
