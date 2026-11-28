<?php

namespace NewMeetings;

use NewMeetings\Core\ListResult;
use NewMeetings\Core\Query;
use NewMeetings\Core\Refresher;
use NewMeetings\Core\StateMerger;
use NewMeetings\Wp\Services;
use Throwable;

/**
 * The settings page under the Meeting Lists menu (build plan §4 M5; spec §Settings).
 *
 * Menu: crouton creates the top-level "Meeting Lists" menu and fires BmltEnabled_Submenu with its slug; we
 * add our page on that action. When nobody has fired it by admin_menu priority 20 (no crouton), we create the
 * parent ourselves, fire the action, and remove the duplicate first item (Delta C6).
 *
 * Saving goes through options.php with the Options::sanitize() callback. Refresh now is an admin-post.php
 * form with a nonce and a manage_options check. Everything here needs manage_options.
 */
class Settings
{
    public const SLUG = 'new-meetings-bmlt';
    public const PARENT = 'bmlt-enabled-crouton';
    public const GROUP = 'new_meetings';
    public const CAP = 'manage_options';
    public const REFRESH_ACTION = 'new_meetings_refresh';
    public const SELECT2_VERSION = '4.0.13';

    /** Tokens the compact template understands (spec §Custom templates); any BMLT field key works too. */
    public const TOKENS = [
        'meeting_name' => 'Meeting name',
        'weekday' => 'Weekday',
        'start_time' => 'Start time',
        'location_municipality' => 'City',
        'new_since' => 'New since date',
        'new_since_text' => 'New since text ("New since Nov 9")',
        'area' => 'Area (service body) name',
        'badge_text' => 'Badge text',
        'details_url' => 'Link to the meeting details',
    ];

    /**
     * Hook everything. The BmltEnabled_Submenu listener must exist before admin_menu runs, so this is called
     * when the plugin loads.
     */
    public function register(): void
    {
        add_action('BmltEnabled_Submenu', [$this, 'addSubmenu']);
        add_action('admin_menu', [$this, 'fallbackMenu'], 20);
        add_action('admin_init', [$this, 'registerSetting']);
        add_action('admin_enqueue_scripts', [$this, 'enqueue']);
        add_action('admin_notices', [$this, 'notices']);
        add_action('admin_post_' . self::REFRESH_ACTION, [$this, 'handleRefresh']);
        add_action('update_option_' . Options::OPTION, [$this, 'onOptionsUpdated'], 10, 2);
        add_filter('option_page_capability_' . self::GROUP, [$this, 'capability']);
        add_filter('removable_query_args', [$this, 'removableQueryArgs']);
    }

    /**
     * removable_query_args: WordPress takes these out of the address bar once the page has loaded
     * (wp_admin_canonical_url), so reloading the page doesn't show the refresh notice again.
     *
     * @param mixed $args
     *
     * @return mixed
     */
    public function removableQueryArgs($args)
    {
        if (!is_array($args)) {
            return $args;
        }

        return array_merge($args, ['nm_refresh', 'nm_found']);
    }

    public function registerSetting(): void
    {
        register_setting(self::GROUP, Options::OPTION, [
            'type' => 'array',
            'sanitize_callback' => [Options::class, 'sanitize'],
            'default' => Options::defaults(),
            'show_in_rest' => false,
        ]);
    }

    /**
     * options.php asks which capability may save this option group; whatever a filter said, it is this one.
     */
    public function capability(): string
    {
        return self::CAP;
    }

    /**
     * BmltEnabled_Submenu listener: our page under crouton's (or our fallback's) Meeting Lists menu.
     */
    public function addSubmenu(string $parent): void
    {
        add_submenu_page(
            $parent,
            __('New Meetings', 'new-meetings-bmlt'),
            __('New Meetings', 'new-meetings-bmlt'),
            self::CAP,
            self::SLUG,
            [$this, 'render']
        );
    }

    /**
     * The hook suffix of our page, as add_submenu_page() returned it ("meeting-lists_page_new-meetings-bmlt").
     * Derived each time, not stored, because it only exists once the menu has been built.
     */
    public function pageHook(): string
    {
        return get_plugin_page_hookname(self::SLUG, self::PARENT);
    }

    /**
     * admin_menu priority 20: no BmltEnabled_Submenu yet means no crouton (and no other plugin that makes the
     * menu), so make it. Safe in either order: crouton's own admin_menu callback runs at priority 10.
     */
    public function fallbackMenu(): void
    {
        if (did_action('BmltEnabled_Submenu')) {
            return;
        }
        add_menu_page(
            __('Meeting Lists', 'new-meetings-bmlt'),
            __('Meeting Lists', 'new-meetings-bmlt'),
            self::CAP,
            self::PARENT,
            [$this, 'render'],
            'dashicons-location-alt'
        );
        do_action('BmltEnabled_Submenu', self::PARENT);
        // add_submenu_page() made a first item that repeats the parent; drop it so the menu shows our page once.
        remove_submenu_page(self::PARENT, self::PARENT);
    }

    /**
     * select2 and the page script, on our page only. select2 has its own handle, so crouton's copy (or any
     * other plugin's) is never replaced or relied on.
     */
    public function enqueue(string $hook): void
    {
        if ($hook !== $this->pageHook()) {
            return;
        }
        $file = dirname(__DIR__) . '/new-meetings-bmlt.php';
        wp_enqueue_style('new-meetings-select2', plugins_url('css/select2.min.css', $file), [], self::SELECT2_VERSION);
        wp_enqueue_script('new-meetings-select2', plugins_url('js/select2.min.js', $file), ['jquery'], self::SELECT2_VERSION, true);
        wp_enqueue_script(
            'new-meetings-admin',
            plugins_url('js/new-meetings-admin.js', $file),
            ['jquery', 'new-meetings-select2'],
            defined('NEW_MEETINGS_VERSION') ? Shortcode::assetVersion('js/new-meetings-admin.js') : false,
            true
        );
    }

    /**
     * The settings page.
     */
    public function render(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to manage these settings.', 'new-meetings-bmlt'), '', ['response' => 403]);
        }

        $o = Options::get();
        $query = Options::query($o);
        $bodies = $this->loadBodies($query);
        $view = [
            'name' => Options::OPTION,
            'o' => $o,
            'bodies' => $bodies['choices'],
            'bodies_error' => $bodies['error'],
            'bodies_loaded' => $bodies['loaded'],
            'selected' => $o['services'],
            'page_dropdown' => wp_dropdown_pages([
                'name' => Options::OPTION . '[page_id]',
                'id' => 'new_meetings_page_id',
                'selected' => $o['page_id'],
                'show_option_none' => __('(none)', 'new-meetings-bmlt'),
                'option_none_value' => '0',
                'echo' => 0,
            ]),
            'crouton_active' => self::croutonActive(),
            'refresh' => $this->refreshNotice(),
            'refresh_action' => admin_url('admin-post.php'),
            'status' => $this->status($query),
            'tokens' => self::TOKENS,
        ];
        $view['status_panel_template'] = dirname(__DIR__) . '/templates/status-panel.php';

        include dirname(__DIR__) . '/templates/settings-page.php';
    }

    /**
     * Refresh now (admin-post.php, POST): capability, then nonce, then bump the cache generation, clear the
     * cached server info and body list, and recompute the default list, ignoring the caches and the failure
     * flag. Redirects back to the page with the outcome.
     */
    public function handleRefresh(): void
    {
        if (!current_user_can(self::CAP)) {
            wp_die(esc_html__('You do not have permission to do this.', 'new-meetings-bmlt'), '', ['response' => 403]);
        }
        $nonce = isset($_POST['_wpnonce']) ? sanitize_text_field(wp_unslash($_POST['_wpnonce'])) : '';
        if (!wp_verify_nonce($nonce, self::REFRESH_ACTION)) {
            wp_die(esc_html__('The link you followed has expired. Go back and try again.', 'new-meetings-bmlt'), '', ['response' => 403]);
        }

        Options::bumpGeneration();
        $query = Options::query();
        if ($query->root() !== '') {
            $cache = Services::cache();
            $cache->delete(Refresher::infoKey($query->rootKey()));
            $cache->delete(Refresher::bodiesKey($query->rootKey()));
        }
        Services::resetListService();
        $result = Services::listService()->get($query, true);

        wp_safe_redirect(add_query_arg(
            ['nm_refresh' => $result->status(), 'nm_found' => count($result->meetings())],
            admin_url('admin.php?page=' . self::SLUG)
        ));
        exit;
    }

    /**
     * update_option_{option}: a new root server starts clean. The old server's watermarks, lists and status
     * go (Q4), and the failure flags of both servers, so a corrected root is tried at once.
     *
     * @param mixed $old
     * @param mixed $new
     */
    public function onOptionsUpdated($old, $new): void
    {
        $oldRoot = is_array($old) ? trim((string) ($old['root_server'] ?? '')) : '';
        $newRoot = is_array($new) ? trim((string) ($new['root_server'] ?? '')) : '';
        if ($oldRoot === $newRoot) {
            return;
        }
        $cache = Services::cache();
        foreach ([$oldRoot, $newRoot] as $root) {
            if ($root !== '') {
                $cache->delete('fail_' . (new Query($root, [], true, 1, 1))->rootKey());
            }
        }
        if ($oldRoot !== '') {
            try {
                Services::stateStore()->mutate(static fn (array $s): array => StateMerger::clearServer($s, $oldRoot));
            } catch (Throwable $e) {
                Services::logger()->error('Could not clear the old root server state: ' . $e->getMessage());
            }
        }
    }

    /**
     * admin_notices: missing root and aggregator on every admin screen, crouton inactive on our page only.
     * Only for users who can change the settings.
     */
    public function notices(): void
    {
        if (!current_user_can(self::CAP)) {
            return;
        }
        $o = Options::get();
        $onOurPage = $this->onOurPage();
        $url = admin_url('admin.php?page=' . self::SLUG);

        if ($o['root_server'] === '') {
            $text = esc_html__('New Meetings BMLT needs a root server before it can list anything.', 'new-meetings-bmlt');
            if (!$onOurPage) {
                $text .= ' <a href="' . esc_url($url) . '">' . esc_html__('Open the settings.', 'new-meetings-bmlt') . '</a>';
            }
            echo '<div class="notice notice-warning"><p>' . wp_kses_post($text) . '</p></div>';
        } elseif ($this->isAggregator(Options::query($o))) {
            echo '<div class="notice notice-warning"><p>' . esc_html__(
                'The root server is a BMLT aggregator. Aggregators keep no change log, so New Meetings BMLT cannot tell which meetings are new and will always show the empty text. Use a root server instead.',
                'new-meetings-bmlt'
            ) . '</p></div>';
        }

        if ($onOurPage && !self::croutonActive()) {
            echo '<div class="notice notice-info"><p>' . esc_html__(
                'The crouton plugin is not active. The [new_meetings] widget and the built-in list work without it. With crouton, the New meetings page shows the new meetings in crouton\'s meeting finder (details pages, map and filters), and each meeting in the widget links to crouton\'s details page.',
                'new-meetings-bmlt'
            ) . '</p></div>';
        }
    }

    public static function croutonActive(): bool
    {
        return \NewMeetings\Crouton::active();
    }

    private function onOurPage(): bool
    {
        if (!function_exists('get_current_screen')) {
            return false;
        }
        $screen = get_current_screen();

        return $screen !== null && $screen->id === $this->pageHook();
    }

    /**
     * From the cached server info only (no HTTP on admin screens): the refresh keeps it for a day.
     */
    private function isAggregator(Query $q): bool
    {
        $info = Services::cache()->get(Refresher::infoKey($q->rootKey()));

        return is_array($info) && ($info['aggregator'] ?? false) === true;
    }

    /**
     * The service bodies of the saved root server for the picker, from the daily cache or one API call.
     *
     * @return array{choices: array<int, string>, error: string, loaded: bool}
     */
    private function loadBodies(Query $q): array
    {
        if ($q->root() === '') {
            return ['choices' => [], 'error' => '', 'loaded' => false];
        }
        $cache = Services::cache();
        $key = Refresher::bodiesKey($q->rootKey());
        $rows = $cache->get($key);
        if (!is_array($rows) || $rows === []) {
            try {
                $rows = Services::api()->serviceBodies($q->root());
            } catch (Throwable $e) {
                return ['choices' => [], 'error' => $e->getMessage(), 'loaded' => false];
            }
            if ($rows === []) {
                return ['choices' => [], 'error' => __('The root server returned no service bodies.', 'new-meetings-bmlt'), 'loaded' => false];
            }
            $cache->set($key, $rows, Refresher::BODIES_TTL);
        }

        $names = [];
        foreach ($rows as $row) {
            $id = is_array($row) ? (int) ($row['id'] ?? 0) : 0;
            if ($id > 0) {
                $names[$id] = trim((string) ($row['name'] ?? ''));
            }
        }
        uasort($names, 'strcasecmp');
        $choices = [];
        foreach ($names as $id => $name) {
            $choices[$id] = ($name === '' ? __('(no name)', 'new-meetings-bmlt') : $name) . ' (' . $id . ')';
        }

        return ['choices' => $choices, 'error' => '', 'loaded' => true];
    }

    /**
     * The read-only status panel's data for the default query: its status entry and the root server's
     * bootstrapped days.
     *
     * @return array<string, mixed>
     */
    private function status(Query $q): array
    {
        $out = ['configured' => $q->root() !== '' && $q->services() !== [], 'has_refresh' => false, 'last_error' => ''];
        if (!$out['configured']) {
            return $out;
        }
        try {
            $state = StateMerger::normalise(Services::stateStore()->read());
        } catch (Throwable $e) {
            return $out;
        }
        $s = $state['status'][$q->key()] ?? null;
        if (!is_array($s)) {
            return $out;
        }
        $diag = is_array($s['diag'] ?? null) ? $s['diag'] : [];
        $fmt = get_option('date_format') . ' ' . get_option('time_format') . ' T';
        $at = static fn (int $ts): string => $ts > 0 ? wp_date($fmt, $ts) : '';

        return [
            'configured' => true,
            'has_refresh' => (int) ($s['last_refresh'] ?? 0) > 0,
            'last_refresh' => $at((int) ($s['last_refresh'] ?? 0)),
            'found' => (int) ($s['found'] ?? 0),
            'last_error' => (string) ($s['last_error'] ?? ''),
            'last_error_at' => $at((int) ($s['last_error_at'] ?? 0)),
            'earliest_new_id' => isset($diag['earliest_new_id']) ? (int) $diag['earliest_new_id'] : null,
            'query_bodies' => array_map('intval', is_array($diag['query_bodies'] ?? null) ? $diag['query_bodies'] : []),
            'cap' => isset($diag['cap']) ? (int) $diag['cap'] : null,
            'aggregator' => !empty($diag['aggregator']),
            'bootstrapped' => array_keys($state['servers'][$q->root()]['bootstrapped'] ?? []),
            'truncated' => array_map('intval', is_array($diag['truncated'] ?? null) ? $diag['truncated'] : []),
            'unknown_services' => Shortcode::unknownServicesText(
                ListResult::unknownFrom($diag['unknown_services'] ?? []),
                $q->root()
            ),
        ];
    }

    /**
     * The outcome of the last Refresh now, from the redirect's query string: [class, message] or null.
     *
     * @return array{0: string, 1: string}|null
     */
    private function refreshNotice(): ?array
    {
        // A settings save redirects back to the page it came from, query string included, plus settings-updated
        // (options.php). After a Refresh now that is ?nm_refresh=..., which describes the refresh, not the save.
        if (!isset($_GET['nm_refresh']) || isset($_GET['settings-updated'])) {
            return null;
        }
        $status = sanitize_key(wp_unslash($_GET['nm_refresh']));
        $found = isset($_GET['nm_found']) ? absint(wp_unslash($_GET['nm_found'])) : 0;

        switch ($status) {
            case ListResult::FRESH:
            case ListResult::CACHED:
                return ['notice-success', sprintf(
                    /* translators: %d: number of new meetings */
                    _n('Refreshed: %d new meeting.', 'Refreshed: %d new meetings.', $found, 'new-meetings-bmlt'),
                    $found
                )];
            case ListResult::AGGREGATOR:
                return ['notice-warning', __('Refreshed, but the root server is an aggregator, which keeps no change log.', 'new-meetings-bmlt')];
            case ListResult::UNCONFIGURED:
                return ['notice-warning', __('Nothing to refresh: set a root server and at least one service body first.', 'new-meetings-bmlt')];
            case ListResult::LOCKED:
                return ['notice-info', __('Another refresh is already running. Try again in a minute.', 'new-meetings-bmlt')];
            case ListResult::STALE:
            case ListResult::EMPTY_AFTER_FAILURE:
                return ['notice-error', __('The refresh failed. The last error is in the status panel; the last good list stays in use.', 'new-meetings-bmlt')];
        }

        return null;
    }
}
