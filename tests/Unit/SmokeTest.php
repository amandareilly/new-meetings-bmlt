<?php
/**
 * Smoke tests for the unit harness and the plugin autoloader (no WordPress loaded).
 */

namespace NewMeetings\Tests;

use PHPUnit\Framework\TestCase;

class SmokeTest extends TestCase
{
    private const AUTOLOAD = __DIR__ . '/../../src/autoload.php';

    /**
     * The autoloader maps NewMeetings\Core\Probe to <src>/Core/Probe.php.
     *
     * No real Core class exists in M0, so the test runs a copy of src/autoload.php from a scratch
     * directory (it resolves paths from __DIR__) with a throwaway class in it.
     */
    public function test_autoloader_maps_core_namespace(): void
    {
        $dir = sys_get_temp_dir() . '/nm-autoload-' . bin2hex(random_bytes(4));
        mkdir($dir . '/Core', 0777, true);
        copy(self::AUTOLOAD, $dir . '/autoload.php');
        file_put_contents(
            $dir . '/Core/Probe.php',
            "<?php\nnamespace NewMeetings\\Core;\nclass Probe\n{\n    public const OK = 'mapped';\n}\n"
        );

        try {
            $this->assertFalse(class_exists('NewMeetings\\Core\\Probe', false));
            require $dir . '/autoload.php';
            $this->assertTrue(class_exists('NewMeetings\\Core\\Probe'));
            $this->assertSame('mapped', \NewMeetings\Core\Probe::OK);
        } finally {
            @unlink($dir . '/Core/Probe.php');
            @unlink($dir . '/autoload.php');
            @rmdir($dir . '/Core');
            @rmdir($dir);
        }
    }

    public function test_autoloader_ignores_other_namespaces_and_missing_files(): void
    {
        $this->assertFalse(class_exists('Other\\Vendor\\Missing'));
        $this->assertFalse(class_exists('NewMeetings\\Core\\DoesNotExist'));
    }

    public function test_real_autoloader_is_registered_without_wordpress(): void
    {
        $found = false;
        foreach (spl_autoload_functions() as $fn) {
            if ($fn instanceof \Closure && basename((string) (new \ReflectionFunction($fn))->getFileName()) === 'autoload.php') {
                $found = true;
            }
        }

        $this->assertTrue($found, 'src/autoload.php should have registered an autoloader');
        $this->assertSame(
            0,
            preg_match('/\b(add_action|add_filter|get_option|ABSPATH)\b/', (string) file_get_contents(self::AUTOLOAD)),
            'src/autoload.php must make no WordPress calls'
        );
    }
}
