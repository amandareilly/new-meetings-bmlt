<?php
/**
 * Wp\Uninstaller and uninstall.php: delete only the new_meetings_ rows, escaping "_" in LIKE
 * (spec §Stored state), on every site of a network.
 */

use NewMeetings\Wp\Services;
use NewMeetings\Wp\Uninstaller;

class UninstallTest extends WP_UnitTestCase
{
    /** Rows an unescaped new_meetings_% or _transient_new_meetings_% pattern would also hit, or near misses. */
    private const DECOYS = ['newXmeetingsXstate', 'other_new_meetings_x', '_transient_newXmeetings_x', 'new-meetings-x'];

    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
    }

    private function plugin_dir(): string
    {
        return dirname(__DIR__, 2);
    }

    /**
     * Our rows (both options, a timed and an untimed transient) plus the decoys, on the current site.
     */
    private function seed(): void
    {
        update_option('new_meetings_options', ['root_server' => 'https://bmlt.wszf.org/main_server']);
        update_option('new_meetings_state', ['version' => 1], false);
        set_transient('new_meetings_list_1_3f9c0a1b2c3d4e5f', ['meetings' => []], 3600);
        set_transient('new_meetings_' . \NewMeetings\Core\ListService::lockKey(new \NewMeetings\Core\Query('https://bmlt.wszf.org/main_server', [1155], true, 30, 12)), 1);
        $this->assertNotFalse(get_transient('new_meetings_lock_d81ffc7e7bd92b31'), 'the real lock name, new_meetings_lock_{key}');
        foreach (self::DECOYS as $name) {
            add_option($name, 'keep');
        }
    }

    /**
     * option_name values on the current site that start with one of our prefixes or are decoys.
     *
     * @return string[]
     */
    private function rows(): array
    {
        global $wpdb;
        $names = $wpdb->get_col("SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE '%meetings%'");
        sort($names);

        return $names;
    }

    private function assertOnlyDecoysLeft(string $where = ''): void
    {
        $decoys = self::DECOYS;
        sort($decoys);
        $this->assertSame($decoys, $this->rows(), $where);
        $this->assertFalse(get_option('new_meetings_options'), $where . ' (no stale cache)');
        $this->assertFalse(get_option('new_meetings_state'), $where);
        $this->assertFalse(get_transient('new_meetings_list_1_3f9c0a1b2c3d4e5f'), $where);
    }

    public function test_deletes_prefixed_only(): void
    {
        $this->seed();
        $this->assertContains('_transient_timeout_new_meetings_list_1_3f9c0a1b2c3d4e5f', $this->rows());
        get_option('new_meetings_options');

        Uninstaller::run();

        $this->assertOnlyDecoysLeft();
    }

    public function test_uninstall_php_runs(): void
    {
        $this->seed();
        if (!defined('WP_UNINSTALL_PLUGIN')) {
            define('WP_UNINSTALL_PLUGIN', 'new-meetings-bmlt/new-meetings-bmlt.php');
        }

        include $this->plugin_dir() . '/uninstall.php';

        $this->assertOnlyDecoysLeft();
    }

    public function test_uninstall_php_exits_without_constant(): void
    {
        // A separate PHP process with no WordPress and no WP_UNINSTALL_PLUGIN: the file must exit before it
        // loads anything. Without the guard it would load the autoloader and Uninstaller and fail on
        // is_multisite().
        $script = 'register_shutdown_function(function () {'
            . ' echo class_exists("NewMeetings\\\\Wp\\\\Uninstaller", false) ? "loaded" : "exited"; });'
            . ' include ' . var_export($this->plugin_dir() . '/uninstall.php', true) . ';'
            . ' echo "continued ";';
        $output = [];
        $code = 0;
        exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=1 -r ' . escapeshellarg($script) . ' 2>&1', $output, $code);

        $this->assertSame('exited', implode("\n", $output));
        $this->assertSame(0, $code);
    }

    /**
     * @group ms-required
     */
    public function test_multisite_each_site(): void
    {
        $this->skipWithoutMultisite();
        $sites = [get_current_blog_id(), self::factory()->blog->create(), self::factory()->blog->create()];
        foreach ($sites as $id) {
            switch_to_blog($id);
            $this->seed();
            restore_current_blog();
        }
        // A network option with our prefix is not ours to delete (the plugin stores none).
        update_site_option('new_meetings_network_x', 'keep');

        Uninstaller::run();

        foreach ($sites as $id) {
            switch_to_blog($id);
            $this->assertOnlyDecoysLeft('site ' . $id);
            restore_current_blog();
        }
        $this->assertSame(get_current_blog_id(), $sites[0], 'back on the original site');
        $this->assertSame('keep', get_site_option('new_meetings_network_x'));
    }
}
