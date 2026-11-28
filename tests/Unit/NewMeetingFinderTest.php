<?php

namespace NewMeetings\Tests;

use LogicException;
use NewMeetings\Core\CandidateEvent;
use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\HistoryVerdict;
use NewMeetings\Core\NewMeetingFinder;
use NewMeetings\Core\RepublishCheck;
use NewMeetings\Core\Truncation;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

class NewMeetingFinderTest extends TestCase
{
    private const ENI = 21418;

    /** changesPerMeeting on wszf. */
    private const CAP = 5;

    /**
     * Run step 2 over a file that is both the window response and every meeting's history.
     *
     * @return array<int, int>
     */
    private function pipeline(string $file, int $months = 12): array
    {
        $records = Records::load($file);
        $start = (int) Fixtures::meta()['window_start'];
        $events = ChangeLog::candidateEvents($records, $start);
        $verdicts = [];
        foreach ($events as $e) {
            if (RepublishCheck::needsLookup($e, self::ENI)) {
                $verdicts[$e->changeId()] = RepublishCheck::evaluate($records, $e, $months, self::CAP);
            }
        }

        $byMeeting = ChangeLog::byMeeting($records);

        return NewMeetingFinder::firstPublishDates($events, $verdicts, Truncation::truncatedMeetingIds($byMeeting, self::CAP), $byMeeting, self::ENI, [], $start, 12);
    }

    public function test_earliest_passing_event_wins(): void
    {
        $info = Fixtures::raw('derived/several-publish-events.json')['_derived'];
        $created = array_values(array_filter(
            Records::load('derived/several-publish-events.json'),
            static fn ($r): bool => $r->changeId() === $info['first_publish_change_id']
        ))[0];

        $this->assertSame([21494 => $created->dateInt()], $this->pipeline('derived/several-publish-events.json'));
        $this->assertSame((int) Fixtures::meta()['window_start'] + 86400, $created->dateInt());

        // Two passing events, given newest first: the earlier change wins.
        $events = [
            new CandidateEvent(21600, 902, 3000, CandidateEvent::KIND_PUBLISHED_LATER),
            new CandidateEvent(21600, 901, 2000, CandidateEvent::KIND_PUBLISHED_LATER),
        ];
        $pass = new HistoryVerdict(false, false);
        $this->assertSame([21600 => 2000], NewMeetingFinder::firstPublishDates($events, [902 => $pass, 901 => $pass], [], [], self::ENI, [], 0, 12));
    }

    public function test_earliest_is_by_change_id_not_date_int(): void
    {
        // A later change_id with an earlier date_int (clock skew): change_id orders a meeting's records.
        $pass = new HistoryVerdict(false, false);
        $events = [
            new CandidateEvent(21600, 950, 1000, CandidateEvent::KIND_PUBLISHED_LATER),
            new CandidateEvent(21600, 940, 1005, CandidateEvent::KIND_PUBLISHED_LATER),
        ];

        $this->assertSame([21600 => 1005], NewMeetingFinder::firstPublishDates($events, [950 => $pass, 940 => $pass], [], [], self::ENI, [], 0, 12));
    }

    public function test_republish_discards_event_not_meeting(): void
    {
        $info = Fixtures::raw('derived/several-publish-events.json')['_derived'];
        $events = ChangeLog::candidateEvents(Records::load('derived/several-publish-events.json'), 0);
        $this->assertCount(2, $events);

        // Only the republish (49032) is judged, and it fails; the meeting keeps its first event.
        $fail = new HistoryVerdict(true, false);
        $dates = NewMeetingFinder::firstPublishDates($events, [$info['republish_change_id'] => $fail], [], [], self::ENI, [], 0, 12);
        $this->assertSame([21494], array_keys($dates));
        $this->assertSame($events[0]->dateInt(), $dates[21494]);

        // A meeting whose only events fail drops out: the same-second republish, alone, is not new.
        $pair = ChangeLog::candidateEvents(Records::load('derived/same-second-pair.json'), 0);
        $only = array_values(array_filter($pair, static fn (CandidateEvent $e): bool => $e->changeId() === 49013));
        $this->assertSame([], NewMeetingFinder::firstPublishDates($only, [49013 => $fail], [], [], self::ENI, [], 0, 12));

        // Run in full, the pair's first 0->1 (49011) passes and the second (49013) fails.
        $this->assertSame([21496 => (int) Fixtures::raw('derived/same-second-pair.json')['_derived']['date_int_of_pair']], $this->pipeline('derived/same-second-pair.json'));
    }

    public function test_restore_and_dormancy_fixtures(): void
    {
        $this->assertSame([], $this->pipeline('derived/restore-published.json'));
        $this->assertSame(
            [21497 => (int) Fixtures::raw('derived/dormancy-expired.json')['_derived']['republish_date_int']],
            $this->pipeline('derived/dormancy-expired.json')
        );
        $this->assertSame([], $this->pipeline('derived/dormancy-expired.json', 24));
    }

    public function test_events_needing_no_lookup_pass(): void
    {
        $events = ChangeLog::candidateEvents(Records::load('live/changes-window-1155.json'), (int) Fixtures::meta()['window_start']);

        $this->assertSame([
            21429 => 1792879381,
            21430 => 1792879488,
            21431 => 1792879663,
            21479 => 1794269361,
            21480 => 1794269545,
        ], NewMeetingFinder::firstPublishDates($events, [], [], [], self::ENI, [], 0, 12));
    }

    public function test_missing_verdict_throws(): void
    {
        $this->expectException(LogicException::class);
        NewMeetingFinder::firstPublishDates([new CandidateEvent(21600, 900, 1, CandidateEvent::KIND_PUBLISHED_LATER)], [], [], [], self::ENI, [], 0, 12);
    }

    public function test_result_is_ascending_by_meeting_id(): void
    {
        $start = (int) Fixtures::meta()['window_start'];
        $events = [
            new CandidateEvent(21700, 903, $start + 30, CandidateEvent::KIND_CREATED),
            new CandidateEvent(21500, 901, $start + 10, CandidateEvent::KIND_CREATED),
            new CandidateEvent(21600, 902, $start + 20, CandidateEvent::KIND_CREATED),
        ];
        $truncated = Records::parse(array_map(static fn (int $k): array => Records::row(800 + $k, 21550, $start + 100 * $k, 'change', '1', '1'), range(1, 5)));
        $byMeeting = ChangeLog::byMeeting($truncated);

        $found = NewMeetingFinder::find($events, [], [21550], $byMeeting, self::ENI, [], $start, 12);
        $this->assertSame([21500, 21550, 21600, 21700], array_keys($found));
        $this->assertSame([21500, 21550, 21600, 21700], array_keys(NewMeetingFinder::firstPublishDates($events, [], [21550], $byMeeting, self::ENI, [], $start, 12)));
    }

    public function test_oldest_surviving_record_is_by_change_id(): void
    {
        // Five 1->1 edits with no creation record; the lowest change_id (810) is dated after 811.
        $start = (int) Fixtures::meta()['window_start'];
        $records = Records::parse([
            Records::row(810, 21600, $start + 3 * 86400, 'change', '1', '1'),
            Records::row(811, 21600, $start + 1 * 86400, 'change', '1', '1'),
            Records::row(812, 21600, $start + 4 * 86400, 'change', '1', '1'),
            Records::row(813, 21600, $start + 5 * 86400, 'change', '1', '1'),
            Records::row(814, 21600, $start + 6 * 86400, 'change', '1', '1'),
        ]);

        $found = NewMeetingFinder::find([], [], [21600], ChangeLog::byMeeting($records), self::ENI, [], $start, 12);
        $this->assertSame([21600 => ['first_publish' => $start + 3 * 86400, 'via_truncation' => true]], $found);
    }

    public function test_publish_as_oldest_record_is_dated_exactly(): void
    {
        // The 0->1 publish is the oldest surviving record, with four edits after it: truncated, ID above the boundary.
        // It is dated by that publish (Delta P1 case (a)), not by the estimate, so via_truncation is false.
        $start = (int) Fixtures::meta()['window_start'];
        $records = Records::parse([
            Records::row(820, 21601, $start + 86400, 'change', '0', '1'),
            Records::row(821, 21601, $start + 2 * 86400, 'change', '1', '1'),
            Records::row(822, 21601, $start + 3 * 86400, 'change', '1', '1'),
            Records::row(823, 21601, $start + 4 * 86400, 'change', '1', '1'),
            Records::row(824, 21601, $start + 5 * 86400, 'change', '1', '1'),
        ]);
        $events = ChangeLog::candidateEvents($records, $start);
        $verdict = RepublishCheck::evaluate($records, $events[0], 12, self::CAP);
        $this->assertTrue($verdict->truncated());
        $this->assertTrue(RepublishCheck::passes($verdict, $events[0], self::ENI));
        $byMeeting = ChangeLog::byMeeting($records);

        $found = NewMeetingFinder::find($events, [820 => $verdict], Truncation::truncatedMeetingIds($byMeeting, self::CAP), $byMeeting, self::ENI, [], $start, 12);
        $this->assertSame([21601 => ['first_publish' => $start + 86400, 'via_truncation' => false]], $found);
        $this->assertSame([], NewMeetingFinder::viaTruncation($found));
    }
}
