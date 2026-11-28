<?php
/**
 * The plugin loads under WordPress and wires its entry points.
 */

class PluginLoadsTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        \NewMeetings\Wp\Services::reset();
    }

    public function test_singleton(): void
    {
        $this->assertTrue(class_exists('NewMeetingsBmlt'));
        $this->assertSame(NewMeetingsBmlt::getInstance(), NewMeetingsBmlt::getInstance());
        $this->assertSame('1.0.0', NEW_MEETINGS_VERSION);
    }

    public function test_versions_agree(): void
    {
        $root = dirname(__DIR__, 2);
        $header = (string) file_get_contents($root . '/new-meetings-bmlt.php');
        $readme = (string) file_get_contents($root . '/readme.txt');
        $this->assertSame(1, preg_match('/^Version: (\S+)/m', $header, $h));
        $this->assertSame(1, preg_match('/^Stable tag: (\S+)/m', $readme, $r));
        $this->assertSame(NEW_MEETINGS_VERSION, $h[1]);
        $this->assertSame(NEW_MEETINGS_VERSION, $r[1]);
        $this->assertStringContainsString("\n= " . NEW_MEETINGS_VERSION . " =\n", $readme);
    }

    public function test_autoloader_is_registered(): void
    {
        $this->assertFalse(class_exists('NewMeetings\\Core\\DoesNotExist'));
        $this->assertNotFalse(has_action('init', [NewMeetingsBmlt::getInstance(), 'pluginSetup']));
    }

    public function test_shortcode_registered_on_frontend(): void
    {
        // The test environment is not is_admin(), so init has registered the shortcode.
        $this->assertTrue(shortcode_exists('new_meetings'));
        // Not configured yet: visitors see the empty text and nothing is fetched (M6 replaced the M0 stub).
        $this->assertStringContainsString('No new meetings in the last 30 days', do_shortcode('[new_meetings]'));
    }
}
