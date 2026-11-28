<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\BmltApi;
use NewMeetings\Core\CandidateEvent;
use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\ChangeRecord;
use NewMeetings\Core\Confirmer;
use NewMeetings\Core\InvalidResponse;
use NewMeetings\Core\NewMeetingFinder;
use NewMeetings\Core\RepublishCheck;
use NewMeetings\Core\ServiceBodyTree;
use NewMeetings\Core\Window;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

class ChangeLogTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    private function windowStart(): int
    {
        return (int) Fixtures::meta()['window_start'];
    }

    /**
     * @param CandidateEvent[] $events
     *
     * @return array<int, array{int, int, string}> [meeting, change, kind]
     */
    private function summary(array $events): array
    {
        return array_map(static fn (CandidateEvent $e): array => [$e->meetingId(), $e->changeId(), $e->kind()], $events);
    }

    public function test_parse_orders_by_change_id_and_dedupes(): void
    {
        $raw = Fixtures::load('live/changes-window-1155.json');
        $records = ChangeLog::parse(array_merge($raw, array_reverse($raw)));

        $ids = array_map(static fn (ChangeRecord $r): int => $r->changeId(), $records);
        $this->assertCount(23, $records);
        $this->assertSame(47613, $ids[0]);
        $this->assertSame(48003, $ids[22]);
        $sorted = $ids;
        sort($sorted);
        $this->assertSame($sorted, $ids);
    }

    public function test_parse_rejects_a_non_object_row(): void
    {
        $this->expectException(InvalidResponse::class);
        ChangeLog::parse([Records::row(1, 2, 3, 'new', false, '1'), 'oops']);
    }

    public function test_created_published_is_candidate(): void
    {
        $events = ChangeLog::candidateEvents(Records::load('live/changes-window-1155.json'), $this->windowStart());

        $this->assertSame([
            [21429, 47625, CandidateEvent::KIND_CREATED],
            [21430, 47626, CandidateEvent::KIND_CREATED],
            [21431, 47627, CandidateEvent::KIND_CREATED],
            [21479, 47947, CandidateEvent::KIND_CREATED],
            [21480, 47948, CandidateEvent::KIND_CREATED],
        ], $this->summary($events));
        $this->assertSame([1792879381, 1792879488, 1792879663, 1794269361, 1794269545], array_map(static fn (CandidateEvent $e): int => $e->dateInt(), $events));

        // Same as the capture script's own jq selection.
        $captured = array_map(static fn (array $c): int => (int) $c['change_id'], Fixtures::load('live/_candidates.json'));
        sort($captured);
        $this->assertSame($captured, array_map(static fn (CandidateEvent $e): int => $e->changeId(), $events));
    }

    public function test_created_unpublished_ignored_until_zero_to_one(): void
    {
        // Created unpublished (49010), then in one second: 0->1 (49011), 1->0 (49012), 0->1 (49013).
        $events = ChangeLog::candidateEvents(Records::load('derived/same-second-pair.json'), 0);

        $this->assertSame([
            [21496, 49011, CandidateEvent::KIND_PUBLISHED_LATER],
            [21496, 49013, CandidateEvent::KIND_PUBLISHED_LATER],
        ], $this->summary($events));

        // The creation record alone is not an event.
        $creation = Records::parse([Records::row(5, 21500, 100, 'new', false, '0')]);
        $this->assertSame([], ChangeLog::candidateEvents($creation, 0));
    }

    public function test_zero_to_one_candidate(): void
    {
        $events = ChangeLog::candidateEvents(Records::load('derived/several-publish-events.json'), $this->windowStart());

        $this->assertSame([
            [21494, 49030, CandidateEvent::KIND_CREATED],
            [21494, 49032, CandidateEvent::KIND_PUBLISHED_LATER],
        ], $this->summary($events));
    }

    public function test_one_to_one_not_candidate(): void
    {
        $records = Records::load('live/changes-window-1155.json');
        $changes = array_filter($records, static fn (ChangeRecord $r): bool => $r->isChange());

        $this->assertCount(15, $changes);   // fourteen 1->1 edits and one 1->0 (47629)
        $this->assertSame([], ChangeLog::candidateEvents(array_values($changes), 0));
    }

    public function test_delete_never_candidate(): void
    {
        $records = Records::parse([
            Records::row(10, 21500, 100, 'delete', '1', false),
            Records::row(11, 21501, 100, 'delete', '0', '1'),   // even with an odd 0->1 snapshot pair
        ]);

        $this->assertSame([], ChangeLog::candidateEvents($records, 0));
        $live = array_filter(Records::load('live/changes-window-1155.json'), static fn (ChangeRecord $r): bool => $r->isDelete());
        $this->assertCount(3, $live);
        $this->assertSame([], ChangeLog::candidateEvents(array_values($live), 0));
    }

    public function test_rollback_zero_to_one_is_candidate(): void
    {
        $info = Fixtures::raw('derived/rollback.json')['_derived']['records'];
        $a = (int) array_search('A: rollback 0 to 1', $info, true);
        $events = ChangeLog::candidateEvents(Records::load('derived/rollback.json'), 0);

        $this->assertCount(1, $events);
        $this->assertSame($a, $events[0]->changeId());
        $this->assertSame(CandidateEvent::KIND_PUBLISHED_LATER, $events[0]->kind());
    }

    public function test_missing_published_never_candidate(): void
    {
        $this->assertSame([], ChangeLog::candidateEvents(Records::load('derived/legacy-missing-published.json'), 0));
    }

    public function test_exact_window_start(): void
    {
        $start = $this->windowStart();
        $records = Records::load('derived/utc-boundary.json');
        $ids = static fn (array $events): array => array_map(static fn (CandidateEvent $e): int => $e->meetingId(), $events);

        // 21429 at start - 1 is out, 21430 at start is in, 21431 at start + 1 is in.
        $this->assertSame([21430, 21431], $ids(ChangeLog::candidateEvents($records, $start)));
        $this->assertSame([21431], $ids(ChangeLog::candidateEvents($records, $start + 1)));
        $this->assertSame([21429, 21430, 21431], $ids(ChangeLog::candidateEvents($records, $start - 1)));
    }

    public function test_padding_day_excluded(): void
    {
        $window = new Window(FixedClock::atCapture()->now(), 30);
        $this->assertSame('2026-10-14', $window->changesStartDate());

        // The window call (start_date = D-1) returns the whole padding day, so all four records come back...
        $client = (new FixtureApiClient())->route('GetChanges', ['service_body_id' => 1155], 'derived/utc-boundary.json');
        $rows = (new BmltApi($client))->changes(self::ROOT, ['start_date' => $window->changesStartDate(), 'service_body_id' => 1155]);
        $records = ChangeLog::parse($rows);
        $this->assertCount(4, $records);

        // ...but only those at or after the exact start are events: not 21479 (D-1 23:59:59) nor 21429 (start - 1).
        $events = ChangeLog::candidateEvents($records, $window->start());
        $this->assertSame([21430, 21431], array_map(static fn (CandidateEvent $e): int => $e->meetingId(), $events));
    }

    public function test_by_meeting_groups_and_orders(): void
    {
        $groups = ChangeLog::byMeeting(Records::load('live/changes-window-1155.json'));

        $this->assertSame([15483, 15521, 16230, 16450, 20733, 20848, 21084, 21085, 21295, 21320, 21429, 21430, 21431, 21479, 21480], array_keys($groups));
        $this->assertSame([47625, 47628, 47629, 47630], array_map(static fn (ChangeRecord $r): int => $r->changeId(), $groups[21429]));
        $this->assertCount(4, $groups[21320]);
    }

    public function test_duplicate_entries_both_listed(): void
    {
        // 21479 and 21480: "Hang in There", Golden Hill, weekday 4 at 9:00, created three minutes apart. v1 lists both.
        $history = array_merge(Records::load('live/history/named-21479.json'), Records::load('live/history/named-21480.json'));
        $events = ChangeLog::candidateEvents($history, $this->windowStart());
        $this->assertSame([[21479, 47947, 'created'], [21480, 47948, 'created']], $this->summary($events));

        $firstPublish = NewMeetingFinder::firstPublishDates($events, [], [], [], 21418, [], 0, 12);
        $tree = ServiceBodyTree::fromApi(Fixtures::load('live/service-bodies.json'));
        $meetings = Confirmer::confirm(Fixtures::load('live/search-candidates.json'), $tree->expand([1155], true), $firstPublish);

        $this->assertSame([21480, 21479], array_map(static fn ($m): int => $m->id(), $meetings));
        foreach ($meetings as $m) {
            $this->assertSame(['Hang in There', '4', '09:00:00', '1157'], [
                $m->row()['meeting_name'], $m->row()['weekday_tinyint'], $m->row()['start_time'], $m->row()['service_body_bigint'],
            ]);
        }
        $this->assertSame([1794269545, 1794269361], array_map(static fn ($m): int => $m->firstPublishTs(), $meetings));
    }

    public function test_orders_by_change_id_not_date_int(): void
    {
        // 21493: the unpublish (49102) is dated before the first publish (49101) but came after it.
        $info = Fixtures::raw('derived/clock-skew.json')['_derived'];
        $raw = Fixtures::load('derived/clock-skew.json');
        $this->assertSame([49103, 49101, 49102, 49100], array_map('intval', array_column($raw, 'change_id')));   // as served, newest date first

        $records = ChangeLog::parse($raw);
        $this->assertSame($info['change_id_order'], array_map(static fn (ChangeRecord $r): int => $r->changeId(), $records));
        $this->assertSame($info['change_id_order'], array_map(static fn (ChangeRecord $r): int => $r->changeId(), ChangeLog::byMeeting($records)[21493]));
        $byDate = $records;
        usort($byDate, static fn (ChangeRecord $a, ChangeRecord $b): int => $a->dateInt() <=> $b->dateInt());
        $this->assertSame($info['date_int_order'], array_map(static fn (ChangeRecord $r): int => $r->changeId(), $byDate));

        $events = ChangeLog::candidateEvents($records, $this->windowStart());
        $this->assertSame([[21493, 49101, 'published_later'], [21493, 49103, 'published_later']], $this->summary($events));

        // By change_id: 49101 has only the unpublished creation before it, so it is the first publish (day 3).
        $verdicts = [];
        foreach ($events as $e) {
            $verdicts[$e->changeId()] = RepublishCheck::evaluate($records, $e, 12, 5);
        }
        $this->assertFalse($verdicts[49101]->publishedBefore());
        $this->assertTrue($verdicts[49103]->publishedBefore());
        $dates = NewMeetingFinder::firstPublishDates($events, $verdicts, [], ChangeLog::byMeeting($records), 21418, [], $this->windowStart(), 12);
        $this->assertSame([21493 => $info['first_publish_date_int']], $dates);
        $tree = ServiceBodyTree::fromApi(Fixtures::load('live/service-bodies.json'));
        $this->assertSame([21493], array_map(
            static fn ($m): int => $m->id(),
            Confirmer::confirm(Fixtures::load('derived/search-synthetic.json'), $tree->expand([1155], true), $dates)
        ));

        // By date_int, the unpublish (before.published = 1) would sit before 49101, and the meeting would drop out.
        $earlierByDate = array_filter($records, static fn (ChangeRecord $r): bool => $r->dateInt() < $events[0]->dateInt() && $r->showsPublished());
        $this->assertSame([49102], array_values(array_map(static fn (ChangeRecord $r): int => $r->changeId(), $earlierByDate)));
    }

    /**
     * Whatever a decoded JSON response holds, parse() fails with InvalidResponse (an ApiException), never an
     * \Error or TypeError, so a garbled GetChanges is a failed call like any other.
     */
    public function test_parse_garbage_throws_invalid_response_only(): void
    {
        $good = ['change_id' => '1', 'meeting_id' => '2', 'date_int' => '3', 'change_type' => 'comdef_change_type_new'];
        $rows = [
            'scalar row' => ['x'],
            'null row' => [null],
            'nested list row' => [[[1, 2]]],
            'array change_type' => [['change_type' => ['x']] + $good],
            'array id' => [['change_id' => ['1']] + $good],
            'float id' => [['meeting_id' => 2.5] + $good],
            'bool date' => [['date_int' => true] + $good],
            'negative id' => [['change_id' => '-1'] + $good],
            'empty row' => [[]],
        ];
        foreach ($rows as $name => $json) {
            try {
                ChangeLog::parse($json);
                $this->fail($name . ': expected InvalidResponse');
            } catch (InvalidResponse $e) {
                $this->assertNotSame('', $e->getMessage(), $name);
            }
        }
        // Odd but harmless values parse.
        $odd = [['json_data' => 'not an object'] + $good, ['json_data' => ['before' => 7, 'after' => ['published' => [1]]], 'change_id' => '4'] + $good];
        $this->assertCount(2, ChangeLog::parse($odd));
    }
}
