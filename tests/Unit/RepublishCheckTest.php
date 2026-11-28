<?php

namespace NewMeetings\Tests;

use DateTimeImmutable;
use DateTimeZone;
use NewMeetings\Core\BmltApi;
use NewMeetings\Core\CandidateEvent;
use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\ChangeRecord;
use NewMeetings\Core\HistoryVerdict;
use NewMeetings\Core\RepublishCheck;
use NewMeetings\Core\Window;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

class RepublishCheckTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    /** The earliest new ID the captured bootstrap gives (max ID 21417 + 1). */
    private const ENI = 21418;

    /** changesPerMeeting on wszf (live/server-info.json). */
    private const CAP = 5;

    private static function utc(string $when): int
    {
        return (new DateTimeImmutable($when, new DateTimeZone('UTC')))->getTimestamp();
    }

    /**
     * The history of $e as the plugin fetches it: GetChanges&meeting_id=...&start_date=<dormancy start day>,
     * answered from $file.
     *
     * @return ChangeRecord[]
     */
    private function lookup(CandidateEvent $e, string $file, int $months, ?FixtureApiClient &$client = null): array
    {
        $client = (new FixtureApiClient())->route('GetChanges', ['meeting_id' => $e->meetingId()], $file);

        return ChangeLog::parse((new BmltApi($client))->changes(self::ROOT, RepublishCheck::lookupParams($e, $months)));
    }

    /**
     * @return CandidateEvent[] by change_id
     */
    private function events(string $file): array
    {
        $out = [];
        foreach (ChangeLog::candidateEvents(Records::load($file), 0) as $e) {
            $out[$e->changeId()] = $e;
        }

        return $out;
    }

    public function test_lookup_rules(): void
    {
        $later = new CandidateEvent(21000, 1, 100, CandidateEvent::KIND_PUBLISHED_LATER);
        $this->assertTrue(RepublishCheck::needsLookup($later, self::ENI));
        $this->assertTrue(RepublishCheck::needsLookup(new CandidateEvent(21500, 1, 100, CandidateEvent::KIND_PUBLISHED_LATER), self::ENI));

        $this->assertFalse(RepublishCheck::needsLookup(new CandidateEvent(self::ENI, 1, 100, CandidateEvent::KIND_CREATED), self::ENI));
        $this->assertFalse(RepublishCheck::needsLookup(new CandidateEvent(21480, 1, 100, CandidateEvent::KIND_CREATED), self::ENI));
        $this->assertTrue(RepublishCheck::needsLookup(new CandidateEvent(self::ENI - 1, 1, 100, CandidateEvent::KIND_CREATED), self::ENI));

        // None of the five live candidates needs a lookup: all were created published above the boundary.
        foreach (ChangeLog::candidateEvents(Records::load('live/changes-window-1155.json'), (int) Fixtures::meta()['window_start']) as $e) {
            $this->assertFalse(RepublishCheck::needsLookup($e, self::ENI), (string) $e->meetingId());
        }
    }

    public function test_lookup_params(): void
    {
        $e = new CandidateEvent(21494, 49032, self::utc('2026-10-18 20:55:30'), CandidateEvent::KIND_PUBLISHED_LATER);

        $this->assertSame(['meeting_id' => 21494, 'start_date' => '2025-10-18'], RepublishCheck::lookupParams($e, 12));
        $this->assertSame(['meeting_id' => 21494, 'start_date' => '2026-04-18'], RepublishCheck::lookupParams($e, 6));
    }

    public function test_prior_publish_is_republish(): void
    {
        // 21494: created published (49030), unpublished (49031), published again (49032), all inside the window.
        $events = $this->events('derived/several-publish-events.json');
        $republish = $events[49032];

        $v = RepublishCheck::evaluate($this->lookup($republish, 'derived/several-publish-events.json', 12), $republish, 12, self::CAP);
        $this->assertTrue($v->publishedBefore());
        $this->assertFalse($v->truncated());
        $this->assertFalse(RepublishCheck::passes($v, $republish, self::ENI));

        // The first event has nothing before it.
        $first = $events[49030];
        $v = RepublishCheck::evaluate(Records::load('derived/several-publish-events.json'), $first, 12, self::CAP);
        $this->assertFalse($v->publishedBefore());
        $this->assertTrue(RepublishCheck::passes($v, $first, self::ENI));
    }

    public function test_compares_change_id_not_date_int(): void
    {
        $info = Fixtures::raw('derived/same-second-pair.json')['_derived'];
        $history = Records::load('derived/same-second-pair.json');
        $events = $this->events('derived/same-second-pair.json');
        $this->assertSame([49011, 49013], array_keys($events));

        // 49011, 49012 and 49013 share one date_int. Only change_id says 49013 came after a publish.
        $this->assertSame([$info['date_int_of_pair']], array_values(array_unique(array_map(
            static fn (CandidateEvent $e): int => $e->dateInt(),
            $events
        ))));
        $earlierByDate = array_filter($history, static fn (ChangeRecord $r): bool => $r->dateInt() < $info['date_int_of_pair']);
        $this->assertSame([49010], array_values(array_map(static fn (ChangeRecord $r): int => $r->changeId(), $earlierByDate)));
        $this->assertFalse(array_values($earlierByDate)[0]->showsPublished());   // a date_int test would see no publish

        $second = RepublishCheck::evaluate($history, $events[49013], 12, self::CAP);
        $this->assertTrue($second->publishedBefore());
        $this->assertFalse(RepublishCheck::passes($second, $events[49013], self::ENI));

        $first = RepublishCheck::evaluate($history, $events[49011], 12, self::CAP);
        $this->assertFalse($first->publishedBefore());
        $this->assertTrue(RepublishCheck::passes($first, $events[49011], self::ENI));
    }

    public function test_dormancy_expired_counts_new(): void
    {
        // 21497: created published 400 days before the window, unpublished a day later, republished on window day 5.
        $info = Fixtures::raw('derived/dormancy-expired.json')['_derived'];
        $e = $this->events('derived/dormancy-expired.json')[$info['republish_change_id']];
        $this->assertSame($info['republish_date_int'], $e->dateInt());

        // The 12-month lookup starts after the old records, so the server leaves them out.
        $history = $this->lookup($e, 'derived/dormancy-expired.json', 12, $client);
        $this->assertSame([$info['republish_change_id']], array_map(static fn (ChangeRecord $r): int => $r->changeId(), $history));
        $this->assertSame('2025-10-20', $client->calls()[0]['params']['start_date']);
        $this->assertTrue(RepublishCheck::passes(RepublishCheck::evaluate($history, $e, 12, self::CAP), $e, self::ENI));

        // Judged on the full history too: the old records are outside the dormancy period.
        $full = Records::load('derived/dormancy-expired.json');
        $this->assertFalse(RepublishCheck::evaluate($full, $e, 12, self::CAP)->publishedBefore());

        // With a 24-month dormancy period the same event is a republish.
        $this->assertTrue(RepublishCheck::evaluate($this->lookup($e, 'derived/dormancy-expired.json', 24), $e, 24, self::CAP)->publishedBefore());
    }

    public function test_dormancy_boundary_to_the_second(): void
    {
        $publish = self::utc('2027-03-31 12:00:00');
        $from = Window::dormancyStart($publish, 1);
        $this->assertSame(self::utc('2027-02-28 12:00:00'), $from);
        $e = new CandidateEvent(21600, 900, $publish, CandidateEvent::KIND_PUBLISHED_LATER);

        $history = static fn (int $unpublishedAt): array => Records::parse([
            Records::row(800, 21600, $unpublishedAt - 3600, 'new', false, '1'),
            Records::row(801, 21600, $unpublishedAt, 'change', '1', '0'),
            Records::row(900, 21600, $publish, 'change', '0', '1'),
        ]);

        // Unpublished exactly one month before: not longer than the period, so a republish.
        $this->assertTrue(RepublishCheck::evaluate($history($from), $e, 1, self::CAP)->publishedBefore());
        // One second earlier: unpublished for longer than the period, so new.
        $this->assertFalse(RepublishCheck::evaluate($history($from - 1), $e, 1, self::CAP)->publishedBefore());

        // The lookup's start_date (2027-02-28) returns that whole day, which here includes the 11:00 creation
        // and the 11:59:59 unpublish: evaluate() still cuts at 12:00:00.
        $this->assertSame('2027-02-28', RepublishCheck::lookupParams($e, 1)['start_date']);
    }

    public function test_records_after_the_event_and_of_other_meetings_ignored(): void
    {
        $e = new CandidateEvent(21600, 900, 5000000, CandidateEvent::KIND_PUBLISHED_LATER);
        $history = Records::parse([
            Records::row(850, 21601, 4000000, 'change', '1', '1'),   // another meeting, published
            Records::row(899, 21600, 4900000, 'change', '0', '0'),
            Records::row(900, 21600, 5000000, 'change', '0', '1'),   // the event itself
            Records::row(901, 21600, 5000000, 'change', '1', '1'),   // same second, but after it
            Records::row(902, 21600, 4999999, 'change', '1', '0'),   // after it by change_id, though dated earlier
        ]);

        $this->assertFalse(RepublishCheck::evaluate($history, $e, 12, self::CAP)->publishedBefore());
    }

    public function test_restore_below_eni_with_prior_publish_rejected(): void
    {
        // 20500: created published 200 days before the window, deleted, then re-created ("restored") published in the window.
        $info = Fixtures::raw('derived/restore-published.json')['_derived'];
        $this->assertSame(self::ENI, $info['earliest_new_id']);
        $e = $this->events('derived/restore-published.json')[$info['restore_change_id']];
        $this->assertTrue($e->isCreated());
        $this->assertTrue(RepublishCheck::needsLookup($e, self::ENI));

        $v = RepublishCheck::evaluate($this->lookup($e, 'derived/restore-published.json', 12), $e, 12, self::CAP);
        $this->assertTrue($v->publishedBefore());
        $this->assertFalse(RepublishCheck::passes($v, $e, self::ENI));

        // With a 6-month dormancy period the earlier life (202 days before) no longer counts.
        $v = RepublishCheck::evaluate($this->lookup($e, 'derived/restore-published.json', 6), $e, 6, self::CAP);
        $this->assertFalse($v->publishedBefore());
        $this->assertTrue(RepublishCheck::passes($v, $e, self::ENI));
    }

    public function test_verdict_round_trips_for_the_lookup_cache(): void
    {
        foreach ([[false, false], [true, false], [false, true], [true, true]] as [$published, $truncated]) {
            $v = new HistoryVerdict($published, $truncated);
            $this->assertEquals($v, HistoryVerdict::fromArray($v->toArray()));
        }
        $this->assertSame(['published_before' => true, 'truncated' => false], (new HistoryVerdict(true, false))->toArray());
    }

    public function test_truncation_counts_only_the_meetings_own_records(): void
    {
        // Four of 21600's records (no creation) plus three of another meeting in the same response: 4 < cap 5.
        $rows = [
            Records::row(30, 21600, 1000, 'change', '0', '0'),
            Records::row(31, 21600, 2000, 'change', '0', '0'),
            Records::row(32, 21600, 3000, 'change', '0', '0'),
            Records::row(33, 21600, 4000, 'change', '0', '1'),
            Records::row(34, 21601, 1500, 'change', '1', '1'),
            Records::row(35, 21601, 2500, 'change', '1', '1'),
            Records::row(36, 21601, 3500, 'change', '1', '1'),
        ];
        $e = new CandidateEvent(21600, 33, 4000, CandidateEvent::KIND_PUBLISHED_LATER);

        $this->assertFalse(RepublishCheck::evaluate(Records::parse($rows), $e, 12, self::CAP)->truncated());

        // A fifth record of its own makes it truncated.
        $rows[] = Records::row(29, 21600, 500, 'change', '0', '0');
        $this->assertTrue(RepublishCheck::evaluate(Records::parse($rows), $e, 12, self::CAP)->truncated());
    }
}
