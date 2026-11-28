<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\BmltApi;
use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\Truncation;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

class TruncationTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    private function cap(?string $serverInfo = null): int
    {
        $client = new FixtureApiClient();
        if ($serverInfo !== null) {
            $client->route('GetServerInfo', [], $serverInfo);
        }

        return (new BmltApi($client))->serverInfo(self::ROOT)['changesPerMeeting'];
    }

    public function test_at_cap_no_creation_truncated(): void
    {
        $cap = $this->cap();
        $this->assertSame(5, $cap);

        $this->assertCount(5, Records::load('derived/truncated-high-id.json'));
        $this->assertTrue(Truncation::isTruncated(Records::load('derived/truncated-high-id.json'), $cap));
        $this->assertTrue(Truncation::isTruncated(Records::load('derived/truncated-low-id.json'), $cap));
        // Live: 21028 (four edits and its deletion) and 19116 (five edits) lost their creation records.
        $this->assertTrue(Truncation::isTruncated(Records::load('live/history/named-21028.json'), $cap));
        $this->assertTrue(Truncation::isTruncated(Records::load('live/history/named-19116.json'), $cap));
    }

    public function test_below_cap_not_truncated(): void
    {
        $four = array_slice(Records::load('derived/truncated-high-id.json'), 0, 4);

        $this->assertFalse(Truncation::isTruncated($four, 5));
        $this->assertTrue(Truncation::isTruncated($four, 4));
        $this->assertFalse(Truncation::isTruncated([], 5));
    }

    public function test_creation_present_not_truncated(): void
    {
        // 21429: created, edited, unpublished, deleted. Four records with the creation record among them.
        $history = Records::load('live/history/21429.json');
        $this->assertCount(4, $history);
        $this->assertFalse(Truncation::isTruncated($history, 4));
        $this->assertFalse(Truncation::isTruncated($history, 3));

        $withCreation = Records::parse([
            Records::row(1, 21600, 100, 'new', false, '1'),
            Records::row(2, 21600, 200, 'change', '1', '1'),
            Records::row(3, 21600, 300, 'change', '1', '1'),
            Records::row(4, 21600, 400, 'change', '1', '1'),
            Records::row(5, 21600, 500, 'change', '1', '1'),
        ]);
        $this->assertFalse(Truncation::isTruncated($withCreation, 5));
    }

    public function test_cap_zero_never(): void
    {
        $cap = $this->cap('derived/server-info-unlimited.json');
        $this->assertSame(0, $cap);

        $this->assertFalse(Truncation::isTruncated(Records::load('derived/truncated-high-id.json'), $cap));
        $this->assertFalse(Truncation::isTruncated(Records::load('live/history/named-21028.json'), $cap));
        $this->assertFalse(Truncation::isTruncated(Records::load('derived/over-cap.json'), -1));
    }

    public function test_above_cap_after_cap_lowered(): void
    {
        // Six records against a cap of 5: the server prunes only on the meeting's next save (Delta N17, approved: >=).
        $records = Records::load('derived/over-cap.json');
        $this->assertCount(6, $records);

        $this->assertTrue(Truncation::isTruncated($records, 5));
    }

    public function test_truncated_meeting_ids(): void
    {
        $records = array_merge(
            Records::load('derived/truncated-high-id.json'),
            Records::load('derived/truncated-low-id.json'),
            Records::load('derived/over-cap.json'),
            Records::load('live/history/21429.json')
        );

        $this->assertSame([19999, 21490, 21491], Truncation::truncatedMeetingIds(ChangeLog::byMeeting($records), 5));
        $this->assertSame([], Truncation::truncatedMeetingIds(ChangeLog::byMeeting($records), 0));
    }
}
