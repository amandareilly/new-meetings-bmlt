# Scaffold conventions (from upcoming-meetings-bmlt, temporary-closures-bmlt)

Surveyed 2026-11-14 from bmlt-enabled GitHub HEAD. Base the scaffold on **upcoming-meetings-bmlt** (temporary-closures-bmlt is the older single-file style, no tests).

## Tree (upcoming-meetings-bmlt)
```
.dockerignore .editorconfig .gitattributes .gitignore .phpcs.xml CONTRIBUTING.md
Dockerfile Dockerfile.test Makefile composer.json composer.lock
docker-compose.yml docker-compose.test.yml phpunit.xml index.php license.txt readme.txt
upcoming-meetings.php
.github/workflows/{latest,pull-requests,release,static}.yml
assets/{banner-*,icon-256x256,screenshot-N}.png
bin/install-wp-tests.sh
css/ js/
src/{Helpers,Settings,Shortcode,FormatsShortcode}.php  src/partials/_instructions.php
tests/{bootstrap.php,test-upcoming-meetings.php,wp-tests-config.php}
```

## Main file
- Header docblock: Plugin Name, Plugin URI, Contributors (pjaudiomv, bmltenabled), Author bmlt-enabled, Description, Version, Install. No Requires PHP / Requires at least / License / Text Domain in header (readme only) — new plugin should add them.
- Version duplicated as CSS enqueue version — use a constant instead.
- Guard: `if (basename($_SERVER['PHP_SELF']) == basename(__FILE__)) die(...)` (prefer `defined('ABSPATH') || exit;`).
- Autoloader: `spl_autoload_register` closure mapping `UpcomingMeetings\` → `src/`. No composer autoload.
- Global non-namespaced main class (`// phpcs:disable PSR1.Classes.ClassDeclaration.MissingNamespace`), singleton `getInstance()`, constructor `add_action('init', [$this,'pluginSetup'])`; `pluginSetup()` branches on `is_admin()` (admin_menu, admin_enqueue_scripts@500 gated on hook suffix) vs frontend (wp_enqueue_scripts, add_shortcode).

## Tooling
- composer.json: require-dev `squizlabs/php_codesniffer 3.*`, `phpunit/phpunit ^9.6`, `wp-phpunit/wp-phpunit ^6.8`, `yoast/phpunit-polyfills ^4.0`; `config.platform.php 8.3.0`. License field says MIT (inconsistent with GPL readme — pick GPLv2+).
- .phpcs.xml: ruleset BMLT, PSR12 + PSR1, warning-severity 6, parallel 4, excludes vendor/*, tests/*, bin/*.
- Makefile: help, build (`git archive` zip of HEAD → build/), clean, composer, lint (phpcs), lint-fix (phpcbf), docs (phpdoc docker), dev (`docker-compose up`), test (`docker compose -f docker-compose.test.yml up --build --abort-on-container-exit --exit-code-from test`), test-clean.
- .gitattributes export-ignore for dev files (tests/, bin/, Dockerfile.test, phpunit.xml currently NOT excluded — exclude them in ours).

## Docker
- Dockerfile: `wordpress:7.1.0-php8.3-apache`, ssl, rewrite, xdebug 3.5.3 (port 9003, host.docker.internal).
- docker-compose.yml: wordpress (8080:80, 7443:443, WORDPRESS_DEBUG, mounts `../` as wp-content/plugins so sibling plugins like crouton appear) + mariadb:10.11.

## Tests
- phpunit.xml → tests/bootstrap.php; suite dir ./tests suffix .php; const WP_TESTS_PHPUNIT_POLYFILLS_PATH.
- bootstrap: putenv WP_PHPUNIT__TESTS_CONFIG, require wp-phpunit functions.php, `tests_add_filter('muplugins_loaded', require main file)`, require wp-phpunit bootstrap.
- wp-tests-config.php reads WP_CORE_DIR, DB_* env (defaults wordpress_test/root/root/localhost).
- bin/install-wp-tests.sh downloads core, creates DB.
- Dockerfile.test php:8.3-cli + mysqli/mbstring/intl + composer; entrypoint install-wp-tests then phpunit. docker-compose.test.yml: test + db-test (mariadb tmpfs, healthcheck).
- Test style: `extends WP_UnitTestCase`; HTTP mocked via `pre_http_request` filter helper `mock_http(callable)` recording URLs. No network in tests.

## Workflows
- latest.yml (push main): lint (PHP 8.3) → test matrix 8.3/8.4/8.5 with mariadb service → deploy (S3 archives.bmlt.app via AWS OIDC role, `bmlt-enabled/wordpress-releases-github-action@v2`).
- pull-requests.yml: composer validate + lint + test matrix.
- release.yml (tags): lint, test, package zip + build.txt, `gh-release-notes.sh readme.txt "wp"` → GitHub release (prerelease if "beta"), then wordpress.org deploy via `bmlt-enabled/bmlt-wordpress-deploy/master/deploy-wordpress.sh`.
- static.yml (phpdoc → Pages) — optional, drop.
- Secrets: SLACK_WEBHOOK_URL, AWS_ACCOUNT_ID, WORDPRESS_USERNAME, WORDPRESS_PASSWORD. Rename PLUGIN, MAINFILE, GITHUB_RELEASE_FILENAME, slack channel.

## Settings pattern
- One array option, defaults written by `getOptions()`.
- `add_options_page(..., 'activate_plugins', slug, ...)` + plugin_action_links Settings link.
- Custom $_POST handler with `wp_nonce_field` / `wp_verify_nonce`; no wp_unslash, no explicit capability check, custom CSS saved raw — do better (Settings API or unslash + current_user_can + sanitize).
- root_server normalised: strip trailing `*.php` and trailing slash.
- admin_notices for missing root server; Helpers::testRootServer() connection status on settings page.

## Shortcode / HTTP / caching
- `add_shortcode` frontend only; `shortcode_atts($this->getDefaultValues(), $atts)` with defaults from options; errors returned as `<p><strong>…</strong></p>`.
- Helpers: `BASE_API_ENDPOINT = "/client_interface/json/?switcher="`; args UA `... +UpcomingMeetingsBMLT`, timeout 300; `getRemoteResponse($root, $params, $switcher)` → wp_remote_get, returns `['error'=>…]` on WP_Error/decode failure/empty.
- No transients anywhere. No uninstall.php, no activation hooks.

## readme.txt
Header: Contributors, Plugin URI, Tags, Requires at least 4.0, Requires PHP 8.0, Tested up to 7.1, Stable tag, License GPLv2+. Sections: Description, Usage, EXAMPLES, MORE INFORMATION, Installation, Screenshots, Changelog (`= x.y.z =` + `* ` bullets, newest first — parsed by gh-release-notes.sh).
