<?php
/**
 * PHPUnit bootstrap file for New Meetings BMLT plugin tests.
 *
 * Uses wp-phpunit/wp-phpunit (installed via Composer) as the test library.
 * WordPress core must be downloaded to WP_CORE_DIR (default: /tmp/wordpress).
 *
 * Set NM_WITH_CROUTON=1 to load crouton 4.3.6 (tests/plugins/crouton, fetched by
 * bin/install-test-plugins.sh) before this plugin, for the `crouton` test group.
 */

// Point wp-phpunit at our config file.
putenv( 'WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php' );

$nm_tests_dir = dirname( __DIR__ ) . '/vendor/wp-phpunit/wp-phpunit';

if ( ! file_exists( "{$nm_tests_dir}/includes/functions.php" ) ) {
	echo 'Could not find wp-phpunit. Run: composer install' . PHP_EOL;
	exit( 1 );
}

require_once "{$nm_tests_dir}/includes/functions.php";

// The unit test doubles (fixtures, FixtureApiClient, FixedClock, NullLogger) are shared with the
// integration suite, so its tests can drive the real WordPress adapters with frozen fixtures.
spl_autoload_register(
	function ( string $class ): void {
		$prefix = 'NewMeetings\\Tests\\Fakes\\';
		if ( strpos( $class, $prefix ) !== 0 ) {
			return;
		}
		$path = __DIR__ . '/Unit/Fakes/' . str_replace( '\\', '/', substr( $class, strlen( $prefix ) ) ) . '.php';
		if ( is_file( $path ) ) {
			require $path;
		}
	}
);

/**
 * Load crouton (when requested) and then the plugin being tested.
 */
function new_meetings_tests_manually_load_plugin() {
	if ( getenv( 'NM_WITH_CROUTON' ) === '1' ) {
		$crouton = __DIR__ . '/plugins/crouton/crouton.php';
		if ( ! file_exists( $crouton ) ) {
			echo 'Could not find tests/plugins/crouton. Run: bash bin/install-test-plugins.sh' . PHP_EOL;
			exit( 1 );
		}
		require $crouton;
	}

	require dirname( __DIR__ ) . '/new-meetings-bmlt.php';
}
tests_add_filter( 'muplugins_loaded', 'new_meetings_tests_manually_load_plugin' );

require "{$nm_tests_dir}/includes/bootstrap.php";
