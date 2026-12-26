<?php
/**
 * Options: defaults, the register_setting() sanitizer and the typed read (build plan §3.1).
 */

use NewMeetings\Options;
use NewMeetings\Wp\Services;

class OptionsTest extends WP_UnitTestCase
{
    public function set_up(): void
    {
        parent::set_up();
        Services::reset();
        delete_option(Options::OPTION);
        global $wp_settings_errors;
        $wp_settings_errors = [];
    }

    /**
     * @return string[]
     */
    private function errorCodes(): array
    {
        global $wp_settings_errors;

        return array_column((array) $wp_settings_errors, 'code');
    }

    public function test_defaults(): void
    {
        $d = Options::defaults();
        $this->assertSame('', $d['root_server']);
        $this->assertSame([], $d['services']);
        $this->assertSame(1, $d['recursive']);
        $this->assertSame(30, $d['days']);
        $this->assertSame(12, $d['dormancy_months']);
        $this->assertSame(5, $d['limit']);
        $this->assertSame(60, $d['cache_minutes']);
        $this->assertSame('New', $d['badge_text']);
        $this->assertSame('', $d['empty_text']);
        $this->assertSame('auto', $d['show_area'], 'owner decision Q3');
        $this->assertSame(0, $d['crouton_integration']);
        $this->assertSame(1, $d['combine'], 'repeated meetings are combined unless a site turns it off');
        $this->assertSame(0, $d['popup'], 'the meeting popup is off until a site turns it on');
        $this->assertSame(1, $d['cache_generation']);
        $this->assertSame($d, Options::get(), 'no option stored: the defaults');
    }

    public function test_get_types_stored_values_over_defaults(): void
    {
        update_option(Options::OPTION, ['days' => '7', 'services' => ['1155', '1163'], 'recursive' => '0', 'extra' => 'x']);
        $o = Options::get();

        $this->assertSame(7, $o['days']);
        $this->assertSame([1155, 1163], $o['services']);
        $this->assertSame(0, $o['recursive']);
        $this->assertSame(12, $o['dormancy_months']);
        $this->assertArrayNotHasKey('extra', $o);
        $this->assertSame(array_keys(Options::defaults()), array_keys($o));
    }

    public function test_root_normalised(): void
    {
        $this->assertSame('https://bmlt.wszf.org/main_server', Options::sanitize(['root_server' => ' https://bmlt.wszf.org/main_server/ '])['root_server']);
        $this->assertSame('https://bmlt.wszf.org/main_server', Options::sanitize(['root_server' => 'https://bmlt.wszf.org/main_server/index.php'])['root_server']);
        $this->assertSame('', Options::sanitize(['root_server' => ''])['root_server']);
    }

    public function test_root_must_be_http_keeps_old(): void
    {
        update_option(Options::OPTION, ['root_server' => 'https://bmlt.wszf.org/main_server']);
        $rejected = [
            'ftp://example.org/main_server',
            'javascript:alert(1)',
            'bmlt.wszf.org/main_server',                       // no scheme: esc_url_raw would prepend http://
            '//bmlt.wszf.org/main_server',
            'https://bmlt.wszf.org/main_server/?a=b#f',
            'https://bmlt.wszf.org/main_server?',
            'https://bmlt.wszf.org/main_server#top',
            'https://user:pw@bmlt.wszf.org/main_server',
            'https://user@bmlt.wszf.org/main_server',
        ];
        foreach ($rejected as $in) {
            $this->assertSame('https://bmlt.wszf.org/main_server', Options::sanitize(['root_server' => $in])['root_server'], $in);
        }
        $this->assertContains('new_meetings_root_server', $this->errorCodes());
    }

    public function test_root_scheme_and_host_lowercased(): void
    {
        $this->assertSame('https://bmlt.wszf.org/main_server', Options::sanitize(['root_server' => 'HTTPS://BMLT.WSZF.org/main_server/'])['root_server']);
        $this->assertSame('http://bmlt.example.org:8080/Main_Server', Options::sanitize(['root_server' => 'Http://Bmlt.Example.ORG:8080/Main_Server/'])['root_server'], 'the path keeps its case');
    }

    public function test_services_list_or_string(): void
    {
        $this->assertSame([1163, 1155], Options::sanitize(['services' => ['1163', '0', 'abc', '1155', '1163', -4]])['services'], 'positive integers, unique, in order');
        $this->assertSame([1155, 1163], Options::sanitize(['services' => '1155, 1163,,1155'])['services']);
        $this->assertSame([], Options::sanitize(['services' => ''])['services']);
        $this->assertSame([1155], Options::sanitize(['services' => ['1155', '12345678901234567890', PHP_INT_MAX, '1e3', '7.5']])['services'], 'oversized and non-integer IDs are dropped');
    }

    public function test_clamps(): void
    {
        $low = Options::sanitize(['days' => 0, 'dormancy_months' => -3, 'limit' => -1, 'cache_minutes' => 1]);
        $this->assertSame([1, 1, 0, 5], [$low['days'], $low['dormancy_months'], $low['limit'], $low['cache_minutes']]);

        $high = Options::sanitize(['days' => 9999, 'dormancy_months' => 61, 'limit' => 101, 'cache_minutes' => 99999]);
        $this->assertSame([365, 60, 100, 1440], [$high['days'], $high['dormancy_months'], $high['limit'], $high['cache_minutes']]);

        $junk = Options::sanitize(['days' => 'thirty', 'limit' => []]);
        $this->assertSame([30, 5], [$junk['days'], $junk['limit']], 'non-numeric takes the default');
    }

    public function test_checkboxes_and_show_area(): void
    {
        $o = Options::sanitize(['recursive' => '0', 'crouton_integration' => 'on', 'popup' => '1']);
        $this->assertSame([0, 1, 1], [$o['recursive'], $o['crouton_integration'], $o['popup']]);
        $this->assertSame(0, Options::sanitize(['popup' => '0'])['popup']);
        $this->assertSame(0, Options::sanitize(['combine' => '0'])['combine']);
        $this->assertSame(1, Options::sanitize([])['recursive'], 'a missing key keeps the stored value or default');

        foreach (['auto' => 'auto', '0' => '0', '1' => '1', 'yes' => 'auto', '' => 'auto'] as $in => $out) {
            $this->assertSame($out, Options::sanitize(['show_area' => (string) $in])['show_area'], (string) $in);
        }
        $this->assertSame('1', Options::sanitize(['show_area' => 1])['show_area']);
    }

    public function test_page_id_must_be_published_page(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $draft = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'draft']);
        $post = self::factory()->post->create(['post_type' => 'post', 'post_status' => 'publish']);

        $this->assertSame($page, Options::sanitize(['page_id' => (string) $page])['page_id']);
        $this->assertSame(0, Options::sanitize(['page_id' => $draft])['page_id']);
        $this->assertSame(0, Options::sanitize(['page_id' => $post])['page_id']);
        $this->assertSame(0, Options::sanitize(['page_id' => 999999])['page_id']);
        $this->assertContains('new_meetings_page_id', $this->errorCodes());
    }

    public function test_badge_text_max_30(): void
    {
        $o = Options::sanitize(['badge_text' => '<b>Nuevo</b> ' . str_repeat('é', 40)]);
        $this->assertSame(30, mb_strlen($o['badge_text']));
        $this->assertStringStartsWith('Nuevo ', $o['badge_text']);
        $this->assertSame('No new meetings yet', Options::sanitize(['empty_text' => "<script>x</script>No new\n meetings yet"])['empty_text']);
    }

    public function test_css_with_lt_rejected_keeps_old(): void
    {
        update_option(Options::OPTION, ['custom_css' => '.a { color: red; }']);

        $this->assertSame('.a { color: red; }', Options::sanitize(['custom_css' => '</sty</style>le><script>alert(1)</script>'])['custom_css']);
        $this->assertContains('new_meetings_custom_css', $this->errorCodes());
        $this->assertSame('.b { margin: 0; }', Options::sanitize(['custom_css' => ' .b { margin: 0; } '])['custom_css']);
    }

    public function test_template_kses(): void
    {
        $o = Options::sanitize(['compact_template' => '<li><a href="{{details_url}}">{{meeting_name}}</a><script>x()</script></li>']);
        // Before WordPress 7.2, kses drops the script tags but keeps the code between them as plain text.
        $this->assertContains($o['compact_template'], [
            '<li><a href="{{details_url}}">{{meeting_name}}</a></li>',
            '<li><a href="{{details_url}}">{{meeting_name}}</a>x()</li>',
        ]);
    }

    public function test_sanitize_idempotent(): void
    {
        $page = self::factory()->post->create(['post_type' => 'page', 'post_status' => 'publish']);
        $inputs = [
            [],
            ['root_server' => 'HTTPS://bmlt.wszf.org/main_server/index.php', 'services' => '1155,1163', 'days' => '400', 'page_id' => $page],
            ['badge_text' => str_repeat('x', 50), 'custom_css' => 'a{b:c}<', 'show_area' => 'bad', 'compact_template' => '<p onclick="x">{{a}}</p>'],
        ];
        foreach ($inputs as $i => $in) {
            $once = Options::sanitize($in);
            $this->assertSame($once, Options::sanitize($once), 'input ' . $i);
        }

        // WordPress runs the sanitizer twice when the option is first added: register it and save once.
        add_filter('sanitize_option_' . Options::OPTION, [Options::class, 'sanitize']);
        update_option(Options::OPTION, ['root_server' => 'https://bmlt.wszf.org/main_server/', 'services' => '1155']);
        $stored = get_option(Options::OPTION);
        $this->assertSame('https://bmlt.wszf.org/main_server', $stored['root_server']);
        $this->assertSame([1155], $stored['services']);
        remove_filter('sanitize_option_' . Options::OPTION, [Options::class, 'sanitize']);
    }

    public function test_generation_never_lowered_and_bumped(): void
    {
        update_option(Options::OPTION, ['cache_generation' => 4]);
        $this->assertSame(4, Options::sanitize([])['cache_generation'], 'a form post keeps it');
        $this->assertSame(4, Options::sanitize(['cache_generation' => 1])['cache_generation'], 'never lowered');
        $this->assertSame(4, Options::sanitize(['cache_generation' => -9])['cache_generation'], '-9 is not 9');
        $this->assertSame(4, Options::sanitize(['cache_generation' => '99999999999999999999'])['cache_generation'], 'no PHP_INT_MAX');
        update_option(Options::OPTION, ['cache_generation' => -9]);
        $this->assertSame(1, Options::get()['cache_generation']);
        update_option(Options::OPTION, ['cache_generation' => 4]);

        add_filter('sanitize_option_' . Options::OPTION, [Options::class, 'sanitize']);
        $this->assertSame(5, Options::bumpGeneration());
        $this->assertSame(5, Options::get()['cache_generation'], 'the bump passes the sanitizer');
        remove_filter('sanitize_option_' . Options::OPTION, [Options::class, 'sanitize']);
    }

    public function test_query_from_options(): void
    {
        update_option(Options::OPTION, ['root_server' => 'https://bmlt.wszf.org/main_server', 'services' => [1163, 1155], 'recursive' => 0, 'days' => 14, 'dormancy_months' => 6]);
        $q = Options::query();

        $this->assertSame(['root' => 'https://bmlt.wszf.org/main_server', 'services' => [1155, 1163], 'recursive' => false, 'days' => 14, 'dormancy' => 6], $q->toArray());
    }
}
