<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\ChangeRecord;
use NewMeetings\Core\Confirmer;
use NewMeetings\Core\HistoryVerdict;
use NewMeetings\Core\NewMeeting;
use NewMeetings\Core\NewMeetingFinder;
use NewMeetings\Core\RepublishCheck;
use NewMeetings\Core\ServiceBodyTree;
use NewMeetings\Core\Truncation;
use NewMeetings\Core\Window;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

/**
 * The change-log cap rules (spec §Change-log cap, "Rules") and Algorithm step 4.
 */
class RulesTest extends TestCase
{
    private const CAP = 5;

    /** Earliest new ID from the captured bootstrap: the D-1 (2026-10-14) entry 21417, plus 1. */
    private const ENI = 21418;

    /** D-1 entry only, as the bootstrap leaves it. */
    private const WATERMARK = ['2026-10-14' => 21417];

    private function windowStart(): int
    {
        return (int) Fixtures::meta()['window_start'];
    }

    /**
     * Steps 1, 2 and 4 over $records, treated as the window response and as every lookup's history.
     *
     * @param ChangeRecord[]     $records
     * @param array<string, int> $watermark
     *
     * @return array<int, array{first_publish: int, via_truncation: bool}>
     */
    private function find(array $records, array $watermark = self::WATERMARK, int $eni = self::ENI, ?int $start = null): array
    {
        $start = $start ?? $this->windowStart();
        $events = ChangeLog::candidateEvents($records, $start);
        $verdicts = [];
        foreach ($events as $e) {
            if (RepublishCheck::needsLookup($e, $eni)) {
                $verdicts[$e->changeId()] = RepublishCheck::evaluate($records, $e, 12, self::CAP);
            }
        }
        $byMeeting = ChangeLog::byMeeting($records);

        return NewMeetingFinder::find($events, $verdicts, Truncation::truncatedMeetingIds($byMeeting, self::CAP), $byMeeting, $eni, $watermark, $start, 12);
    }

    /**
     * Step 3 against the synthetic search rows, whole region.
     *
     * @param array<int, array{first_publish: int, via_truncation: bool}> $found
     *
     * @return array<int, array{int, int, bool}> [id, first publish, via truncation]
     */
    private function confirm(array $found, string $search = 'derived/search-synthetic.json'): array
    {
        $tree = ServiceBodyTree::fromApi(Fixtures::load('live/service-bodies.json'));
        $meetings = Confirmer::confirm(
            Fixtures::load($search),
            $tree->expand([1155], true),
            array_map(static fn (array $f): int => $f['first_publish'], $found),
            NewMeetingFinder::viaTruncation($found)
        );

        return array_map(static fn (NewMeeting $m): array => [$m->id(), $m->firstPublishTs(), $m->viaTruncation()], $meetings);
    }

    public function test_truncated_high_id_new_with_estimated_date(): void
    {
        // 21490: five 1->1 edits on window days 1-5, no creation record, ID >= 21418. No event at all.
        $records = Records::load('derived/truncated-high-id.json');
        $start = $this->windowStart();
        $oldest = Fixtures::raw('derived/truncated-high-id.json')['_derived']['oldest_record_date_int'];
        $this->assertSame($start + 86400, $oldest);
        $this->assertSame([], ChangeLog::candidateEvents($records, $start));

        // The first entry reaching 21490 is D (2026-10-15): 00:00 UTC is before the window start, so it clamps to it.
        $found = $this->find($records, self::WATERMARK + ['2026-10-15' => 21490]);
        $this->assertSame([21490 => ['first_publish' => $start, 'via_truncation' => true]], $found);
        $this->assertSame([[21490, 1792097730, true]], $this->confirm($found));

        // Reached only on 2026-10-20: the oldest surviving record (2026-10-16 20:55:30) is earlier, so it wins.
        $found = $this->find($records, self::WATERMARK + ['2026-10-20' => 21490]);
        $this->assertSame(['first_publish' => $oldest, 'via_truncation' => true], $found[21490]);
        $this->assertSame('2026-10-16 20:55:30', gmdate('Y-m-d H:i:s', $found[21490]['first_publish']));

        // Reached on 2026-10-16 at 00:00, before that record: the watermark day wins (Delta N12, 00:00 UTC).
        $found = $this->find($records, self::WATERMARK + ['2026-10-16' => 21495]);
        $this->assertSame(Window::dayStart('2026-10-16'), $found[21490]['first_publish']);

        // No entry reaches it (today's observation not merged yet): the oldest record alone.
        $this->assertSame($oldest, $this->find($records)[21490]['first_publish']);
    }

    public function test_truncated_low_id_not_new(): void
    {
        // 19999: the same five edits, but an ID below 21418. It existed before the window: not new.
        $records = Records::load('derived/truncated-low-id.json');
        $this->assertSame([19999], Truncation::truncatedMeetingIds(ChangeLog::byMeeting($records), self::CAP));

        $this->assertSame([], $this->find($records, self::WATERMARK + ['2026-10-20' => 21500]));
        // The search would return it (it is published), so only the rule keeps it out.
        $this->assertContains('19999', array_column(Fixtures::load('derived/search-synthetic.json'), 'id_bigint'));

        // The boundary itself: at the earliest new ID it is new, one below it is not.
        $this->assertArrayHasKey(19999, $this->find($records, [], 19999));
        $this->assertSame([], $this->find($records, [], 20000));
    }

    public function test_over_cap_counts_as_truncated(): void
    {
        $found = $this->find(Records::load('derived/over-cap.json'));

        $this->assertSame([21491 => ['first_publish' => $this->windowStart() + 86400, 'via_truncation' => true]], $found);
    }

    public function test_truncated_history_no_publish_low_id_not_new(): void
    {
        // 19998 and 21492: four unpublished edits then a 0->1 publish, five records, no creation record.
        $info = Fixtures::raw('derived/truncated-zero-to-one.json')['_derived'];
        $records = Records::load('derived/truncated-zero-to-one.json');
        $events = ChangeLog::candidateEvents($records, $this->windowStart());
        $this->assertSame([49084, 49094], array_map(static fn ($e): int => $e->changeId(), $events));

        $verdicts = [];
        foreach ($events as $e) {
            $v = RepublishCheck::evaluate($records, $e, 12, self::CAP);
            $this->assertFalse($v->publishedBefore());   // nothing shows it published before
            $this->assertTrue($v->truncated());          // but the history may have lost that
            $verdicts[$e->meetingId()] = RepublishCheck::passes($v, $e, self::ENI);
        }
        $this->assertSame([19998 => false, 21492 => true], $verdicts);

        // 19998 is not new. 21492 is, dated by its surviving publish record (Delta P1 case (a)), not by the
        // oldest record: its four earlier edits show it unpublished.
        $found = $this->find($records);
        $this->assertSame($info['oldest_record_date_int'] + 4 * 86400, $info['publish_date_int']);
        $this->assertSame([21492 => ['first_publish' => $info['publish_date_int'], 'via_truncation' => false]], $found);
        $this->assertSame([[21492, $info['publish_date_int'], false]], $this->confirm($found));
    }

    public function test_truncated_lookup_history_low_id_event_rejected(): void
    {
        // A 0->1 event whose own lookup is truncated with no publish, for a meeting not truncated in the window
        // (only the publish is in the window): the ID rule alone decides.
        $history = Records::parse([
            Records::row(10, 20100, 1000, 'change', '0', '0'),
            Records::row(11, 20100, 2000, 'change', '0', '0'),
            Records::row(12, 20100, 3000, 'change', '0', '0'),
            Records::row(13, 20100, 4000, 'change', '0', '0'),
            Records::row(14, 20100, $this->windowStart() + 10, 'change', '0', '1'),
        ]);
        $event = ChangeLog::candidateEvents($history, $this->windowStart())[0];
        $v = RepublishCheck::evaluate($history, $event, 12, self::CAP);

        $this->assertTrue($v->truncated());
        $this->assertFalse(RepublishCheck::passes($v, $event, self::ENI));
        $this->assertTrue(RepublishCheck::passes($v, $event, 20100));
        // Not truncated (cap 6): the same history proves a first publish.
        $this->assertTrue(RepublishCheck::passes(RepublishCheck::evaluate($history, $event, 12, 6), $event, self::ENI));
        // Unlimited cap: never truncated.
        $this->assertFalse(RepublishCheck::evaluate($history, $event, 12, 0)->truncated());
    }

    public function test_republish_still_fails_when_truncated(): void
    {
        $history = Records::parse([
            Records::row(20, 21600, 1000, 'change', '1', '1'),
            Records::row(21, 21600, 2000, 'change', '1', '0'),
            Records::row(22, 21600, 3000, 'change', '0', '0'),
            Records::row(23, 21600, 4000, 'change', '0', '0'),
            Records::row(24, 21600, 5000, 'change', '0', '1'),
        ]);
        $event = ChangeLog::candidateEvents($history, 0)[0];
        $v = RepublishCheck::evaluate($history, $event, 1200, self::CAP);

        $this->assertTrue($v->publishedBefore());
        $this->assertTrue($v->truncated());
        $this->assertFalse(RepublishCheck::passes($v, $event, self::ENI));
    }

    public function test_pruned_deleted_meeting_21028_absent(): void
    {
        // 21028, created January 2026, edited four times, deleted Jan 24: the deletion pruned its creation record.
        $records = Records::load('live/history/named-21028.json');
        $this->assertTrue(Truncation::isTruncated($records, self::CAP));

        // A 30-day window the day after the deletion, with the boundary below 21028.
        $clock = new FixedClock(1769278079 + 86400);
        $window = new Window($clock->now(), 30);
        $this->assertSame('2025-12-26', $window->startDay());
        $found = $this->find($records, ['2025-12-25' => 21000, '2026-01-07' => 21030], 21001, $window->start());
        $this->assertSame([21028 => ['first_publish' => Window::dayStart('2026-01-07'), 'via_truncation' => true]], $found);

        // The search (published, not deleted) does not return it, so it is not listed.
        $this->assertNotContains('21028', array_column(Fixtures::load('live/search-candidates.json'), 'id_bigint'));
        $this->assertSame([], $this->confirm($found, 'live/search-candidates.json'));
    }

    public function test_region_fixture_truncation_hits(): void
    {
        $byMeeting = ChangeLog::byMeeting(Records::load('live/changes-window-1155.json'));
        $hits = Truncation::truncatedMeetingIds($byMeeting, self::CAP);

        fwrite(STDERR, PHP_EOL . 'Truncated histories in the captured 1155 window (cap ' . self::CAP . '): '
            . ($hits === [] ? '(none)' : implode(', ', $hits)) . PHP_EOL);
        $this->assertSame([], $hits);

        // Had the cap been 4, 21320 (four edits) would qualify; 21429 (four records with its creation) would not.
        $this->assertSame([21320], Truncation::truncatedMeetingIds($byMeeting, 4));
    }

    /**
     * Steps 1, 2 and 4 for one truncated meeting at 21600 (above the boundary) built from inline rows.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return array<int, array{first_publish: int, via_truncation: bool}>
     */
    private function findRows(array $rows, array $watermark = self::WATERMARK): array
    {
        $records = Records::parse($rows);
        $this->assertSame([21600], Truncation::truncatedMeetingIds(ChangeLog::byMeeting($records), self::CAP));

        return $this->find($records, $watermark);
    }

    private function day(int $n): int
    {
        return $this->windowStart() + $n * 86400;
    }

    public function test_p1_a_dated_by_earliest_surviving_publish(): void
    {
        // Edits while unpublished, a 0->1 on day 3, an unpublish, and a second 0->1 on day 5.
        $found = $this->findRows([
            Records::row(901, 21600, $this->day(1), 'change', '0', '0'),
            Records::row(902, 21600, $this->day(2), 'change', '0', '0'),
            Records::row(903, 21600, $this->day(3), 'change', '0', '1'),
            Records::row(904, 21600, $this->day(4), 'change', '1', '0'),
            Records::row(905, 21600, $this->day(5), 'change', '0', '1'),
        ], self::WATERMARK + ['2026-10-15' => 21600]);   // the estimate would give the window start

        $this->assertSame([21600 => ['first_publish' => $this->day(3), 'via_truncation' => false]], $found);
    }

    public function test_p1_a_earliest_by_change_id(): void
    {
        // Two publish records whose dates disagree with their change_ids: the lower change_id (dated day 4) wins.
        $found = $this->findRows([
            Records::row(911, 21600, $this->day(1), 'change', '0', '0'),
            Records::row(912, 21600, $this->day(4), 'change', '0', '1'),
            Records::row(913, 21600, $this->day(2), 'change', '1', '0'),
            Records::row(914, 21600, $this->day(5), 'change', '0', '1'),
            Records::row(915, 21600, $this->day(6), 'change', '1', '1'),
        ]);

        $this->assertSame([21600 => ['first_publish' => $this->day(4), 'via_truncation' => false]], $found);
    }

    public function test_p1_a_publish_before_the_window_is_not_new(): void
    {
        // The only publish is on the padding day D-1, before the exact window start: first published outside the window.
        $found = $this->findRows([
            Records::row(921, 21600, $this->windowStart() - 3600, 'change', '0', '1'),
            Records::row(922, 21600, $this->day(1), 'change', '1', '1'),
            Records::row(923, 21600, $this->day(2), 'change', '1', '1'),
            Records::row(924, 21600, $this->day(3), 'change', '1', '1'),
            Records::row(925, 21600, $this->day(4), 'change', '1', '1'),
        ]);

        $this->assertSame([], $found);
    }

    public function test_p1_overrides_the_event_path_for_truncated_meetings(): void
    {
        // A passing verdict for the in-window 0->1 (say, cached from a lookup that started after the first publish)
        // does not decide: the surviving records date the first publish before the window, so it is not new.
        $records = Records::parse([
            Records::row(926, 21600, $this->windowStart() - 3600, 'change', '0', '1'),
            Records::row(927, 21600, $this->day(1), 'change', '1', '0'),
            Records::row(928, 21600, $this->day(2), 'change', '0', '1'),
            Records::row(929, 21600, $this->day(3), 'change', '1', '1'),
            Records::row(930, 21600, $this->day(4), 'change', '1', '1'),
        ]);
        $events = ChangeLog::candidateEvents($records, $this->windowStart());
        $this->assertSame([928], array_map(static fn ($e): int => $e->changeId(), $events));
        $byMeeting = ChangeLog::byMeeting($records);

        $this->assertSame([], NewMeetingFinder::find($events, [928 => new HistoryVerdict(false, true)], [21600], $byMeeting, self::ENI, [], $this->windowStart(), 12));
        $this->assertSame([21600 => ['first_publish' => $this->day(2), 'via_truncation' => false]], NewMeetingFinder::find($events, [928 => new HistoryVerdict(false, true)], [], $byMeeting, self::ENI, [], $this->windowStart(), 12));
    }

    public function test_p1_b_republish_falls_back_to_the_estimate(): void
    {
        // The oldest record is an unpublish (before.published = 1), so the 0->1 on day 3 is a republish: the meeting
        // was published before its oldest surviving record, and the estimate dates it.
        $found = $this->findRows([
            Records::row(931, 21600, $this->day(1), 'change', '1', '0'),
            Records::row(932, 21600, $this->day(2), 'change', '0', '0'),
            Records::row(933, 21600, $this->day(3), 'change', '0', '1'),
            Records::row(934, 21600, $this->day(4), 'change', '1', '1'),
            Records::row(935, 21600, $this->day(5), 'change', '1', '1'),
        ]);

        $this->assertSame([21600 => ['first_publish' => $this->day(1), 'via_truncation' => true]], $found);
    }

    public function test_p1_b_already_published_edits_use_the_estimate(): void
    {
        // Only 1->1 edits survive: the earlier of the oldest record (day 2) and the first watermark day reaching 21600.
        $rows = [
            Records::row(941, 21600, $this->day(2), 'change', '1', '1'),
            Records::row(942, 21600, $this->day(3), 'change', '1', '1'),
            Records::row(943, 21600, $this->day(4), 'change', '1', '1'),
            Records::row(944, 21600, $this->day(5), 'change', '1', '1'),
            Records::row(945, 21600, $this->day(6), 'change', '1', '1'),
        ];

        $this->assertSame([21600 => ['first_publish' => $this->day(2), 'via_truncation' => true]], $this->findRows($rows));
        $this->assertSame(
            [21600 => ['first_publish' => Window::dayStart('2026-10-17'), 'via_truncation' => true]],
            $this->findRows($rows, self::WATERMARK + ['2026-10-17' => 21600])
        );
        $this->assertSame(
            [21600 => ['first_publish' => $this->windowStart(), 'via_truncation' => true]],
            $this->findRows($rows, self::WATERMARK + ['2026-10-15' => 21600])
        );
    }

    public function test_p1_c_never_shown_published_is_not_new(): void
    {
        // Five unpublished edits: no surviving record shows the meeting published.
        $found = $this->findRows([
            Records::row(951, 21600, $this->day(1), 'change', '0', '0'),
            Records::row(952, 21600, $this->day(2), 'change', '0', '0'),
            Records::row(953, 21600, $this->day(3), 'change', '0', '0'),
            Records::row(954, 21600, $this->day(4), 'change', '0', '0'),
            Records::row(955, 21600, $this->day(5), 'change', '0', '0'),
        ], self::WATERMARK + ['2026-10-15' => 21600]);

        $this->assertSame([], $found);
    }

    public function test_created_unpublished_edited_four_times_then_published(): void
    {
        // Created unpublished (day 1), four 0->0 edits (days 2-5), published (day 6): six records against a cap of 5.
        $full = [
            Records::row(960, 21600, $this->day(1), 'new', false, '0'),
            Records::row(961, 21600, $this->day(2), 'change', '0', '0'),
            Records::row(962, 21600, $this->day(3), 'change', '0', '0'),
            Records::row(963, 21600, $this->day(4), 'change', '0', '0'),
            Records::row(964, 21600, $this->day(5), 'change', '0', '0'),
            Records::row(965, 21600, $this->day(6), 'change', '0', '1'),
        ];
        $expected = [21600 => ['first_publish' => $this->day(6), 'via_truncation' => false]];

        // With nothing pruned, the creation record survives: the normal event path dates it by the publish.
        $this->assertSame([], Truncation::truncatedMeetingIds(ChangeLog::byMeeting(Records::parse($full)), self::CAP + 1));
        $records = Records::parse($full);
        $events = ChangeLog::candidateEvents($records, $this->windowStart());
        $verdicts = [965 => RepublishCheck::evaluate($records, $events[0], 12, self::CAP + 1)];
        $this->assertSame($expected, NewMeetingFinder::find($events, $verdicts, [], ChangeLog::byMeeting($records), self::ENI, self::WATERMARK, $this->windowStart(), 12));

        // The server keeps the last 5: the creation record is pruned, the history is truncated, and the date is the same.
        $this->assertSame($expected, $this->findRows(array_slice($full, 1)));
    }
}
