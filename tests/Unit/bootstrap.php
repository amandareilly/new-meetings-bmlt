<?php
/**
 * PHPUnit bootstrap for the pure unit suite (phpunit-unit.xml).
 *
 * No WordPress is loaded: this file only needs Composer's autoloader (PHPUnit and the polyfills)
 * and the plugin's own autoloader. Core classes must run under this bootstrap.
 */

$nm_root = dirname( __DIR__, 2 );

if ( ! file_exists( $nm_root . '/vendor/autoload.php' ) ) {
	echo 'Could not find vendor/autoload.php. Run: composer install' . PHP_EOL;
	exit( 1 );
}

require_once $nm_root . '/vendor/autoload.php';
require_once $nm_root . '/src/autoload.php';

// Test doubles live in tests/Unit/Fakes (namespace NewMeetings\Tests\Fakes), loaded on demand.
spl_autoload_register(
	function ( string $class ): void {
		$prefix = 'NewMeetings\\Tests\\Fakes\\';
		if ( strpos( $class, $prefix ) !== 0 ) {
			return;
		}
		$path = __DIR__ . '/Fakes/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
);
