<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\DetailsLink;
use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;

class DetailsLinkTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    /**
     * A live candidate row (21480, 21479 or 21430), or skip.
     *
     * @return array<string, mixed>
     */
    private function row(int $id = 21480): array
    {
        foreach (Fixtures::liveOrSkip($this, 'search-candidates.json') as $row) {
            if ((int) $row['id_bigint'] === $id) {
                return $row;
            }
        }
        $this->fail('meeting ' . $id . ' is not in live/search-candidates.json');
    }

    /**
     * @param array<string, string> $over
     *
     * @return array<string, string>
     */
    private function crouton(array $over = []): array
    {
        return $over + ['root_server' => self::ROOT, 'meeting_details_href' => '', 'virtual_meeting_details_href' => ''];
    }

    public function test_crouton_href_plus_meeting_id(): void
    {
        $link = DetailsLink::build($this->row(), $this->crouton(['meeting_details_href' => 'https://example.org/meetings/']), null, self::ROOT, true);

        $this->assertSame('https://example.org/meetings/?meeting-id=21480', $link);
    }

    public function test_amp_when_href_has_query(): void
    {
        $link = DetailsLink::build($this->row(), $this->crouton(['meeting_details_href' => '/meetings/?lang=en']), null, self::ROOT, true);
        $this->assertSame('/meetings/?lang=en&meeting-id=21480', $link);

        $link = DetailsLink::build($this->row(), $this->crouton(['meeting_details_href' => '/?page_id=7#list']), null, self::ROOT, true);
        $this->assertSame('/?page_id=7&meeting-id=21480#list', $link, 'the fragment stays last');

        $link = DetailsLink::build($this->row(), $this->crouton(['meeting_details_href' => '/meetings/#list']), null, self::ROOT, true);
        $this->assertSame('/meetings/?meeting-id=21480#list', $link, 'a fragment is not a query string');
    }

    public function test_virtual_href_only_venue_type_2(): void
    {
        $opts = $this->crouton(['meeting_details_href' => '/meetings/', 'virtual_meeting_details_href' => '/online/']);

        foreach ([1 => '/meetings/', 2 => '/online/', 3 => '/meetings/'] as $venue => $base) {
            $row = ['venue_type' => (string) $venue] + $this->row();
            $this->assertSame($base . '?meeting-id=21480', DetailsLink::build($row, $opts, null, self::ROOT, true), 'venue_type ' . $venue . ' (3 = hybrid uses the normal href)');
        }

        $noVirtual = $this->crouton(['meeting_details_href' => '/meetings/']);
        $this->assertSame('/meetings/?meeting-id=21480', DetailsLink::build(['venue_type' => '2'] + $this->row(), $noVirtual, null, self::ROOT, true), 'a blank virtual href falls back to the normal one');
    }

    public function test_separator_from_virtual_href_used(): void
    {
        $opts = $this->crouton(['meeting_details_href' => '/meetings/', 'virtual_meeting_details_href' => '/online/?room=a']);
        $this->assertSame('/online/?room=a&meeting-id=21480', DetailsLink::build(['venue_type' => '2'] + $this->row(), $opts, null, self::ROOT, true));

        $opts = $this->crouton(['meeting_details_href' => '/meetings/?lang=en', 'virtual_meeting_details_href' => '/online/']);
        $this->assertSame('/online/?meeting-id=21480', DetailsLink::build(['venue_type' => '2'] + $this->row(), $opts, null, self::ROOT, true), 'not the normal href\'s &');
        $this->assertSame('/meetings/?lang=en&meeting-id=21480', DetailsLink::build(['venue_type' => '1'] + $this->row(), $opts, null, self::ROOT, true));
    }

    public function test_root_param_only_when_normalised_roots_differ(): void
    {
        $opts = $this->crouton(['meeting_details_href' => '/meetings/']);

        // Same server, spelled differently: no root_server parameter.
        foreach ([self::ROOT, self::ROOT . '/', self::ROOT . '/index.php'] as $same) {
            $this->assertSame('/meetings/?meeting-id=21480', DetailsLink::build($this->row(), $opts, null, $same, true), $same);
        }
        $saved = $this->crouton(['meeting_details_href' => '/meetings/', 'root_server' => self::ROOT . '/']);
        $this->assertSame('/meetings/?meeting-id=21480', DetailsLink::build($this->row(), $saved, null, self::ROOT, true), 'crouton\'s saved root is normalised too');

        // Another server: the parameter, encoded, after the separator chosen from the href.
        $this->assertSame(
            '/meetings/?meeting-id=21480&root_server=https%3A%2F%2Fother.example.org%2Fmain_server',
            DetailsLink::build($this->row(), $opts, null, 'https://other.example.org/main_server/', true)
        );
        $this->assertSame(
            '/m/?x=1&meeting-id=21480&root_server=https%3A%2F%2Fother.example.org%2Fmain_server',
            DetailsLink::build($this->row(), $this->crouton(['meeting_details_href' => '/m/?x=1']), null, 'https://other.example.org/main_server', true)
        );
        $this->assertStringContainsString('&root_server=', DetailsLink::build($this->row(), $this->crouton(['meeting_details_href' => '/m/', 'root_server' => '']), null, self::ROOT, true), 'crouton has no root saved');
    }

    public function test_blank_hrefs_use_page(): void
    {
        $link = DetailsLink::build($this->row(), $this->crouton(), 'https://example.org/new-meetings/', self::ROOT, true);
        $this->assertSame('https://example.org/new-meetings/?meeting-id=21480', $link);

        $link = DetailsLink::build($this->row(), $this->crouton(), 'https://example.org/?page_id=9', self::ROOT, true);
        $this->assertSame('https://example.org/?page_id=9&meeting-id=21480', $link, 'the separator comes from the page URL');

        $this->assertNull(DetailsLink::build($this->row(), $this->crouton(), null, self::ROOT, true), 'no href and no page: no link');
        $this->assertNull(DetailsLink::build($this->row(), $this->crouton(), '  ', self::ROOT, true));
    }

    public function test_no_crouton_no_link(): void
    {
        $opts = $this->crouton(['meeting_details_href' => '/meetings/']);

        $this->assertNull(DetailsLink::build($this->row(), $opts, 'https://example.org/new/', self::ROOT, false));
    }

    public function test_no_id_no_link(): void
    {
        $this->assertNull(DetailsLink::build(['meeting_name' => 'x'], $this->crouton(['meeting_details_href' => '/m/']), null, self::ROOT, true));
    }
}
