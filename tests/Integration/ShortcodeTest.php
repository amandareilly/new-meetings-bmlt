<?php
/**
 * [new_meetings]: the compact and full layouts, templates, details links, the empty and error states.
 *
 * Lists come from the live capture through FixtureApiClient on the frozen capture clock (new meetings 21480,
 * 21479 and 21430 in region 1155), or from derived fixtures; the real WordPress adapters do the rest.
 */

use NewMeetings\Contracts\ApiClient;
use NewMeetings\Core\NewMeeting;
use NewMeetings\Options;
use NewMeetings\Render\CompactList;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Wp\OptionStateStore;
use NewMeetings\Wp\Services;
use NewMeetings\Wp\TransientCache;

class ShortcodeTest extends WP_UnitTestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    private FixedClock $clock;
    private string $log = '';
    private string $previousLog = '';

    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
        Fixtures::liveOrSkip($this, '_meta.json');
        $this->clock = FixedClock::atCapture();
        update_option('timezone_string', 'UTC');
        update_option('time_format', 'g:i a');
        $this->options([]);
        add_filter('new_meetings_crouton_active', '__return_false');
        wp_dequeue_style('new-meetings');
        wp_deregister_style('new-meetings');
        wp_dequeue_script('new-meetings-popup');
        wp_deregister_script('new-meetings-popup');
        $this->log = (string) tempnam(sys_get_temp_dir(), 'nm-log');
        $this->previousLog = (string) ini_get('error_log');
        ini_set('error_log', $this->log);
    }

    public function tear_down(): void
    {
        ini_set('error_log', $this->previousLog);
        @unlink($this->log);
        remove_filter('new_meetings_crouton_active', '__return_false');
        remove_all_filters('new_meetings_crouton_active');
        Services::reset();
        parent::tear_down();
    }

    /**
     * @param array<string, mixed> $over
     */
    private function options(array $over): void
    {
        update_option(Options::OPTION, $over + ['root_server' => self::ROOT, 'services' => [1155], 'recursive' => 1]);
    }

    /**
     * Render a shortcode as a new request: fresh services on $client (the live capture by default).
     */
    private function render(string $atts = '', ?ApiClient $client = null): string
    {
        Services::reset();
        Services::useClock($this->clock);
        Services::useApiClient($client ?? new FixtureApiClient());

        return do_shortcode('[new_meetings ' . $atts . ']');
    }

    /**
     * A client that lets $edit change the GetSearchResults rows the finder asks for by ID.
     *
     * @param callable(array<int, array<string, mixed>>): array<int, array<string, mixed>> $edit
     */
    private function editingRows(callable $edit): ApiClient
    {
        $inner = new FixtureApiClient();

        return new class ($inner, $edit) implements ApiClient {
            /** @var callable */
            private $edit;

            public function __construct(private FixtureApiClient $inner, callable $edit)
            {
                $this->edit = $edit;
            }

            public function get(string $root, string $switcher, array $params): array
            {
                $data = $this->inner->get($root, $switcher, $params);
                if ($switcher === 'GetSearchResults' && isset($params['meeting_ids[]'])) {
                    return ($this->edit)($data);
                }

                return $data;
            }
        };
    }

    /**
     * @param array<string, string> $fields Merged into the row of $id.
     */
    private function withFields(int $id, array $fields): ApiClient
    {
        return $this->editingRows(static function (array $rows) use ($id, $fields): array {
            foreach ($rows as &$row) {
                if ((int) $row['id_bigint'] === $id) {
                    $row = $fields + $row;
                }
            }

            return $rows;
        });
    }

    /**
     * The text of each list item, in order.
     *
     * @return string[]
     */
    private function items(string $html): array
    {
        preg_match_all('#<li class="new-meetings-item">(.*?)</li>#s', $html, $m);

        return array_map(static fn (string $s): string => trim((string) preg_replace('/\s+/', ' ', wp_strip_all_tags($s))), $m[1]);
    }

    public function test_compact_fields(): void
    {
        $html = $this->render('services="1155"');

        $this->assertSame(
            [
                'Hang in There Wednesday 9:00 am Golden Hill Central Area New since Nov 10',
                'Hang in There Wednesday 9:00 am Golden Hill Central Area New since Nov 10',
                'The Chatterbox Tuesday 6:00 pm Poway North County Inland Area New since Oct 24',
            ],
            $this->items($html)
        );
        $this->assertStringContainsString('<div class="new-meetings new-meetings-compact">', $html);
        $this->assertStringNotContainsString('<a ', $html, 'no crouton: no link');
    }

    public function test_virtual_label(): void
    {
        $html = $this->render('services="1155" show_area="0"', $this->withFields(21430, ['venue_type' => '2']));
        $this->assertSame('The Chatterbox Tuesday 6:00 pm Virtual New since Oct 24', $this->items($html)[2]);
        $this->assertStringNotContainsString('Poway', $html);

        // Hybrid (venue_type 3) still shows its city.
        Options::bumpGeneration();
        $html = $this->render('services="1155" show_area="0"', $this->withFields(21430, ['venue_type' => '3']));
        $this->assertSame('The Chatterbox Tuesday 6:00 pm Poway New since Oct 24', $this->items($html)[2]);
    }

    public function test_limit_and_see_all(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish', 'post_title' => 'New meetings']);
        $this->options(['limit' => 2, 'page_id' => $page]);

        $html = $this->render('');
        $this->assertCount(2, $this->items($html), 'the limit option');
        $this->assertStringContainsString('<a href="' . esc_url(get_permalink($page)) . '">See all new meetings</a>', $html);

        $html = $this->render('limit="1"');
        $this->assertCount(1, $this->items($html), 'the limit attribute beats the option');

        $html = $this->render('limit="0"');
        $this->assertCount(3, $this->items($html), '0 = all');
        $this->assertStringContainsString('See all new meetings', $html);

        $this->options(['limit' => 2]);
        $this->assertStringNotContainsString('See all', $this->render(''), 'no page and no more_link: no link');
    }

    public function test_more_link_overrides_page(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $this->options(['page_id' => $page]);

        $html = $this->render('more_link="/area-new-meetings/"');
        $this->assertStringContainsString('<a href="/area-new-meetings/">See all new meetings</a>', $html);
        $this->assertStringNotContainsString(get_permalink($page), $html);

        $html = $this->render('more_link="javascript:alert(1)"');
        $this->assertStringNotContainsString('javascript:', $html);
        $this->assertStringContainsString(esc_url(get_permalink($page)), $html, 'a refused more_link falls back to the page');
    }

    public function test_show_area_prints_service_body_name(): void
    {
        $html = $this->render('services="1155" show_area="1"');
        $this->assertStringContainsString('<span class="new-meetings-area">Central Area</span>', $html);
        $this->assertStringContainsString('<span class="new-meetings-area">North County Inland Area</span>', $html);
        $this->assertSame(3, substr_count($html, 'class="new-meetings-area"'));
    }

    public function test_show_area_auto_regional_shows(): void
    {
        $html = $this->render('services="1155"');

        $this->assertSame(3, substr_count($html, 'class="new-meetings-area"'), 'meetings of child areas: show the area');
    }

    public function test_show_area_auto_area_hides(): void
    {
        $html = $this->render('services="1157"');

        $this->assertSame(['Hang in There Wednesday 9:00 am Golden Hill New since Nov 10', 'Hang in There Wednesday 9:00 am Golden Hill New since Nov 10'], $this->items($html));
        $this->assertStringNotContainsString('Central Area', $html);
    }

    public function test_show_area_explicit_overrides_auto(): void
    {
        $this->assertStringNotContainsString('class="new-meetings-area"', $this->render('services="1155" show_area="0"'));
        $this->assertSame(2, substr_count($this->render('services="1157" show_area="1"'), 'class="new-meetings-area"'));

        // The option applies when the attribute is missing.
        $this->options(['show_area' => '0']);
        $this->assertStringNotContainsString('class="new-meetings-area"', $this->render('services="1155"'));
        $this->options(['show_area' => '1']);
        $this->assertSame(2, substr_count($this->render('services="1157"'), 'class="new-meetings-area"'));
    }

    public function test_template_tokens_weekday_start_time_new_since(): void
    {
        $this->options(['compact_template' => '<b>{{meeting_name}}</b>|{{weekday}}|{{start_time}}|{{new_since}}|{{new_since_text}}|{{location_municipality}}|{{service_body_name}}|{{nope}}|{{ weekday }}']);

        $this->assertSame(
            [
                'Hang in There|Wednesday|9:00 am|Nov 10|New since Nov 10|Golden Hill|Central Area||Wednesday',
                'Hang in There|Wednesday|9:00 am|Nov 10|New since Nov 10|Golden Hill|Central Area||Wednesday',
                'The Chatterbox|Tuesday|6:00 pm|Oct 24|New since Oct 24|Poway|North County Inland Area||Tuesday',
            ],
            $this->items($this->render(''))
        );
        $this->assertStringContainsString('<b>Hang in There</b>', $this->render(''));

        // The time follows the site's time format, with no time zone conversion; the badge text is the attribute's.
        update_option('time_format', 'H:i');
        update_option('timezone_string', 'America/Los_Angeles');
        $this->options(['compact_template' => '{{start_time}} {{badge_text}} {{new_since_text}}']);
        $this->assertSame('09:00 Fresh Fresh since Nov 9', $this->items($this->render('badge_text="Fresh" limit="1"'))[0]);
    }

    public function test_new_since_site_timezone(): void
    {
        // Meeting 21480 was first published on 2026-11-10 00:12:25 UTC: still Nov 9 in Los Angeles.
        update_option('timezone_string', 'America/Los_Angeles');
        $this->assertStringContainsString('New since Nov 9', $this->items($this->render(''))[0]);

        update_option('timezone_string', 'UTC');
        $this->assertStringContainsString('New since Nov 10', $this->items($this->render(''))[0]);

        update_option('timezone_string', 'Pacific/Auckland');
        $this->assertStringContainsString('New since Nov 10', $this->items($this->render(''))[0]);
    }

    public function test_badge_text_max_length(): void
    {
        $html = $this->render('badge_text="' . str_repeat('y', 45) . '" limit="1"');

        $this->assertStringContainsString(str_repeat('y', 30) . ' since Nov 10', $html);
        $this->assertStringNotContainsString(str_repeat('y', 31), $html);
    }

    public function test_aggregator_server_renders_empty_text(): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', [], 'derived/server-info-aggregator.json');
        $html = $this->render('', $client);

        $this->assertSame([], $this->items($html));
        $this->assertStringContainsString('No new meetings in the last 30 days', $html);
        $this->assertSame([], $client->callsTo('GetChanges'));
        $this->assertSame([], $client->callsTo('GetSearchResults'));
        $this->assertStringNotContainsString('aggregator', $html, 'only users who manage settings get the hint');

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $this->assertStringContainsString('aggregator', $this->render('', (new FixtureApiClient())->route('GetServerInfo', [], 'derived/server-info-aggregator.json')));
    }

    public function test_empty_text_default_uses_days(): void
    {
        $empty = fn (): FixtureApiClient => (new FixtureApiClient())->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');

        $this->assertStringContainsString('No new meetings in the last 30 days', $this->render('', $empty()));
        $this->assertStringContainsString('No new meetings in the last 14 days', $this->render('days="14"', $empty()));
        $this->assertStringContainsString('No new meetings in the last 1 day<', $this->render('days="1"', $empty()));

        $this->options(['empty_text' => 'Nothing new here']);
        $this->assertStringContainsString('Nothing new here', $this->render('', $empty()));

        // {days} in a custom text becomes the day count, from the setting or the shortcode.
        $this->options(['empty_text' => 'None in the last {days} days', 'days' => 60]);
        $this->assertStringContainsString('None in the last 60 days', $this->render('', $empty()));
        $this->assertStringContainsString('None in the last 14 days', $this->render('days="14"', $empty()));
        $this->assertStringContainsString('Only 7 days: 7', $this->render('days="7" empty_text="Only {days} days: {days}"', $empty()));
        $this->assertStringContainsString('Quiet month', $this->render('empty_text="Quiet month"', $empty()));
        $this->assertStringNotContainsString('<b>', $this->render('empty_text="&lt;b&gt;x"', $empty()));
    }

    public function test_full_without_crouton_no_limit(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $this->options(['limit' => 1, 'page_id' => $page]);

        $html = $this->render('display="full"');

        $this->assertCount(3, $this->items($html), 'the built-in list shows every new meeting');
        $this->assertStringContainsString('new-meetings-full', $html);
        $this->assertStringNotContainsString('See all', $html);
        $this->assertCount(1, $this->items($this->render('display="compact"')));
    }

    public function test_name_links_with_crouton_and_none_without(): void
    {
        update_option(\NewMeetings\Crouton::OPTION, ['root_server' => self::ROOT . '/', 'meeting_details_href' => 'https://example.org/meetings/']);

        $this->assertStringNotContainsString('<a ', $this->render('limit="1"'), 'crouton inactive');

        add_filter('new_meetings_crouton_active', '__return_true', 20);
        $html = $this->render('limit="1"');
        $this->assertStringContainsString('<a href="https://example.org/meetings/?meeting-id=21480">Hang in There</a>', $html);

        // Another server: the link carries it, because crouton's details view drops the page's attributes.
        $html = $this->render('limit="1" root_server="https://other.example.org/main_server/"');
        // esc_url/kses write "&" in attributes as &#038; or &amp; depending on the WordPress version; both are valid.
        $this->assertMatchesRegularExpression('~meeting-id=21480&(?:#038|amp);root_server=https%3A%2F%2Fother\.example\.org%2Fmain_server"~', $html);

        // Blank hrefs: the New meetings page.
        update_option(\NewMeetings\Crouton::OPTION, ['root_server' => self::ROOT]);
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish', 'post_name' => 'new-meetings']);
        $this->options(['page_id' => $page]);
        $this->assertStringContainsString('<a href="' . esc_url(get_permalink($page) . '&meeting-id=21480') . '">', $this->render('limit="1"'));
    }

    public function test_template_href_gets_the_link(): void
    {
        update_option(\NewMeetings\Crouton::OPTION, ['root_server' => self::ROOT, 'meeting_details_href' => '/meetings/']);
        add_filter('new_meetings_crouton_active', '__return_true', 20);
        $this->options(['compact_template' => '<a href="{{details_url}}">{{meeting_name}}</a> <a href=\'{{details_url}}\'>2</a>']);

        $html = $this->render('limit="1"');

        $this->assertStringContainsString('<a href="/meetings/?meeting-id=21480">Hang in There</a>', $html);
        $this->assertStringContainsString('<a href="/meetings/?meeting-id=21480">2</a>', $html);
    }

    public function test_template_relative_href_stays_relative(): void
    {
        $this->options(['compact_template' => '<a href="meetings/{{id_bigint}}">a</a><a href="/m/{{id_bigint}}?x=1&y=2">b</a><a href="#top">c</a><img src="logo.png">']);

        $html = $this->render('limit="1"');

        $this->assertStringContainsString('<a href="meetings/21480">a</a>', $html);
        $this->assertMatchesRegularExpression('~<a href="/m/21480\?x=1&(?:#0?38|amp);y=2">b</a>~', $html);
        $this->assertStringContainsString('<a href="#top">c</a>', $html);
        $this->assertStringContainsString('<img src="logo.png"', $html);
    }

    public function test_template_escapes(): void
    {
        $hostile = $this->hostile();
        $this->options(['compact_template' => '<a href="{{comments}}">link</a> <a href="{{virtual_meeting_link}}">v</a> <a href="https://example.org/?q={{meeting_name}}">q</a>'
            . '<p title="{{meeting_name}}">{{meeting_name}} {{location_text}} {{location_municipality}} {{comments}} [{{virtual_meeting_link}}]</p>']);

        $html = $this->render('limit="0"', $hostile);

        foreach (['<script', '<svg', '<img', '</style', '<b>Sons', 'href="javascript', 'href="data:'] as $bad) {
            $this->assertStringNotContainsString($bad, $html, $bad);
        }
        $this->assertDoesNotMatchRegularExpression('/<[a-z][^>]*\son[a-z]+\s*=/i', $html, 'no event handler attribute on any tag');
        preg_match_all('/href="([^"]*)"/', $html, $links);
        foreach ($links[1] as $href) {
            $this->assertMatchesRegularExpression('#^(https?://example\.org/\?q=[^:]*)?$#', $href, 'every href is empty or the safe one');
        }
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;Evil &quot;Meeting&quot; &amp; &lt;b&gt;Sons&lt;/b&gt;', $html, 'a value is text, not markup');
        $this->assertStringContainsString('<p title="&lt;script&gt;', $html, 'quotes in a value can\'t leave an attribute');
        $this->assertSame(3, substr_count($html, 'Evil'), 'the name is placed three times (link, title, text); the comment\'s {{meeting_name}} is not substituted again');
        $this->assertStringContainsString('{{meeting_name}}', $html, 'the comment text is kept as text');
        $this->assertStringContainsString('[]', $html, 'a javascript: link in text is empty');
    }

    public function test_hostile_row_builtin_item_escaped(): void
    {
        $html = $this->render('limit="0" show_area="1"', $this->hostile());

        foreach (['<script', '<svg', '<img'] as $bad) {
            $this->assertStringNotContainsString($bad, $html, $bad);
        }
        $this->assertDoesNotMatchRegularExpression('/<[a-z][^>]*\son[a-z]+\s*=/i', $html);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt;Evil', $html);
    }

    public function test_kses_after_substitution(): void
    {
        // Options::get() already runs the stored template through kses; the renderer must not rely on that, so
        // it is called here with a template that never went through the option.
        $template = '<p class="x" style="color:red">{{meeting_name}}</p><script>alert(9)</script>'
            . '<img src="x" onerror="alert(1)"><iframe src="https://evil.example/"></iframe><a href="javascript:alert(2)">j</a><a href="https://example.org/x" onclick="alert(3)">ok</a>';

        $html = (new \NewMeetings\Render\Template())->render($template, ['weekday' => 'Monday'], ['meeting_name' => '<i>Name</i>']);

        foreach (['<script', 'onerror', '<iframe', 'javascript:', 'onclick'] as $bad) {
            $this->assertStringNotContainsString($bad, $html, $bad);
        }
        $this->assertStringContainsString('<p class="x" style="color:red">&lt;i&gt;Name&lt;/i&gt;</p>', $html, 'allowed markup stays, the value is text');
        $this->assertStringContainsString('<a href="https://example.org/x">ok</a>', $html);

        // And through the shortcode, with the template saved as an option.
        $this->options(['compact_template' => $template]);
        $html = $this->render('limit="1"');
        $this->assertStringNotContainsString('<script', $html);
        $this->assertStringContainsString('<p class="x" style="color:red">Hang in There</p>', $html);
    }

    public function test_css_inline(): void
    {
        $this->options(['custom_css' => '.new-meetings-name { color: #c00; }']);

        $this->render('limit="1"');
        $this->render('limit="1"');

        $this->assertTrue(wp_style_is('new-meetings', 'enqueued'));
        $this->assertSame(['.new-meetings-name { color: #c00; }'], wp_styles()->get_data('new-meetings', 'after'), 'added once, however many shortcodes');
        $this->assertStringContainsString('css/new-meetings.css', (string) wp_styles()->registered['new-meetings']->src);
    }

    public function test_failure_shows_last_good(): void
    {
        $q = Options::query(Options::get());
        $this->assertCount(3, $this->items($this->render('')));

        // The list transient expires and the server is down: the last good list is still shown.
        delete_transient(TransientCache::PREFIX . \NewMeetings\Core\ListService::listKey($q, 1));
        $down = (new FixtureApiClient())->failAll();
        $html = $this->render('', $down);

        $this->assertCount(3, $this->items($html));
        $this->assertStringContainsString('Hang in There', $html);
        $this->assertStringContainsString('Simulated outage', (new OptionStateStore())->readFromDb()['status'][$q->key()]['last_error']);
        $this->assertStringNotContainsString('Simulated', $html, 'visitors never see the error');

        // No last good list for another query: empty text.
        $html = $this->render('services="1157"', (new FixtureApiClient())->failAll());
        $this->assertSame([], $this->items($html));
        $this->assertStringContainsString('No new meetings in the last 30 days', $html);
    }

    public function test_missing_setup_hint_for_admins_only(): void
    {
        $this->options(['root_server' => '', 'services' => []]);

        $visitor = $this->render('');
        $this->assertStringContainsString('No new meetings in the last 30 days', $visitor);
        $this->assertStringNotContainsString('set a root server', $visitor);

        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));
        $admin = $this->render('');
        $this->assertStringContainsString('set a root server and at least one service body', $admin);
        $this->assertStringContainsString('No new meetings in the last 30 days', $admin);

        wp_set_current_user(self::factory()->user->create(['role' => 'editor']));
        $this->assertStringNotContainsString('set a root server', $this->render(''));
    }

    public function test_unknown_service_comment_for_admins(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'administrator']));

        // A known body and one the server lacks: the known body's meetings, plus the comment.
        $html = $this->render('services="1157,9999"');
        $this->assertCount(2, $this->items($html));
        $this->assertStringContainsString('<!-- New Meetings BMLT: service body 9999 is not on https://bmlt.wszf.org/main_server -->', $html);
        $this->assertFalse(get_transient('new_meetings_fail_' . (new \NewMeetings\Core\Query(self::ROOT, [1], true, 30, 12))->rootKey()), 'no failure transient');

        // Only unknown bodies: empty_text, plus the comment (plural).
        $html = $this->render('services="9998,9999"');
        $this->assertSame([], $this->items($html));
        $this->assertStringContainsString('No new meetings in the last 30 days', $html);
        $this->assertStringContainsString('<!-- New Meetings BMLT: service bodies 9998, 9999 are not on https://bmlt.wszf.org/main_server -->', $html);

        // Known bodies only: no comment.
        $this->assertStringNotContainsString('<!--', $this->render('services="1157"'));
    }

    public function test_unknown_service_comment_escaped(): void
    {
        $comment = \NewMeetings\Shortcode::unknownServicesComment([9999], 'https://example.org/a--><script>x</script>');
        $this->assertStringStartsWith('<!-- ', $comment);
        $this->assertStringEndsWith(' -->', $comment);
        $inner = substr($comment, 5, -4);
        $this->assertStringNotContainsString('--', $inner, 'nothing can close the comment early');
        $this->assertStringNotContainsString('<', $inner);
        $this->assertStringNotContainsString('>', $inner);
    }

    public function test_unknown_service_comment_hidden_from_non_admins(): void
    {
        foreach ([0, self::factory()->user->create(['role' => 'editor'])] as $user) {
            wp_set_current_user($user);
            $html = $this->render('services="1157,9999"');
            $this->assertCount(2, $this->items($html), 'the known body still lists');
            $this->assertStringNotContainsString('<!--', $html);
            $this->assertStringNotContainsString('9999', $html);
        }
    }

    public function test_contributor_root_server_private_refused(): void
    {
        wp_set_current_user(self::factory()->user->create(['role' => 'contributor']));
        $sent = 0;
        add_filter('http_api_curl', static function () use (&$sent) {
            $sent++;
        });

        foreach (['http://127.0.0.1/main_server', 'http://10.0.0.1/main_server', 'http://192.168.1.10/main_server', 'http://localhost/main_server'] as $root) {
            // The real WpApiClient: a Contributor's root_server attribute reaches wp_safe_remote_get, which refuses it.
            Services::reset();
            Services::useClock($this->clock);
            $html = do_shortcode('[new_meetings root_server="' . $root . '" services="1155"]');

            $this->assertSame([], $this->items($html), $root);
            $this->assertStringContainsString('No new meetings in the last 30 days', $html, $root);
            $this->assertStringNotContainsString('valid URL', $html, 'the error is not shown to visitors');
        }
        $this->assertSame(0, $sent, 'no request was sent');
        $this->assertStringContainsString('valid URL', (string) file_get_contents($this->log), 'the refusal is logged');
    }

    /**
     * Meeting 21430's search row with HTML and script payloads in its fields (derived/hostile-row.json).
     */
    private function hostile(): ApiClient
    {
        $row = Fixtures::load('derived/hostile-row.json')[0];
        unset($row['id_bigint']);

        return $this->withFields(21430, $row);
    }

    /**
     * The popup data block of $html, decoded.
     *
     * @return array<string, array<string, mixed>>
     */
    private function popupData(string $html): array
    {
        $this->assertSame(1, preg_match('#<script type="application/json" class="new-meetings-popup-data">(.*?)</script>#s', $html, $m), 'no popup data');
        $data = json_decode($m[1], true);
        $this->assertIsArray($data);

        return $data;
    }

    /**
     * Fixture meetings 21480 and 21479 (published three minutes apart) as one meeting on two days.
     *
     * @param array<string, string> $second Extra fields of 21479.
     */
    private function sameMeeting(array $second = []): ApiClient
    {
        return $this->editingRows(static function (array $rows) use ($second): array {
            foreach ($rows as &$row) {
                if (in_array((int) $row['id_bigint'], [21480, 21479], true)) {
                    $same = [
                        'meeting_name' => 'Sunset Group', 'start_time' => '17:00:00', 'duration_time' => '01:00:00', 'venue_type' => '1',
                        'service_body_bigint' => '1165', 'location_street' => '100 Example St', 'location_municipality' => 'Example City',
                        'virtual_meeting_link' => '', 'phone_meeting_number' => '', 'comments' => '', 'location_info' => '',
                    ];
                    $row = (int) $row['id_bigint'] === 21480
                        ? ['weekday_tinyint' => '2'] + $same + $row
                        : $second + ['weekday_tinyint' => '4'] + $same + $row;
                }
            }

            return $rows;
        });
    }

    public function test_repeats_show_once(): void
    {
        $html = $this->render('services="1155" popup="1"', $this->sameMeeting(['comments' => 'Speaker meeting']));
        $items = $this->items($html);
        $this->assertCount(2, $items);
        $this->assertStringContainsString('Monday, Wednesday 5:00 pm Example City', $items[0]);
        $data = $this->popupData($html);
        $this->assertSame([21480, 21430], array_keys($data));
        $this->assertSame('Monday, Wednesday 5:00 pm – 6:00 pm', $data['21480']['when']);
        $this->assertSame('Wednesday: Speaker meeting', $data['21480']['comments']);
    }

    public function test_repeats_count_once_for_the_limit_and_can_be_turned_off(): void
    {
        $this->assertStringContainsString('The Chatterbox', implode('|', $this->items($this->render('services="1155" limit="2"', $this->sameMeeting()))));
        $this->assertCount(3, $this->items($this->render('services="1155" combine="0"', $this->sameMeeting())));
        $this->options(['combine' => 0]);
        $this->assertCount(3, $this->items($this->render('services="1155"', $this->sameMeeting())));
    }

    /**
     * @dataProvider dayTexts
     *
     * @param int[] $days BMLT weekdays, 1 = Sunday.
     */
    public function test_day_texts(string $expected, array $days, int $startOfWeek = 0): void
    {
        update_option('start_of_week', $startOfWeek);
        $members = array_map(static fn (int $d): NewMeeting => new NewMeeting($d, 1796600000, ['weekday_tinyint' => (string) $d]), $days);
        $this->assertSame($expected, (new CompactList())->tokens($members[0]->withMembers($members), [])['weekday']);
    }

    /**
     * @return array<int, array<int, mixed>>
     */
    public static function dayTexts(): array
    {
        return [
            ['Thursday', [5]],
            ['Daily', [7, 6, 5, 4, 3, 2, 1]],
            ['Monday to Friday', [6, 5, 4, 3, 2]],
            ['Friday to Monday', [1, 2, 6, 7]],
            ['Saturday, Sunday', [1, 7], 1],
            ['Sunday, Saturday', [1, 7]],
            ['Monday, Wednesday, Friday', [6, 2, 4]],
        ];
    }

    public function test_popup_off_by_default(): void
    {
        $html = $this->render('services="1155"');

        $this->assertStringNotContainsString('data-nm-meeting', $html);
        $this->assertStringNotContainsString('new-meetings-popup-data', $html);
        $this->assertFalse(wp_script_is('new-meetings-popup', 'enqueued'));
    }

    public function test_popup_setting_and_attribute(): void
    {
        $this->options(['popup' => 1]);
        $html = $this->render('services="1155"');
        $this->assertSame(3, substr_count($html, 'data-nm-meeting="'));
        $this->assertTrue(wp_script_is('new-meetings-popup', 'enqueued'));
        $this->assertSame(['21480', '21479', '21430'], array_map('strval', array_keys($this->popupData($html))));

        // popup="0" turns it off for one shortcode; popup="1" turns it on when the setting is off.
        $this->assertStringNotContainsString('data-nm-meeting', $this->render('services="1155" popup="0"'));
        $this->options([]);
        $this->assertStringContainsString('data-nm-meeting="21480"', $this->render('services="1155" popup="1"'));
        // The data covers only the meetings shown.
        $this->assertSame(['21480'], array_map('strval', array_keys($this->popupData($this->render('services="1155" popup="1" limit="1"')))));
    }

    public function test_popup_without_crouton_uses_buttons(): void
    {
        $html = $this->render('services="1155" popup="1" limit="1"');

        $this->assertStringContainsString('<button type="button" class="new-meetings-open" data-nm-meeting="21480" aria-haspopup="dialog">Hang in There</button>', $html);
        $this->assertStringNotContainsString('<a ', $html);
        $this->assertArrayNotHasKey('details', $this->popupData($html)['21480'], 'no crouton: no details link');
    }

    public function test_popup_with_crouton_keeps_the_link(): void
    {
        update_option(\NewMeetings\Crouton::OPTION, ['root_server' => self::ROOT . '/', 'meeting_details_href' => 'https://example.org/meetings/']);
        add_filter('new_meetings_crouton_active', '__return_true', 20);
        $html = $this->render('services="1155" popup="1" limit="1"');

        $this->assertStringContainsString('<a href="https://example.org/meetings/?meeting-id=21480" data-nm-meeting="21480" aria-haspopup="dialog">Hang in There</a>', $html);
        $this->assertSame('https://example.org/meetings/?meeting-id=21480', $this->popupData($html)['21480']['details']);
    }

    public function test_popup_fields(): void
    {
        $html = $this->render('services="1155" popup="1"');
        $m = $this->popupData($html)['21430'];

        $this->assertSame('The Chatterbox', $m['name']);
        $this->assertSame('Tuesday 6:00 pm – 7:00 pm', $m['when']);
        $this->assertSame('New since Oct 24', $m['since']);
        $this->assertSame('North County Inland Area', $m['area']);
        $this->assertSame(['13939 Poway Rd. Suite 11', 'Poway, CA 92064'], $m['address']);
        $this->assertSame('upstairs', $m['info']);
        $this->assertSame('https://www.google.com/maps/dir/?api=1&destination=32.9559128%2C-117.0291593', $m['directions']);
        $this->assertArrayNotHasKey('virtual', $m);
    }

    public function test_popup_virtual_meeting(): void
    {
        $client = $this->withFields(21430, [
            'venue_type' => '2',
            'virtual_meeting_link' => 'https://zoom.example/j/123',
            'virtual_meeting_additional_info' => 'Passcode: 1',
            'phone_meeting_number' => '+1 555 0100',
            'location_municipality' => "San   Marcos \t 92069",
        ]);
        $m = $this->popupData($this->render('services="1155" popup="1"', $client))['21430'];

        $this->assertSame('https://zoom.example/j/123', $m['virtual']);
        $this->assertSame('Passcode: 1', $m['virtual_info']);
        $this->assertSame('+1 555 0100', $m['phone']);
        foreach (['address', 'directions', 'info', 'place'] as $key) {
            $this->assertArrayNotHasKey($key, $m, "virtual only: no $key");
        }

        // Hybrid keeps the address; repeated spaces in a field collapse to one.
        Options::bumpGeneration();
        $m = $this->popupData($this->render('services="1155" popup="1"', $this->withFields(21430, ['venue_type' => '3', 'location_municipality' => "San   Marcos \t 92069"])))['21430'];
        $this->assertSame('San Marcos 92069, CA 92064', $m['address'][1]);
    }

    public function test_popup_data_is_safe(): void
    {
        $client = $this->withFields(21430, [
            'meeting_name' => '</script><script>alert(1)</script>',
            'comments' => "<img src=x onerror=alert(1)> & 'quotes' \"too\"",
            'virtual_meeting_link' => 'javascript:alert(1)',
            'latitude' => 'nope',
        ]);
        $html = $this->render('services="1155" popup="1"', $client);

        $this->assertSame(1, substr_count($html, '</script>'), 'only the data block itself ends a script');
        $this->assertStringNotContainsString('<script>alert', $html);
        $this->assertStringNotContainsString('<img', $html);
        $m = $this->popupData($html)['21430'];
        $this->assertSame('</script><script>alert(1)</script>', $m['name'], 'the text survives as text');
        $this->assertArrayNotHasKey('virtual', $m, 'only http(s) links');
        $this->assertArrayNotHasKey('directions', $m, 'no directions without real coordinates');
    }

    public function test_popup_template_elements(): void
    {
        $this->options(['popup' => 1, 'compact_template' => '<a href="#" data-nm-meeting="{{id_bigint}}">{{meeting_name}}</a>']);
        $html = $this->render('services="1155" limit="1"');

        // WordPress 7.2 changed the order in which kses writes attributes, so read them one by one.
        $this->assertStringContainsString('>Hang in There</a>', $html);
        $link = new \WP_HTML_Tag_Processor($html);
        $this->assertTrue($link->next_tag('a'));
        $this->assertSame('#', $link->get_attribute('href'));
        $this->assertSame('21480', $link->get_attribute('data-nm-meeting'), 'kses keeps data- attributes');
        $this->assertArrayHasKey('21480', $this->popupData($html));
    }

    public function test_asset_versions_follow_the_files(): void
    {
        $this->options(['popup' => 1]);
        $this->render('services="1155"');

        $this->assertMatchesRegularExpression('/^' . preg_quote(NEW_MEETINGS_VERSION, '/') . '\.\d+$/', (string) wp_styles()->registered['new-meetings']->ver);
        $this->assertMatchesRegularExpression('/^' . preg_quote(NEW_MEETINGS_VERSION, '/') . '\.\d+$/', (string) wp_scripts()->registered['new-meetings-popup']->ver);
    }
}
