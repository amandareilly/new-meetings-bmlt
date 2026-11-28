<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\ChangeRecord;
use NewMeetings\Core\Confirmer;
use NewMeetings\Core\NewMeeting;
use NewMeetings\Core\NewMeetingFinder;
use NewMeetings\Core\ServiceBodyTree;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

class ConfirmerTest extends TestCase
{
    /** First-publish dates of the five live candidates (their creation records). */
    private const LIVE = [
        21429 => 1792879381,
        21430 => 1792879488,
        21431 => 1792879663,
        21479 => 1794269361,
        21480 => 1794269545,
    ];

    private function tree(): ServiceBodyTree
    {
        return ServiceBodyTree::fromApi(Fixtures::load('live/service-bodies.json'));
    }

    /**
     * @param NewMeeting[] $meetings
     *
     * @return int[]
     */
    private function ids(array $meetings): array
    {
        return array_map(static fn (NewMeeting $m): int => $m->id(), $meetings);
    }

    public function test_only_returned_meetings(): void
    {
        // 21429 and 21431 were created and deleted inside the window: the search (published only) leaves them out.
        $rows = Fixtures::load('live/search-candidates.json');
        $this->assertSame(['21430', '21479', '21480'], array_column($rows, 'id_bigint'));

        $meetings = Confirmer::confirm($rows, $this->tree()->expand([1155], true), self::LIVE);
        $this->assertSame([21480, 21479, 21430], $this->ids($meetings));
        $this->assertSame([1794269545, 1794269361, 1792879488], array_map(static fn (NewMeeting $m): int => $m->firstPublishTs(), $meetings));
        $this->assertSame([false, false, false], array_map(static fn (NewMeeting $m): bool => $m->viaTruncation(), $meetings));

        // A row the finder did not pass is not listed either.
        $this->assertSame([21430], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1155], true), [21430 => 1792879488])));
    }

    public function test_current_service_body_filter(): void
    {
        $rows = Fixtures::load('live/search-candidates.json');

        $this->assertSame([21430], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1162], true), self::LIVE)));
        $this->assertSame([21480, 21479], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1157], true), self::LIVE)));
        $this->assertSame([], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1163], true), self::LIVE)));
        $this->assertSame([21480, 21479, 21430], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1157, 1162], true), self::LIVE)));
    }

    public function test_recursive_off_exact_bodies(): void
    {
        $rows = Fixtures::load('live/search-candidates.json');

        // The region body itself holds none of them; with recursive off only exact bodies count.
        $this->assertSame([], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1155], false), self::LIVE)));
        $this->assertSame([21480, 21479], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1157], false), self::LIVE)));
    }

    public function test_sort_desc_tiebreak_id(): void
    {
        $rows = [
            ['id_bigint' => '30', 'service_body_bigint' => '5'],
            ['id_bigint' => '10', 'service_body_bigint' => '5'],
            ['id_bigint' => '20', 'service_body_bigint' => '5'],
            ['id_bigint' => '40', 'service_body_bigint' => '5'],
            ['id_bigint' => '20', 'service_body_bigint' => '5'],   // duplicate row: listed once
            'not a row',
            ['service_body_bigint' => '5'],
        ];
        $meetings = Confirmer::confirm($rows, [5], [10 => 2000, 20 => 3000, 30 => 2000, 40 => 1000]);

        $this->assertSame([20, 30, 10, 40], $this->ids($meetings));
    }

    public function test_fields_from_search_not_snapshot(): void
    {
        $rows = Fixtures::load('live/search-candidates.json');
        $meetings = Confirmer::confirm($rows, $this->tree()->expand([1155], true), self::LIVE);
        $byId = array_column($rows, null, 'id_bigint');

        foreach ($meetings as $m) {
            $this->assertSame($byId[(string) $m->id()], $m->row());
            $this->assertStringNotContainsString('********', (string) json_encode($m->row()));
        }

        // The snapshot has formats as a list of keys; the search row has the display string.
        $snapshot = Fixtures::load('live/history/21430.json')[0]['json_data']['after'];
        $this->assertSame(['D'], $snapshot['formats']);
        $this->assertSame('D', $meetings[2]->row()['formats']);
        $this->assertSame(Fixtures::load('live/search-candidates.json')[0]['meeting_name'], $meetings[2]->row()['meeting_name']);
    }

    public function test_moved_meeting_shows_in_new_body(): void
    {
        // 21495: created published in area 1163 (filed under 1163), moved to 1158 the next day (filed under 1158).
        $records = Records::load('derived/moved-meeting.json');
        $this->assertSame([1163, 1158], array_map(static fn (ChangeRecord $r): int => $r->serviceBodyId(), $records));

        // An area-1158 change query would hold only the move, which is no event; the region query holds the publish.
        $in1158 = array_values(array_filter($records, static fn (ChangeRecord $r): bool => $r->serviceBodyId() === 1158));
        $this->assertSame([], ChangeLog::candidateEvents($in1158, 0));
        $dates = NewMeetingFinder::firstPublishDates(ChangeLog::candidateEvents($records, 0), [], [], [], 21418, [], 0, 12);
        $this->assertSame([21495 => (int) Fixtures::raw('derived/moved-meeting.json')['_derived']['publish_date_int']], $dates);

        // Step 3 goes by the current body: listed for 1158 and the region, not for 1163.
        $rows = Fixtures::load('derived/search-synthetic.json');
        $this->assertSame([21495], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1158], true), $dates)));
        $this->assertSame([21495], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1155], true), $dates)));
        $this->assertSame([], $this->ids(Confirmer::confirm($rows, $this->tree()->expand([1163], true), $dates)));

        // The live meeting the fixture copies: 19116's records before its move are filed only under 1163.
        $old = Records::load('live/history/moved-19116-in-1163.json');
        $new = Records::load('live/history/moved-19116-in-1158.json');
        $this->assertSame([1163], array_values(array_unique(array_map(static fn (ChangeRecord $r): int => $r->serviceBodyId(), $old))));
        $this->assertSame([1158], array_values(array_unique(array_map(static fn (ChangeRecord $r): int => $r->serviceBodyId(), $new))));
        $this->assertSame(5, count(Records::load('live/history/named-19116.json')));
    }

    public function test_via_truncation_flag(): void
    {
        $rows = [['id_bigint' => '7', 'service_body_bigint' => '5'], ['id_bigint' => '8', 'service_body_bigint' => '5']];
        $meetings = Confirmer::confirm($rows, [5], [7 => 100, 8 => 200], [7]);

        $this->assertSame([[8, false], [7, true]], array_map(static fn (NewMeeting $m): array => [$m->id(), $m->viaTruncation()], $meetings));
        $this->assertEquals($meetings[1], NewMeeting::fromArray($meetings[1]->toArray()));
    }
}
