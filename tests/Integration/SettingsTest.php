<?php
/**
 * The settings page (build plan §4 M5): menu, saving, access, Refresh now, status panel, notices, assets.
 *
 * The menu tests use CroutonAdminStub, which fires BmltEnabled_Submenu the way crouton's TableAdmin does;
 * real crouton builds its admin class only when is_admin() is true at plugin load.
 */

require_once __DIR__ . '/Stubs/CroutonAdminStub.php';

use NewMeetings\Core\ListResult;
use NewMeetings\Core\ListService;
use NewMeetings\Core\Query;
use NewMeetings\Core\Refresher;
use NewMeetings\Options;
use NewMeetings\Settings;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Wp\OptionStateStore;
use NewMeetings\Wp\Services;
use NewMeetings\Wp\TransientCache;

class SettingsTest extends WP_UnitTestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';
    private const PAGE_HOOK = 'meeting-lists_page_new-meetings-bmlt';

    /** @var array<string, mixed> */
    private array $savedGlobals = [];

    private string $log = '';
    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
        delete_option(Options::OPTION);
        delete_option('new_meetings_state');
        foreach (['menu', 'submenu', 'admin_page_hooks', '_registered_pages', '_parent_pages', 'wp_settings_errors'] as $g) {
            $this->savedGlobals[$g] = $GLOBALS[$g] ?? null;
            $GLOBALS[$g] = [];
        }
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nm-log');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $_POST = [];
        $_GET = [];
    }

    public function tear_down(): void
    {
        foreach ($this->savedGlobals as $g => $value) {
            $GLOBALS[$g] = $value;
        }
        ini_set('error_log', $this->previousLog);
        @unlink($this->log);
        $_POST = [];
        $_GET = [];
        set_current_screen('front');
        Services::reset();
        parent::tear_down();
    }

    // Helpers

    private function buildMenu(bool $withCrouton): void
    {
        if ($withCrouton) {
            CroutonAdminStub::register();
        }
        do_action('admin_menu');
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function topLevel(string $slug): array
    {
        return array_values(array_filter((array) $GLOBALS['menu'], static fn (array $m): bool => $m[2] === $slug));
    }

    /**
     * @return array<int, array<int, string>>
     */
    private function submenuItems(string $parent, string $slug): array
    {
        return array_values(array_filter(
            (array) ($GLOBALS['submenu'][$parent] ?? []),
            static fn (array $m): bool => $m[2] === $slug
        ));
    }

    private function useClient(FixtureApiClient $client): FixtureApiClient
    {
        Fixtures::liveOrSkip($this, '_meta.json');
        Services::reset();
        Services::useClock(FixedClock::atCapture());
        Services::useApiClient($client);

        return $client;
    }

    private function configure(array $extra = []): Query
    {
        update_option(Options::OPTION, array_merge(['root_server' => self::ROOT, 'services' => [1155]], $extra));

        return Options::query();
    }

    private function page(): string
    {
        ob_start();
        try {
            do_action(get_plugin_page_hookname(Settings::SLUG, Settings::PARENT));
        } finally {
            $html = (string) ob_get_clean();
        }

        return $html;
    }

    private function notices(): string
    {
        ob_start();
        do_action('admin_notices');

        return (string) ob_get_clean();
    }

    private function refreshRequest(?string $nonce): void
    {
        $_POST = ['action' => Settings::REFRESH_ACTION];
        if ($nonce !== null) {
            $_POST['_wpnonce'] = $nonce;
        }
        do_action('admin_post_' . Settings::REFRESH_ACTION);
    }

    /**
     * Make wp_safe_redirect() throw the target instead of redirecting and exiting.
     */
    private function captureRedirect(): void
    {
        add_filter('wp_redirect', static function ($location): void {
            throw new RuntimeException('redirect:' . $location);
        });
    }

    // Menu

    public function test_submenu_under_crouton_parent(): void
    {
        $this->buildMenu(true);

        $ours = $this->submenuItems(CroutonAdminStub::SLUG, Settings::SLUG);
        $this->assertCount(1, $ours);
        $this->assertSame('New Meetings', $ours[0][0]);
        $this->assertSame('manage_options', $ours[0][1]);
        $this->assertSame(self::PAGE_HOOK, get_plugin_page_hookname(Settings::SLUG, Settings::PARENT));
        $this->assertTrue(has_action(self::PAGE_HOOK) !== false, 'the page callback is attached to the page hook');
    }

    public function test_fallback_menu_without_crouton(): void
    {
        $this->buildMenu(false);

        $parent = $this->topLevel(Settings::PARENT);
        $this->assertCount(1, $parent);
        $this->assertSame('Meeting Lists', $parent[0][0]);
        $this->assertSame('manage_options', $parent[0][1]);
        $this->assertCount(1, $this->submenuItems(Settings::PARENT, Settings::SLUG));
        $this->assertSame([], $this->submenuItems(Settings::PARENT, Settings::PARENT), 'the duplicate first item is removed');
        $this->assertSame(Settings::SLUG, array_values($GLOBALS['submenu'][Settings::PARENT])[0][2], 'our page is the first item');
    }

    public function test_no_duplicate_top_level(): void
    {
        $this->buildMenu(true);
        $this->assertCount(1, $this->topLevel(Settings::PARENT), 'crouton first: the fallback does nothing');
        $this->assertCount(1, $this->submenuItems(Settings::PARENT, Settings::SLUG));
        $this->assertSame(1, did_action('BmltEnabled_Submenu'), 'fired once, by crouton');
    }

    // Saving and access

    public function test_saving_runs_the_sanitizer(): void
    {
        (new Settings())->registerSetting();
        update_option(Options::OPTION, ['root_server' => ' https://bmlt.wszf.org/main_server/ ', 'services' => '1155, 1163', 'custom_css' => 'a { color: red }']);
        $saved = get_option(Options::OPTION);
        $this->assertSame(self::ROOT, $saved['root_server']);
        $this->assertSame([1155, 1163], $saved['services']);

        update_option(Options::OPTION, ['custom_css' => '</style><script>']);
        $this->assertSame('a { color: red }', get_option(Options::OPTION)['custom_css'], 'a "<" keeps the old CSS');
        $this->assertContains('new_meetings_custom_css', array_column($GLOBALS['wp_settings_errors'], 'code'));
    }

    public function test_editor_cannot_save(): void
    {
        $this->buildMenu(true);
        $this->assertSame('manage_options', $this->submenuItems(Settings::PARENT, Settings::SLUG)[0][1]);

        $editor = self::factory()->user->create(['role' => 'editor']);
        wp_set_current_user($editor);
        $this->assertFalse(current_user_can('manage_options'));

        // options.php asks this filter which capability may save the group; no other plugin can lower it.
        add_filter('option_page_capability_' . Settings::GROUP, static fn (): string => 'edit_posts', 5);
        $this->assertSame('manage_options', apply_filters('option_page_capability_' . Settings::GROUP, 'manage_options'));

        $this->expectException(WPDieException::class);
        $this->page();
    }

    public function test_refresh_requires_nonce_and_cap(): void
    {
        $client = $this->useClient(new FixtureApiClient());
        $this->configure();
        $this->captureRedirect();
        $good = wp_create_nonce(Settings::REFRESH_ACTION);

        $attempts = [
            'no nonce' => fn () => $this->refreshRequest(null),
            'wrong nonce' => fn () => $this->refreshRequest('0123456789'),
            'a nonce for another action' => fn () => $this->refreshRequest(wp_create_nonce('something_else')),
            'a GET nonce is not read' => function () use ($good): void {
                $_GET['_wpnonce'] = $good;
                $this->refreshRequest(null);
            },
        ];
        foreach ($attempts as $label => $attempt) {
            try {
                $attempt();
                $this->fail($label . ': the request was accepted');
            } catch (WPDieException $e) {
                $this->assertNotSame('', $e->getMessage(), $label);
            }
        }

        foreach (['editor', 'author', 'subscriber'] as $role) {
            wp_set_current_user(self::factory()->user->create(['role' => $role]));
            $nonce = wp_create_nonce(Settings::REFRESH_ACTION);
            try {
                $this->refreshRequest($nonce);
                $this->fail($role . ': the request was accepted');
            } catch (WPDieException $e) {
                $this->assertTrue(true);
            }
        }

        $this->assertSame(0, $client->callCount(), 'nothing ran');
        $this->assertSame(1, Options::get()['cache_generation'], 'the generation was not bumped');

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('redirect:');
        $this->refreshRequest(wp_create_nonce(Settings::REFRESH_ACTION));
    }

    // Refresh now

    public function test_refresh_now_forces(): void
    {
        $q = $this->configure();
        $warm = $this->useClient(new FixtureApiClient());
        $this->assertSame(ListResult::FRESH, Services::listService()->get($q)->status());
        $first = $warm->callCount();
        $this->assertGreaterThan(0, $first);

        // Warm list transient, and a failure flag from an earlier outage: Refresh now ignores both.
        $cache = Services::cache();
        $cache->set(ListService::failKey($q), ['at' => 1, 'error' => 'x'], 600);
        $client = $this->useClient(new FixtureApiClient());
        $this->captureRedirect();
        $location = '';
        try {
            $this->refreshRequest(wp_create_nonce(Settings::REFRESH_ACTION));
        } catch (RuntimeException $e) {
            $location = $e->getMessage();
        }

        $this->assertStringContainsString('page=new-meetings-bmlt', $location);
        $this->assertStringContainsString('nm_refresh=fresh', $location);
        $this->assertStringContainsString('nm_found=3', $location);
        $this->assertSame(2, Options::get()['cache_generation'], 'every list key changes (Delta N14)');
        $this->assertGreaterThan(0, $client->callCount(), 'it called the server although the list was cached');
        $this->assertNotEmpty($client->callsTo('GetServerInfo'), 'the cached server info was cleared too');
        $this->assertNotFalse(get_transient(TransientCache::PREFIX . ListService::listKey($q, 2)), 'the new list is cached under generation 2');
        $this->assertNull($cache->get(ListService::failKey($q)), 'a successful refresh clears the failure flag');

        $this->assertSame([21480, 21479, 21430], array_column((new OptionStateStore())->readFromDb()['lists'][$q->key()]['meetings'], 'id'));
    }

    public function test_refresh_now_reports_a_failure(): void
    {
        $this->configure();
        $this->useClient((new FixtureApiClient())->failAll());
        $this->captureRedirect();
        try {
            $this->refreshRequest(wp_create_nonce(Settings::REFRESH_ACTION));
            $this->fail('no redirect');
        } catch (RuntimeException $e) {
            $this->assertStringContainsString('nm_refresh=empty_after_failure', $e->getMessage());
        }

        $_GET = ['nm_refresh' => 'empty_after_failure', 'nm_found' => '0'];
        $this->buildMenu(false);
        $html = $this->page();
        $this->assertStringContainsString('notice-error', $html);
        $this->assertStringContainsString('Simulated outage', $html, 'the status panel shows the last error');
    }

    public function test_refresh_notice_not_repeated_after_a_save(): void
    {
        $this->configure();
        $this->buildMenu(false);

        $_GET = ['nm_refresh' => 'fresh', 'nm_found' => '2'];
        $this->assertStringContainsString('Refreshed: 2 new meetings.', $this->page());

        // Saving the form from that address comes back with the same query string plus settings-updated.
        $_GET = ['nm_refresh' => 'fresh', 'nm_found' => '2', 'settings-updated' => 'true'];
        $this->assertStringNotContainsString('Refreshed:', $this->page());

        $removable = wp_removable_query_args();
        $this->assertContains('nm_refresh', $removable);
        $this->assertContains('nm_found', $removable);
    }

    public function test_status_panel_shows_the_last_refresh(): void
    {
        $q = $this->configure();
        update_option('timezone_string', 'America/Los_Angeles');
        $this->buildMenu(false);
        $this->assertStringContainsString('No refresh yet', $this->page());

        $this->useClient(new FixtureApiClient());
        Services::listService()->get($q);
        $html = $this->page();

        $this->assertStringContainsString('Last refresh', $html);
        $this->assertMatchesRegularExpression('~Last refresh</th><td>November 14, 2026 12:55 pm PST</td>~', $html, 'site time zone, not UTC');
        $this->assertMatchesRegularExpression('~New meetings found</th><td>3</td>~', $html);
        $this->assertMatchesRegularExpression('~Earliest new ID</th><td>21418</td>~', $html);
        $this->assertMatchesRegularExpression('~Query bodies</th><td>1155</td>~', $html);
        $this->assertMatchesRegularExpression('~Change-log cap per meeting</th><td>5</td>~', $html);
        $this->assertMatchesRegularExpression('~Aggregator server</th><td>No</td>~', $html);
        $this->assertMatchesRegularExpression('~Days started from the change log</th><td>2026-10-14</td>~', $html);
        $this->assertMatchesRegularExpression('~Last error</th>\s*<td>\s*None~', $html);
    }

    public function test_status_panel_warns_about_unknown_services(): void
    {
        $q = $this->configure(['services' => [1157, 9999]]);
        $this->buildMenu(false);
        $this->useClient(new FixtureApiClient());
        $result = Services::listService()->get($q);
        $this->assertSame(ListResult::FRESH, $result->status());
        $this->assertSame([9999], $result->unknownServices());

        $html = $this->page();
        $this->assertMatchesRegularExpression('~Warning</th><td>New Meetings BMLT: service body 9999 is not on https://bmlt.wszf.org/main_server</td>~', $html);
        $this->assertMatchesRegularExpression('~New meetings found</th><td>2</td>~', $html);
        $this->assertMatchesRegularExpression('~Last error</th>\s*<td>\s*None~', $html, 'not an error');

        // Known bodies only: no warning row.
        $q = $this->configure(['services' => [1157]]);
        Services::listService()->get($q);
        $this->assertStringNotContainsString('new-meetings-unknown-services', $this->page());
    }

    public function test_root_change_clears_server_state(): void
    {
        $q = $this->configure();
        (new Settings())->registerSetting();
        $this->useClient(new FixtureApiClient());
        Services::listService()->get($q);
        $store = new OptionStateStore();
        $this->assertArrayHasKey(self::ROOT, $store->readFromDb()['servers']);
        $this->assertArrayHasKey($q->key(), $store->readFromDb()['lists']);

        $other = 'https://other.example.org/main_server';
        $cache = Services::cache();
        $cache->set(ListService::failKey($q), ['at' => 1, 'error' => 'x'], 600);
        $cache->set('fail_' . (new Query($other, [], true, 1, 1))->rootKey(), ['at' => 1, 'error' => 'x'], 600);

        // Saving the same root keeps everything; a new one starts clean.
        update_option(Options::OPTION, array_merge(Options::get(), ['days' => 14]));
        $this->assertArrayHasKey(self::ROOT, $store->readFromDb()['servers']);

        update_option(Options::OPTION, array_merge(Options::get(), ['root_server' => $other . '/']));
        $state = $store->readFromDb();
        $this->assertSame([], $state['servers'], 'the old server\'s watermarks are gone');
        $this->assertSame([], $state['lists']);
        $this->assertSame([], $state['status']);
        $this->assertNull($cache->get(ListService::failKey($q)), 'the old failure flag is cleared');
        $this->assertNull($cache->get('fail_' . (new Query($other, [], true, 1, 1))->rootKey()), 'and the new root is tried at once');
        $this->assertSame($other, Options::get()['root_server']);
    }

    // Fields

    public function test_body_picker_lists_bodies_from_the_server(): void
    {
        $this->configure(['services' => [1155, 99999]]);
        $client = $this->useClient(new FixtureApiClient());
        $this->buildMenu(false);
        $html = $this->page();

        $this->assertStringContainsString('class="new-meetings-body-picker"', $html);
        $this->assertStringContainsString('name="new_meetings_options[services][]"', $html);
        $this->assertMatchesRegularExpression('~<option value="1155" selected=\'selected\'>[^<]+ \(1155\)</option>~', $html);
        $this->assertMatchesRegularExpression('~<option value="1163">[^<]+ \(1163\)</option>~', $html);
        $this->assertStringContainsString('Unknown body (99999)', $html, 'a saved ID the server no longer lists is kept');
        $this->assertStringNotContainsString('name="new_meetings_options[services]"', $html);
        $this->assertCount(1, $client->callsTo('GetServiceBodies'));

        $this->page();
        $this->assertCount(1, $client->callsTo('GetServiceBodies'), 'the list comes from the daily cache next time');
    }

    public function test_manual_ids_field_when_bodies_fail(): void
    {
        $this->configure(['services' => [1155, 1163]]);
        $this->useClient((new FixtureApiClient())->failAll());
        $this->buildMenu(false);
        $html = $this->page();

        $this->assertStringContainsString('name="new_meetings_options[services]"', $html);
        $this->assertStringContainsString('value="1155, 1163"', $html);
        $this->assertStringContainsString('Simulated outage', $html, 'the error is shown');
        $this->assertStringNotContainsString('new-meetings-body-picker', $html);

        // Saved as typed: the sanitizer reads the comma list.
        (new Settings())->registerSetting();
        update_option(Options::OPTION, ['services' => '1155, 1157,1163']);
        $this->assertSame([1155, 1157, 1163], Options::get()['services']);
    }

    public function test_manual_ids_field_without_a_root_server(): void
    {
        $client = $this->useClient(new FixtureApiClient());
        $this->buildMenu(false);
        $html = $this->page();
        $this->assertStringContainsString('name="new_meetings_options[services]"', $html);
        $this->assertSame(0, $client->callCount(), 'no root, no call');
    }

    public function test_form_fields(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'Newest meetings']);
        self::factory()->post->create(['post_type' => 'page', 'post_status' => 'draft', 'post_title' => 'Hidden draft']);
        $this->configure(['page_id' => $page, 'compact_template' => '<li>{{meeting_name}}</li>', 'custom_css' => '.x { color: red }', 'show_area' => '1']);
        $this->useClient((new FixtureApiClient())->failAll());
        $this->buildMenu(false);
        $html = $this->page();

        $this->assertStringContainsString('name="new_meetings_options[root_server]" value="' . self::ROOT . '"', $html);
        $this->assertStringContainsString('name="new_meetings_options[recursive]" value="0"', $html, 'a hidden 0 before the checkbox');
        $this->assertMatchesRegularExpression('~name="new_meetings_options\[recursive\]" value="1" checked~', $html);
        foreach (['days', 'dormancy_months', 'limit', 'cache_minutes', 'badge_text', 'empty_text'] as $field) {
            $this->assertStringContainsString('name="new_meetings_options[' . $field . ']"', $html);
        }
        $this->assertMatchesRegularExpression('~<select name=\'new_meetings_options\[page_id\]\'[^>]*>~', $html);
        $this->assertMatchesRegularExpression('~<option class="level-0" value="' . $page . '" selected="selected">Newest meetings</option>~', $html);
        $this->assertStringNotContainsString('Hidden draft', $html);
        $this->assertMatchesRegularExpression('~<option value="1" selected=\'selected\'>Always~', $html);
        $this->assertStringContainsString('&lt;li&gt;{{meeting_name}}&lt;/li&gt;</textarea>', $html, 'the template is escaped in the textarea');
        $this->assertStringContainsString('>.x { color: red }</textarea>', $html);
        $this->assertStringContainsString('<code title="New since date">{{new_since}}</code>', $html, 'the token list');
        $this->assertStringContainsString('name="_wpnonce"', $html);
        $this->assertStringContainsString('value="new_meetings_refresh"', $html);
        $this->assertStringContainsString('Refresh now', $html);
        $this->assertStringContainsString("name='option_page' value='new_meetings'", $html);
    }

    // Assets

    public function test_select2_only_on_our_page(): void
    {
        $this->buildMenu(true);
        set_current_screen('dashboard');

        do_action('admin_enqueue_scripts', 'edit.php');
        do_action('admin_enqueue_scripts', 'toplevel_page_bmlt-enabled-crouton');
        $this->assertFalse(wp_script_is('new-meetings-select2', 'enqueued'));
        $this->assertFalse(wp_style_is('new-meetings-select2', 'enqueued'));
        $this->assertFalse(wp_script_is('new-meetings-admin', 'enqueued'));

        do_action('admin_enqueue_scripts', self::PAGE_HOOK);
        $this->assertTrue(wp_script_is('new-meetings-select2', 'enqueued'));
        $this->assertTrue(wp_style_is('new-meetings-select2', 'enqueued'));
        $this->assertTrue(wp_script_is('new-meetings-admin', 'enqueued'));

        $select2 = wp_scripts()->registered['new-meetings-select2'];
        $this->assertSame('4.0.13', $select2->ver);
        $this->assertStringEndsWith('js/select2.min.js', $select2->src);
        $this->assertSame(['jquery'], $select2->deps);
        $this->assertContains('new-meetings-select2', wp_scripts()->registered['new-meetings-admin']->deps);
        $this->assertStringContainsString('Select2 4.0.13', (string) file_get_contents(dirname(__DIR__, 2) . '/js/select2.min.js'));
        $this->assertFileExists(dirname(__DIR__, 2) . '/js/select2-LICENSE.md');
    }

    // Notices

    public function test_missing_root_notice(): void
    {
        $this->buildMenu(false);
        set_current_screen('dashboard');
        $this->assertStringContainsString('needs a root server', $this->notices(), 'on every admin screen');
        $this->assertStringContainsString('page=new-meetings-bmlt', $this->notices(), 'with a link to the settings');

        set_current_screen('edit-post');
        $this->assertStringContainsString('needs a root server', $this->notices());

        $this->configure();
        $this->assertStringNotContainsString('needs a root server', $this->notices());

        update_option(Options::OPTION, ['root_server' => '']);
        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertSame('', $this->notices(), 'only for users who can change the settings');
    }

    public function test_aggregator_notice(): void
    {
        Fixtures::liveOrSkip($this, '_meta.json');
        $q = $this->configure(['root_server' => 'https://aggregator.bmltenabled.org/main_server']);
        $this->buildMenu(false);
        set_current_screen('dashboard');
        $this->assertStringNotContainsString('aggregator', $this->notices(), 'nothing is known before a refresh');

        $client = $this->useClient((new FixtureApiClient())->route('GetServerInfo', [], 'derived/server-info-aggregator.json'));
        $this->assertSame(ListResult::AGGREGATOR, Services::listService()->get($q)->status());
        $calls = $client->callCount();

        $this->assertStringContainsString('BMLT aggregator', $this->notices());
        $this->assertSame($calls, $client->callCount(), 'the notice reads the cached server info, no HTTP');

        $this->configure();
        $this->assertStringNotContainsString('aggregator', $this->notices());
    }

    public function test_crouton_inactive_notice_only_on_our_page(): void
    {
        if (Settings::croutonActive()) {
            $this->markTestSkipped('crouton is loaded in this run');
        }
        $this->configure();
        $this->buildMenu(false);

        set_current_screen('dashboard');
        $this->assertStringNotContainsString('crouton plugin is not active', $this->notices());
        set_current_screen(self::PAGE_HOOK);
        $text = $this->notices();
        $this->assertStringContainsString('crouton plugin is not active', $text);
        $this->assertStringContainsString('work without it', $text);
        $this->assertStringContainsString('details pages, map and filters', $text, 'says what crouton adds');
    }

    /**
     * @group crouton
     */
    public function test_no_crouton_notice_when_crouton_is_active(): void
    {
        if (!Settings::croutonActive()) {
            $this->markTestSkipped('needs crouton: run with NM_WITH_CROUTON=1 --group crouton');
        }
        $this->configure();
        $this->buildMenu(false);
        set_current_screen(self::PAGE_HOOK);
        $this->assertStringNotContainsString('crouton plugin is not active', $this->notices());
    }
}
