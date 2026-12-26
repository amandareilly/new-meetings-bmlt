<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\Atts;
use NewMeetings\Core\NewMeeting;
use NewMeetings\Options;
use PHPUnit\Framework\TestCase;

class AttsTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    /**
     * @param array<string, mixed> $over
     *
     * @return array<string, mixed>
     */
    private function options(array $over = []): array
    {
        return $over + [
            'root_server' => self::ROOT,
            'services' => [1155],
            'recursive' => 1,
            'days' => 30,
            'dormancy_months' => 12,
            'limit' => 5,
            'badge_text' => 'New',
            'empty_text' => '',
            'show_area' => 'auto',
        ];
    }

    /**
     * @param array<string, mixed> $atts
     * @param array<string, mixed> $options
     */
    private function parse(array $atts = [], array $options = []): Atts
    {
        return Atts::parse($atts, $this->options($options));
    }

    private function meeting(int $id, int $body): NewMeeting
    {
        return new NewMeeting($id, 1794600000, ['id_bigint' => (string) $id, 'service_body_bigint' => (string) $body]);
    }

    public function test_defaults_from_options(): void
    {
        $a = $this->parse([], ['services' => [1163, 1155], 'days' => 14, 'dormancy_months' => 6, 'limit' => 3, 'recursive' => 0, 'badge_text' => 'Fresh', 'empty_text' => 'Nothing yet']);

        $this->assertSame(self::ROOT, $a->query()->root());
        $this->assertSame([1155, 1163], $a->query()->services());
        $this->assertFalse($a->query()->recursive());
        $this->assertSame(14, $a->query()->days());
        $this->assertSame(6, $a->query()->dormancyMonths());
        $this->assertSame(3, $a->limit());
        $this->assertSame('compact', $a->display());
        $this->assertSame('auto', $a->showAreaMode());
        $this->assertSame('Fresh', $a->badgeText());
        $this->assertSame('Nothing yet', $a->emptyText());
        $this->assertSame('', $a->moreLink());
        $this->assertSame([], $a->passthrough());
    }

    public function test_defaults_without_any_option(): void
    {
        $a = Atts::parse([], []);

        $this->assertSame('', $a->query()->root());
        $this->assertSame([], $a->query()->services());
        $this->assertTrue($a->query()->recursive());
        $this->assertSame(30, $a->query()->days());
        $this->assertSame(12, $a->query()->dormancyMonths());
        $this->assertSame(5, $a->limit());
        $this->assertSame('New', $a->badgeText());
    }

    public function test_service_body_alias(): void
    {
        $this->assertSame([1163], $this->parse(['service_body' => '1163'])->query()->services());
        $this->assertSame([1155, 1163], $this->parse(['services' => '1163, 1155 1155'], ['services' => [9]])->query()->services());
        $this->assertSame([1157], $this->parse(['services' => '1157', 'service_body' => '1163'])->query()->services(), 'services wins over its alias');
        $this->assertSame([1155], $this->parse(['services' => 'abc,-4,0'])->query()->services(), 'nothing usable: the option');
        $this->assertSame([1155], $this->parse(['services' => '', 'service_body' => ' '])->query()->services());
    }

    public function test_limit_zero_all(): void
    {
        $this->assertSame(0, $this->parse(['limit' => '0'])->limit());
        $this->assertSame(0, $this->parse([], ['limit' => 0])->limit());
        $this->assertSame(100, $this->parse(['limit' => '5000'])->limit());
        $this->assertSame(0, $this->parse(['limit' => '-3'])->limit());
        $this->assertSame(5, $this->parse(['limit' => 'many'])->limit(), 'not a number: the option');
    }

    public function test_display_values(): void
    {
        $this->assertSame('compact', $this->parse(['display' => 'compact'])->display());
        $this->assertSame('full', $this->parse(['display' => 'full'])->display());
        $this->assertTrue($this->parse(['display' => ' FULL '])->isFull());
        $this->assertSame('compact', $this->parse(['display' => 'table'])->display());
        $this->assertFalse($this->parse([])->isFull());
    }

    public function test_dormancy_attr(): void
    {
        $this->assertSame(6, $this->parse(['dormancy' => '6'])->query()->dormancyMonths());
        $this->assertSame(60, $this->parse(['dormancy' => '999'])->query()->dormancyMonths());
        $this->assertSame(1, $this->parse(['dormancy' => '0'])->query()->dormancyMonths());
        $this->assertSame(12, $this->parse(['dormancy' => 'soon'])->query()->dormancyMonths());
    }

    public function test_days_and_recursive_attrs(): void
    {
        $this->assertSame(7, $this->parse(['days' => '7'])->query()->days());
        $this->assertSame(365, $this->parse(['days' => '9999'])->query()->days());
        $this->assertSame(1, $this->parse(['days' => '0'])->query()->days());
        $this->assertSame(30, $this->parse(['days' => 'x'])->query()->days());
        $this->assertFalse($this->parse(['recursive' => '0'])->query()->recursive());
        $this->assertFalse($this->parse(['recursive' => 'no'])->query()->recursive());
        $this->assertTrue($this->parse(['recursive' => '1'], ['recursive' => 0])->query()->recursive());
        $this->assertFalse($this->parse(['recursive' => 'maybe'], ['recursive' => 0])->query()->recursive(), 'unclear: the option');
    }

    public function test_root_server_attr_normalised(): void
    {
        $this->assertSame('https://other.example.org/main_server', $this->parse(['root_server' => 'https://other.example.org/main_server/'])->query()->root());
        $this->assertSame('https://other.example.org/main_server', $this->parse(['root_server' => ' https://other.example.org/main_server/index.php '])->query()->root());
        $this->assertSame(
            $this->parse(['root_server' => self::ROOT . '/'])->query()->key(),
            $this->parse([])->query()->key(),
            'a trailing slash is the same list'
        );
        foreach (['javascript:alert(1)', 'ftp://x.example.org/a', 'not a url', 'https://x.example.org/"onmouseover="x', 'https://x.example.org/<b>'] as $bad) {
            $this->assertSame(self::ROOT, $this->parse(['root_server' => $bad])->query()->root(), $bad);
        }
    }

    public function test_empty_text_attr(): void
    {
        $this->assertSame('Quiet month', $this->parse(['empty_text' => 'Quiet month'], ['empty_text' => 'Option text'])->emptyText());
        $this->assertSame('Option text', $this->parse(['empty_text' => '  '], ['empty_text' => 'Option text'])->emptyText());
        $this->assertSame('Nothing newx', $this->parse(['empty_text' => "Nothing\n <b>new</b><script>x</script>"])->emptyText(), 'tags stripped, whitespace collapsed');
        $this->assertSame('', $this->parse([])->emptyText(), 'blank means the built-in text, which names the days');
    }

    public function test_more_link_attr(): void
    {
        $this->assertSame('/new-meetings/', $this->parse(['more_link' => '/new-meetings/'])->moreLink());
        $this->assertSame('https://example.org/area/new/', $this->parse(['more_link' => ' https://example.org/area/new/ '])->moreLink());
        $this->assertSame('new-meetings/', $this->parse(['more_link' => 'new-meetings/'])->moreLink());
        foreach (['javascript:alert(1)', 'data:text/html,x', '//evil.example.org/x', '/a" onclick="x', '/a<b>', 'vbscript:x'] as $bad) {
            $this->assertSame('', $this->parse(['more_link' => $bad])->moreLink(), $bad);
        }
    }

    public function test_show_area_attr(): void
    {
        $this->assertSame('auto', $this->parse([])->showAreaMode());
        $this->assertSame('1', $this->parse(['show_area' => '1'])->showAreaMode());
        $this->assertSame('0', $this->parse(['show_area' => '0'])->showAreaMode());
        $this->assertSame('1', $this->parse(['show_area' => 'yes'])->showAreaMode());
        $this->assertSame('0', $this->parse(['show_area' => 'false'])->showAreaMode());
        $this->assertSame('auto', $this->parse(['show_area' => 'AUTO'], ['show_area' => '0'])->showAreaMode());
        $this->assertSame('0', $this->parse(['show_area' => 'sometimes'], ['show_area' => '0'])->showAreaMode(), 'unclear: the option');
        $this->assertSame('1', $this->parse([], ['show_area' => '1'])->showAreaMode());
    }

    public function test_combine_attr(): void
    {
        $this->assertTrue($this->parse([])->combine(), 'on by default');
        $this->assertFalse($this->parse([], ['combine' => 0])->combine(), 'the option');
        $this->assertTrue($this->parse(['combine' => '1'], ['combine' => 0])->combine(), 'the attribute wins');
        $this->assertFalse($this->parse(['combine' => '0'])->combine());
        $this->assertArrayNotHasKey('combine', $this->parse(['combine' => '1'])->passthrough());
    }

    public function test_popup_attr(): void
    {
        $this->assertFalse($this->parse([])->popup(), 'off by default');
        $this->assertTrue($this->parse([], ['popup' => 1])->popup(), 'the option');
        $this->assertTrue($this->parse(['popup' => '1'])->popup());
        $this->assertTrue($this->parse(['popup' => 'yes'])->popup());
        $this->assertFalse($this->parse(['popup' => '0'], ['popup' => 1])->popup(), 'the attribute wins');
        $this->assertTrue($this->parse(['popup' => 'maybe'], ['popup' => 1])->popup(), 'unclear: the option');
        $this->assertArrayNotHasKey('popup', $this->parse(['popup' => '1', 'view_by' => 'city'])->passthrough(), 'not passed to crouton');
    }

    public function test_show_area_auto_rule(): void
    {
        $region = $this->parse(['services' => '1155']);
        $this->assertTrue($region->showArea([$this->meeting(1, 1157), $this->meeting(2, 1155)]), 'a child body is listed');
        $this->assertFalse($region->showArea([$this->meeting(2, 1155)]), 'every meeting is in a configured body');
        $this->assertFalse($region->showArea([]));

        $flat = $this->parse(['services' => '1155', 'recursive' => '0']);
        $this->assertFalse($flat->showArea([$this->meeting(1, 1157)]), 'no child bodies without recursive');

        $this->assertTrue($this->parse(['show_area' => '1'])->showArea([$this->meeting(2, 1155)]));
        $this->assertFalse($this->parse(['show_area' => '0'])->showArea([$this->meeting(1, 1157)]));
    }

    public function test_badge_text_max_length(): void
    {
        $long = str_repeat('x', 40);
        $this->assertSame(str_repeat('x', 30), $this->parse(['badge_text' => $long])->badgeText());
        $this->assertSame('Fresh', $this->parse(['badge_text' => '<b>Fresh</b>'])->badgeText());
        $this->assertSame('New', $this->parse([], ['badge_text' => ''])->badgeText(), 'blank: New');
        $this->assertSame('Neu', $this->parse([], ['badge_text' => 'Neu'])->badgeText());
    }

    public function test_passthrough_excludes_controlled_keys(): void
    {
        $a = $this->parse([
            'root_server' => 'https://x.example.org/main_server',
            'custom_query' => '&services[]=1',
            'service_body' => '1',
            'service_body_parent' => '1155',
            'services' => '1155',
            'recursive' => '1',
            'days' => '30',
            'dormancy' => '12',
            'limit' => '5',
            'display' => 'full',
            'show_area' => '1',
            'empty_text' => 'x',
            'more_link' => '/x/',
            'badge_text' => 'New',
            'has_areas' => '1',
            'view_by' => 'weekday',
            'Bad-Name' => 'x',
            'with1digit2' => 'x',
            0 => 'positional',
        ]);

        $this->assertSame(['has_areas' => '1', 'view_by' => 'weekday'], $a->passthrough());
    }

    public function test_ranges_match_options(): void
    {
        foreach (Atts::RANGES as $key => $range) {
            $this->assertSame(Options::RANGES[$key], $range, $key);
        }
        $this->assertSame(Options::BADGE_MAX, Atts::BADGE_MAX);
        $this->assertSame(Options::defaults()['days'], Atts::DEFAULT_DAYS);
        $this->assertSame(Options::defaults()['dormancy_months'], Atts::DEFAULT_DORMANCY_MONTHS);
        $this->assertSame(Options::defaults()['limit'], Atts::DEFAULT_LIMIT);
    }
}
