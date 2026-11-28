<?php
/**
 * The crouton page (plan §4 M7, spec §New meetings page) against real crouton 4.3.6, loaded as a plugin with
 * NM_WITH_CROUTON=1 (tests/plugins/crouton).
 *
 * Each test is one request: go_to() a page, fire wp_enqueue_scripts (where crouton scans the content and
 * builds its config, crouton:public/TablePublic.php:221-229), then run the_content. The assertions read what
 * crouton itself produced: the JSON passed to `new Crouton(` in the inline script on crouton-delegate, and
 * the markup its shortcodes print. Crouton's built JS (croutonjs/dist) is not in a git checkout, so nothing
 * here runs crouton's JS; the sandbox harness gives the copy empty dist files for crouton's filemtime() calls.
 *
 * Lists come from the live capture on the frozen capture clock: 21480, 21479, 21430 in region 1155.
 *
 * @group crouton
 */

use NewMeetings\Options;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Wp\Services;

class CroutonPageTest extends WP_UnitTestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';
    private const OTHER = 'https://other.example/main_server';
    private const PAGE = '[new_meetings services="1155" display="full"]';
    private const IDS = '&meeting_ids[]=21480&meeting_ids[]=21479&meeting_ids[]=21430';

    private FixtureApiClient $client;

    /** Crouton's TablePublic and its TableOptions as loaded, restored after each test. */
    private ?object $public = null;
    private ?object $loadedOptions = null;

    /** The content crouton scanned on the last visit, after our Crouton_post_content filter. */
    private ?string $scanned = null;
    /** @var callable|null */
    private $recorder = null;

    public function set_up(): void
    {
        parent::set_up();
        if (!class_exists('Crouton\Controller')) {
            $this->markTestSkipped('needs crouton: run with NM_WITH_CROUTON=1 --group crouton');
        }
        Fixtures::liveOrSkip($this, '_meta.json');
        Services::reset();
        remove_all_filters('new_meetings_crouton_active');
        update_option('timezone_string', 'UTC');
        update_option(Options::OPTION, ['root_server' => self::ROOT, 'services' => [1155], 'recursive' => 1]);
        $this->client = new FixtureApiClient();

        // TablePublic registers bmlt_tabs on itself (TablePublic.php:24-27) and keeps the TableOptions it was
        // built with (14-16), which read bmlt_tabs_options once, when crouton loaded.
        $this->public = $GLOBALS['shortcode_tags']['bmlt_tabs'][0];
        $this->assertInstanceOf('Crouton\TablePublic', $this->public);
        $this->loadedOptions = $this->croutonProperty('crouton');
        $this->croutonSettings(['root_server' => self::ROOT . '/']);

        $this->recorder = function ($content) {
            $this->scanned = $content;

            return $content;
        };
        add_filter('Crouton_post_content', $this->recorder, 99);
    }

    public function tear_down(): void
    {
        if ($this->recorder !== null) {
            remove_filter('Crouton_post_content', $this->recorder, 99);
        }
        if ($this->public !== null && $this->loadedOptions !== null) {
            $this->setCroutonProperty('crouton', $this->loadedOptions);
        }
        unset($_GET['croutonjs-emitter'], $_GET['custom_query']);
        NewMeetingsBmlt::getInstance()->bridge()->reset();
        remove_all_filters('new_meetings_crouton_active');
        Services::reset();
        parent::tear_down();
    }

    /**
     * @return mixed
     */
    private function croutonProperty(string $name)
    {
        $p = new ReflectionProperty($this->public, $name);
        $p->setAccessible(true);

        return $p->getValue($this->public);
    }

    /**
     * @param mixed $value
     */
    private function setCroutonProperty(string $name, $value): void
    {
        $p = new ReflectionProperty($this->public, $name);
        $p->setAccessible(true);
        $p->setValue($this->public, $value);
    }

    /**
     * Save crouton's settings and load them the way crouton does at the start of a request
     * (includes/TableOptions.php:113-176: read, normalise root_server, add defaults).
     *
     * @param array<string, mixed> $saved
     */
    private function croutonSettings(array $saved): void
    {
        update_option('bmlt_tabs_options', $saved);
        $this->setCroutonProperty('crouton', new \Crouton\TableOptions());
    }

    private function page(string $content = self::PAGE): int
    {
        return self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish', 'post_content' => $content]);
    }

    /**
     * One request for $url: fresh services and swap, the scripts crouton enqueues, crouton's scan and config.
     */
    private function visitUrl(string $url): void
    {
        Services::reset();
        Services::useClock(FixedClock::atCapture());
        Services::useApiClient($this->client);
        NewMeetingsBmlt::getInstance()->bridge()->reset();
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_styles'] = null;
        $this->scanned = null;
        $this->go_to($url);
        do_action('wp_enqueue_scripts');
    }

    /**
     * One request in block-theme order (wp-includes/template-canvas.php): the template, the_content included,
     * is rendered before wp_head, so before crouton's scan on wp_enqueue_scripts. Returns the page body.
     *
     * @param array<string, string> $query Raw values (encoded here).
     */
    private function visitBlockTheme(int $postId, array $query = []): string
    {
        Services::reset();
        Services::useClock(FixedClock::atCapture());
        Services::useApiClient($this->client);
        NewMeetingsBmlt::getInstance()->bridge()->reset();
        $GLOBALS['wp_scripts'] = null;
        $GLOBALS['wp_styles'] = null;
        $this->scanned = null;
        $this->go_to(add_query_arg(array_map('rawurlencode', $query), get_permalink($postId)));
        $this->assertSame(0, did_action('wp_enqueue_scripts'), 'block-theme order needs a request before wp_head');
        $html = $this->content();
        do_action('wp_enqueue_scripts');

        return $html;
    }

    /**
     * @param array<string, string> $query Raw values (encoded here).
     */
    private function visit(int $postId, array $query = []): void
    {
        $this->visitUrl(add_query_arg(array_map('rawurlencode', $query), get_permalink($postId)));
    }

    /**
     * The page body: the_content of the post being visited.
     */
    private function content(): string
    {
        return (string) apply_filters('the_content', get_post()->post_content);
    }

    /**
     * The inline script crouton added to crouton-delegate (TablePublic.php:228).
     */
    private function script(): string
    {
        $after = wp_scripts()->get_data('crouton-delegate', 'after');
        $this->assertIsArray($after, 'crouton added no inline script');

        return implode("\n", array_filter($after, 'is_string'));
    }

    /**
     * The config object crouton passes to `new Crouton(` (TablePublic.php:277, 361).
     *
     * @return array<string, mixed>
     */
    private function config(?string $script = null): array
    {
        $script ??= $this->script();
        $this->assertSame(1, preg_match('/crouton = new Crouton\((.*)\); crouton\.(?:render|doHandlebars|searchMap|renderMeetingCount)\(/s', $script, $m), 'no new Crouton( in: ' . $script);
        $config = json_decode($m[1], true);
        $this->assertIsArray($config);

        return $config;
    }

    private function builtInItems(string $html): int
    {
        return substr_count($html, '<li class="new-meetings-item">');
    }

    public function test_swap_enqueues_crouton(): void
    {
        $this->visit($this->page());

        $this->assertTrue(wp_script_is('croutonjs', 'enqueued'));
        $this->assertTrue(wp_script_is('crouton-delegate', 'enqueued'));
        $config = $this->config();
        $this->assertSame(self::IDS, $config['custom_query']);
        $this->assertSame(self::ROOT, $config['root_server']);
        $this->assertFalse($config['force_rootserver_in_querystring']);
        $this->assertStringContainsString('crouton.render();', $this->script());
        // Crouton scanned our tag, with the brackets encoded (TableOptions.php:102 decodes them).
        $this->assertSame('[bmlt_tabs custom_query="&meeting_ids%5B%5D=21480&meeting_ids%5B%5D=21479&meeting_ids%5B%5D=21430"]', $this->scanned);

        // The shortcode prints crouton's own markup, not the built-in list.
        $html = $this->content();
        $this->assertStringContainsString('<div id="bmlt-tabs" class="bmlt-tabs hide"></div>', $html);
        $this->assertSame(0, $this->builtInItems($html));
        $this->assertStringNotContainsString('new-meetings-notice', $html);
    }

    public function test_url_custom_query_overridden(): void
    {
        $page = $this->page();
        $this->croutonSettings(['root_server' => self::ROOT, 'custom_query' => '&services[]=99']);
        $this->visit($page, ['custom_query' => '&services[]=1']);

        // Crouton took the URL value (TableOptions.php:99-100); the filter put the list back.
        $this->assertSame(self::IDS, $this->config()['custom_query']);
    }

    public function test_extra_meetings_cleared(): void
    {
        $page = $this->page();
        $this->croutonSettings(['root_server' => self::ROOT, 'extra_meetings' => ['[12345]', '[23456]']]);

        // Without our page, crouton adds the site's extra meetings (TablePublic.php:527-535).
        $plain = $this->page('[bmlt_tabs service_body_parent="1155"]');
        $this->visit($plain);
        $this->assertSame(['12345', '23456'], $this->config()['extra_meetings']);

        $this->visit($page);
        $this->assertSame([], $this->config()['extra_meetings']);
    }

    public function test_url_root_server_overridden(): void
    {
        $this->visit($this->page(), ['root_server' => 'https://example.org']);

        $config = $this->config();
        $this->assertSame(self::ROOT, $config['root_server']);
        // Crouton computed true from the URL's root (TablePublic.php:547); the filter recomputed it.
        $this->assertFalse($config['force_rootserver_in_querystring']);
    }

    public function test_trailing_slash_root_does_not_force(): void
    {
        // Delta C1: ".../main_server/" (crouton, normalised on load) and ".../main_server" are the same server.
        update_option(Options::OPTION, ['root_server' => self::ROOT . '/', 'services' => [1155], 'recursive' => 1]);
        $this->croutonSettings(['root_server' => self::ROOT . '/']);
        $this->visit($this->page());

        $config = $this->config();
        $this->assertSame(self::ROOT, $config['root_server']);
        $this->assertFalse($config['force_rootserver_in_querystring']);
        $this->assertStringNotContainsString('root_server=', (string) $this->scanned);
    }

    public function test_shortcode_root_differs_from_croutons(): void
    {
        $this->croutonSettings(['root_server' => self::OTHER]);
        $this->visit($this->page());

        $config = $this->config();
        $this->assertSame(self::ROOT, $config['root_server']);
        $this->assertTrue($config['force_rootserver_in_querystring']);
        $this->assertStringStartsWith('[bmlt_tabs root_server="' . self::ROOT . '" custom_query=', (string) $this->scanned);
    }

    public function test_passthrough_reaches_crouton(): void
    {
        $this->visit($this->page('[new_meetings services="1155" display="full" has_areas="1" view_by="city" custom_query="&services[]=7"]'));

        $config = $this->config();
        $this->assertSame('1', $config['has_areas']);
        $this->assertSame('city', $config['view_by']);
        $this->assertSame(self::IDS, $config['custom_query']);
    }

    public function test_details_view_keeps_crouton_query(): void
    {
        $this->visit($this->page(), ['meeting-id' => '21480']);

        $config = $this->config();
        // Crouton's details view (TablePublic.php:356-358), not the first new meeting.
        $this->assertSame('&meeting_ids[]=21480', $config['custom_query']);
        $this->assertStringContainsString('crouton.doHandlebars();', $this->script());
        $this->assertSame('[bmlt_tabs]', $this->scanned);
    }

    public function test_details_root_follows_link_param(): void
    {
        // A widget whose root_server differs from crouton's links with &root_server= (Delta C2).
        $this->visit($this->page(), ['meeting-id' => '21480', 'root_server' => self::OTHER]);

        $config = $this->config();
        $this->assertSame(self::OTHER, $config['root_server']);
        $this->assertTrue($config['force_rootserver_in_querystring']);
        $this->assertSame('&meeting_ids[]=21480', $config['custom_query']);
    }

    public function test_details_no_api_calls(): void
    {
        $this->visit($this->page(), ['meeting-id' => '21480']);
        $this->content();

        $this->assertSame(0, $this->client->callCount());
    }

    public function test_details_content_has_bmlt_handlebar(): void
    {
        $this->visit($this->page(), ['meeting-id' => '21480']);

        $html = $this->content();
        // Crouton's details page (public/default_meeting_details.html via TablePublic.php:239-240, 267).
        $this->assertStringContainsString('<bmlt-handlebar style="display:none;">', $html);
        $this->assertStringContainsString('meeting-details-table', $html);
        $this->assertSame(0, $this->builtInItems($html));
    }

    public function test_widget_link_opens_clicked_meeting(): void
    {
        // Spec's end-to-end check, server half: a widget link leads to a details config for that meeting.
        $page = $this->page();
        update_option(Options::OPTION, ['root_server' => self::ROOT, 'services' => [1155], 'recursive' => 1, 'page_id' => $page]);
        $widgetPost = $this->page('Widget host');
        $this->visit($widgetPost);
        $widget = do_shortcode('[new_meetings services="1155" limit="3"]');
        preg_match_all('/<a href="([^"]+)"/', $widget, $m);
        // Click the second meeting, so showing the first new meeting would fail.
        $href = html_entity_decode($m[1][1] ?? '');
        $this->assertStringContainsString('meeting-id=21479', $href);

        $this->visitUrl($href);
        $this->assertSame($page, get_the_ID());
        $this->assertSame('&meeting_ids[]=21479', $this->config()['custom_query']);
        $this->assertStringContainsString('<bmlt-handlebar', $this->content());
    }

    public function test_empty_state_notice_and_finder(): void
    {
        $this->client->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');
        $this->visit($this->page(), ['custom_query' => '&services[]=1']);

        $this->assertSame('[bmlt_tabs service_body_parent="1155"]', $this->scanned);
        $config = $this->config();
        $this->assertNull($config['custom_query']);
        $this->assertSame(['1155'], $config['service_body']);
        $this->assertTrue($config['recurse_service_bodies']);
        $this->assertSame(self::ROOT, $config['root_server']);

        $html = $this->content();
        $notice = strpos($html, '<div class="new-meetings-notice">No new meetings in the last 30 days</div>');
        $tabs = strpos($html, '<div id="bmlt-tabs"');
        $this->assertIsInt($notice);
        $this->assertIsInt($tabs);
        $this->assertLessThan($tabs, $notice);
    }

    public function test_block_theme_renders_crouton_before_scan(): void
    {
        $html = $this->visitBlockTheme($this->page());

        $this->assertStringContainsString('<div id="bmlt-tabs" class="bmlt-tabs hide"></div>', $html);
        $this->assertSame(0, $this->builtInItems($html));
        // Crouton's later scan sees the same swap and builds the config for that markup.
        $this->assertSame('[bmlt_tabs custom_query="&meeting_ids%5B%5D=21480&meeting_ids%5B%5D=21479&meeting_ids%5B%5D=21430"]', $this->scanned);
        $this->assertTrue(wp_script_is('croutonjs', 'enqueued'));
        $config = $this->config();
        $this->assertSame(self::IDS, $config['custom_query']);
        $this->assertSame([], $config['extra_meetings']);
    }

    public function test_block_theme_empty_state_finder(): void
    {
        $this->client->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');
        $html = $this->visitBlockTheme($this->page());

        $notice = strpos($html, '<div class="new-meetings-notice">No new meetings in the last 30 days</div>');
        $tabs = strpos($html, '<div id="bmlt-tabs"');
        $this->assertIsInt($notice);
        $this->assertIsInt($tabs);
        $this->assertLessThan($tabs, $notice);
        $this->assertSame('[bmlt_tabs service_body_parent="1155"]', $this->scanned);
        $this->assertNull($this->config()['custom_query']);
    }

    public function test_block_theme_details_view(): void
    {
        $html = $this->visitBlockTheme($this->page(), ['meeting-id' => '21479']);

        $this->assertStringContainsString('<bmlt-handlebar', $html);
        $this->assertSame(0, $this->builtInItems($html));
        $this->assertSame('&meeting_ids[]=21479', $this->config()['custom_query']);
    }

    public function test_block_theme_fallbacks(): void
    {
        // Crouton inactive: nothing to swap, before or after the scan.
        add_filter('new_meetings_crouton_active', '__return_false');
        $html = $this->visitBlockTheme($this->page());
        $this->assertSame(3, $this->builtInItems($html));
        $this->assertStringNotContainsString('bmlt-tabs', $html);
        remove_all_filters('new_meetings_crouton_active');
        $this->resetEnqueueCount();

        // A crouton tag earlier in the content wins, as it does in crouton's scan.
        $html = $this->visitBlockTheme($this->page("[bmlt_tabs service_body=\"1163\"]\n\n" . self::PAGE));
        $this->assertSame(3, $this->builtInItems($html));
        $this->assertSame(1, substr_count($html, 'id="bmlt-tabs"'));
    }

    public function test_block_theme_other_post_in_loop_not_swapped(): void
    {
        // The queried page has no shortcode; another post's content rendered on it (a query loop) stays built-in.
        $other = $this->page();
        $this->go_to(get_permalink($this->page('Just a page.')));
        NewMeetingsBmlt::getInstance()->bridge()->reset();
        Services::reset();
        Services::useClock(FixedClock::atCapture());
        Services::useApiClient($this->client);
        $GLOBALS['post'] = get_post($other);
        setup_postdata($GLOBALS['post']);
        $html = (string) apply_filters('the_content', get_post($other)->post_content);
        wp_reset_postdata();

        $this->assertSame(3, $this->builtInItems($html));
        $this->assertStringNotContainsString('bmlt-tabs', $html);
    }

    /**
     * did_action() counts for the whole test; a second block-theme request in one test needs it back at 0.
     */
    private function resetEnqueueCount(): void
    {
        global $wp_actions;
        unset($wp_actions['wp_enqueue_scripts']);
    }

    public function test_fallback_when_not_in_post_content(): void
    {
        // A widget area or template part: crouton never scans it.
        $this->visit($this->page('Just a page.'));
        $html = do_shortcode(self::PAGE);

        $this->assertFalse(wp_script_is('croutonjs', 'enqueued'));
        $this->assertSame(3, $this->builtInItems($html));
        $this->assertStringNotContainsString('bmlt-tabs', $html);

        // The same shortcode in the post content and in a widget: only the content gets crouton.
        $this->visit($this->page());
        $this->assertSame(3, $this->builtInItems(do_shortcode(self::PAGE)));
        $this->assertStringContainsString('id="bmlt-tabs"', $this->content());
    }

    public function test_fallback_when_crouton_inactive(): void
    {
        add_filter('new_meetings_crouton_active', '__return_false');
        $this->visit($this->page());

        $this->assertSame(self::PAGE, $this->scanned, 'the content crouton scans is left alone');
        $this->assertFalse(wp_script_is('croutonjs', 'enqueued'));
        $this->assertSame(3, $this->builtInItems($this->content()));
    }

    public function test_preceding_crouton_tag_falls_back(): void
    {
        $this->visit($this->page("[bmlt_tabs service_body=\"1163\"]\n\n" . self::PAGE));

        $config = $this->config();
        $this->assertSame(['1163'], $config['service_body']);
        $this->assertNull($config['custom_query']);
        $this->assertStringContainsString(self::PAGE, (string) $this->scanned);
        $html = $this->content();
        $this->assertSame(1, substr_count($html, 'id="bmlt-tabs"'));
        $this->assertSame(3, $this->builtInItems($html));
    }

    public function test_preceding_bmlt_handlebar_does_not_block(): void
    {
        $this->visit($this->page("[bmlt_handlebar]{{this.meeting_name}}[/bmlt_handlebar]\n\n" . self::PAGE));

        $this->assertSame(self::IDS, $this->config()['custom_query']);
        $this->assertStringContainsString('id="bmlt-tabs"', $this->content());
    }

    public function test_only_first_full_shortcode_gets_crouton(): void
    {
        $content = "[new_meetings services=\"1155\" limit=\"1\"]\n\n" . self::PAGE . "\n\n" . self::PAGE
            . "\n\n[new_meetings services=\"1155\" display=\"full\" has_areas=\"1\"]";
        $this->visit($this->page($content));

        $this->assertSame(self::IDS, $this->config()['custom_query']);
        $html = $this->content();
        $this->assertSame(1, substr_count($html, 'id="bmlt-tabs"'));
        // The compact widget (1), then the built-in list for the second identical full shortcode (3) and for
        // the other full one (3).
        $this->assertSame(7, $this->builtInItems($html));
        $this->assertLessThan(strpos($html, 'id="bmlt-tabs"'), strpos($html, '<li class="new-meetings-item">'));
        // A second the_content pass (a theme that runs it twice) prints crouton's markup again.
        $this->assertSame(1, substr_count($this->content(), 'id="bmlt-tabs"'));
    }

    public function test_escaped_shortcode_not_swapped(): void
    {
        $this->visit($this->page('[' . self::PAGE . ']'));

        $this->assertFalse(wp_script_is('croutonjs', 'enqueued'));
    }

    public function test_unconfigured_shortcode_not_swapped(): void
    {
        update_option(Options::OPTION, ['root_server' => '', 'services' => []]);
        $this->visit($this->page('[new_meetings display="full"]'));

        $this->assertFalse(wp_script_is('croutonjs', 'enqueued'));
        $this->assertStringContainsString('new-meetings-empty', $this->content());
    }

    public function test_emitter_untouched(): void
    {
        // Crouton's ?croutonjs-emitter= path (TablePublic.php:98-117) builds a config from the URL on
        // plugins_loaded, then exits. Run the same renderTable() call without the exit.
        $emit = function (): array {
            $_GET = ['croutonjs-emitter' => 'js', 'custom_query' => '&services[]=1', 'root_server' => self::OTHER];
            $atts = $_GET;
            unset($atts['croutonjs-emitter']);
            $render = new ReflectionMethod($this->public, 'renderTable');
            $render->setAccessible(true);

            return $this->config($render->invoke($this->public, $atts, JSON_PRETTY_PRINT));
        };

        // No swap in this request.
        $config = $emit();
        $this->assertSame('&services[]=1', $config['custom_query']);
        $this->assertSame(self::OTHER, $config['root_server']);

        // Even with a swap recorded and the page as the current post, the emitter path is left alone.
        $this->visit($this->page());
        $this->assertNotNull(NewMeetingsBmlt::getInstance()->bridge()->swap());
        $config = $emit();
        $this->assertSame('&services[]=1', $config['custom_query']);
        $this->assertSame(self::OTHER, $config['root_server']);
    }

    public function test_config_scoped_to_swapped_post(): void
    {
        $this->visit($this->page());
        $this->assertNotNull(NewMeetingsBmlt::getInstance()->bridge()->swap());

        // Same request state, another post: the filter changes nothing.
        $this->go_to(get_permalink($this->page('Another page')));
        $params = ['custom_query' => '&services[]=1', 'root_server' => self::OTHER, 'extra_meetings' => ['1']];
        $this->assertSame($params, apply_filters('crouton_configuration', $params));
    }

    public function test_multiline_shortcode_not_swapped(): void
    {
        // wpautop puts <br /> into a tag split over lines, so the handler would get other attributes.
        foreach (["\n", "\r\n"] as $eol) {
            $this->visit($this->page('[new_meetings' . $eol . ' display="full"' . $eol . ' services="1155"]'));

            $this->assertNull(NewMeetingsBmlt::getInstance()->bridge()->swap());
            $this->assertFalse(wp_script_is('croutonjs', 'enqueued'), 'no stray crouton assets');
            $this->assertStringNotContainsString('bmlt-tabs', $this->content());
        }
    }

    public function test_shortcode_in_html_comment_not_swapped(): void
    {
        $this->visit($this->page('<!-- ' . self::PAGE . ' -->'));
        $this->assertFalse(wp_script_is('croutonjs', 'enqueued'));

        // A real one after the comment is still swapped.
        $this->visit($this->page('<!-- [new_meetings services="1163" display="full"] -->' . "\n\n" . self::PAGE));
        $this->assertSame(self::IDS, $this->config()['custom_query']);
    }

    public function test_unknown_services_comment_on_crouton_page(): void
    {
        $comment = '<!-- New Meetings BMLT: service body 9999 is not on ' . self::ROOT . ' -->';
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        // List mode.
        $list = $this->page('[new_meetings services="1157,9999" display="full"]');
        $this->visit($list);
        $this->assertSame('&meeting_ids[]=21480&meeting_ids[]=21479', $this->config()['custom_query']);
        $this->assertStringContainsString($comment, $this->content());

        // Finder mode.
        $this->client->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');
        $finder = $this->page('[new_meetings services="1155,9999" display="full"]');
        $this->visit($finder);
        $this->assertNull($this->config()['custom_query']);
        $this->assertStringContainsString($comment, $this->content());

        // Not for visitors.
        wp_set_current_user(0);
        $this->visit($finder);
        $html = $this->content();
        $this->assertStringContainsString('id="bmlt-tabs"', $html);
        $this->assertStringNotContainsString('9999', $html);
    }

    public function test_finder_uses_known_services_only(): void
    {
        $this->client->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');
        $this->visit($this->page('[new_meetings services="9999,1155" display="full"]'));

        $this->assertSame('[bmlt_tabs service_body_parent="1155"]', $this->scanned);
        $this->assertSame(['1155'], $this->config()['service_body']);
    }

    public function test_finder_all_unknown_uses_crouton_settings(): void
    {
        // crouton_version 4.2: an older one is migrated, and its migration empties service_bodies (TableOptions.php:152-160).
        $this->croutonSettings(['root_server' => self::ROOT, 'crouton_version' => '4.2', 'service_bodies' => ['Region,1155,0']]);
        $this->visit($this->page('[new_meetings services="9998,9999" display="full" view_by="city"]'), ['root_server' => self::OTHER]);

        // No parent at all, so crouton uses its saved bodies (TablePublic.php:418-437), on its own root.
        $this->assertSame('[bmlt_tabs view_by="city"]', $this->scanned);
        $config = $this->config();
        $this->assertSame(['1155'], $config['service_body']);
        $this->assertTrue($config['recurse_service_bodies']);
        $this->assertNull($config['custom_query']);
        $this->assertSame(self::ROOT, $config['root_server']);
        $this->assertFalse($config['force_rootserver_in_querystring']);
        $html = $this->content();
        $this->assertStringContainsString('<div class="new-meetings-notice">', $html);
        $this->assertStringContainsString('id="bmlt-tabs"', $html);
    }

    public function test_details_ignores_url_custom_query(): void
    {
        // Q7/N11: crouton lets ?custom_query= replace the details query (TableOptions.php:99-100).
        $page = $this->page();
        $this->visit($page, ['meeting-id' => '21479', 'custom_query' => '&services[]=1']);
        $this->assertSame('&meeting_ids[]=21479', $this->config()['custom_query']);

        // An ID that isn't positive is left to crouton.
        $this->visit($page, ['meeting-id' => 'abc', 'custom_query' => '&services[]=1']);
        $this->assertSame('&services[]=1', $this->config()['custom_query']);
    }
}
