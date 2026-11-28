<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\BmltApi;
use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\ChangeRecord;
use NewMeetings\Core\Watermark;
use NewMeetings\Core\Window;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use NewMeetings\Tests\Fakes\Records;
use PHPUnit\Framework\TestCase;

class WatermarkTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    public function test_eni_is_d_minus_1_plus_1(): void
    {
        $entries = ['2026-10-13' => 21410, '2026-10-14' => 21417, '2026-10-15' => 21425, '2026-11-14' => 21480];
        $window = new Window(FixedClock::atCapture()->now(), 30);

        // A window starting on D = 2026-10-15 reads the D-1 entry, never D's or today's.
        $this->assertSame('2026-10-14', $window->boundaryDay());
        $this->assertSame(21418, Watermark::earliestNewId($entries, $window->boundaryDay()));
        $this->assertSame(21426, Watermark::earliestNewId($entries, '2026-10-15'));
    }

    public function test_missing_entry_null(): void
    {
        $entries = ['2026-10-13' => 21410, '2026-10-15' => 21425];

        $this->assertNull(Watermark::earliestNewId($entries, '2026-10-14'));   // no entry for D-1: bootstrap
        $this->assertNull(Watermark::earliestNewId([], '2026-10-14'));
    }

    public function test_normalise_never_decreasing(): void
    {
        $entries = [
            '2026-10-16' => 21400,      // a dip (region-scoped observation after a whole-server bootstrap)
            '2026-10-14' => 21417,
            '2026-10-15' => '21425',    // string IDs are accepted
            'yesterday' => 99999,       // not a day: dropped
            '2026-02-30' => 99999,      // not a real date: dropped
            '2026-10-17' => -1,         // dropped
            '2026-10-18' => 21430,
        ];

        $this->assertSame(
            ['2026-10-14' => 21417, '2026-10-15' => 21425, '2026-10-16' => 21425, '2026-10-18' => 21430],
            Watermark::normalise($entries)
        );
        // earliestNewId() reads the normalised view: the dip at 10-16 is lifted to 21425.
        $this->assertSame(21426, Watermark::earliestNewId($entries, '2026-10-16'));
    }

    public function test_merge_takes_the_higher_entry_and_commutes(): void
    {
        $a = ['2026-10-14' => 21417, '2026-11-13' => 21478];
        $b = ['2026-10-14' => 21410, '2026-11-13' => 21479, '2026-11-14' => 21480];

        $expected = ['2026-10-14' => 21417, '2026-11-13' => 21479, '2026-11-14' => 21480];
        $this->assertSame($expected, Watermark::merge($a, $b));
        $this->assertSame($expected, Watermark::merge($b, $a));
        $this->assertSame($expected, Watermark::merge($expected, $expected));
    }

    public function test_prune_max_days_plus_week(): void
    {
        // Longest window 30 days: keep 38 days back from today. Today's 30-day window needs D-1 = 2026-10-14.
        $this->assertSame(38, Watermark::keepDays(30));
        $entries = ['2026-10-06' => 21400, '2026-10-07' => 21401, '2026-10-14' => 21417, '2026-11-14' => 21480];

        $kept = Watermark::prune($entries, '2026-11-14', Watermark::keepDays(30));
        $this->assertSame(['2026-10-07' => 21401, '2026-10-14' => 21417, '2026-11-14' => 21480], $kept);

        $window = new Window(FixedClock::atCapture()->now(), 30);
        $this->assertArrayHasKey($window->boundaryDay(), $kept);

        // Normalised before pruning, so the oldest kept day keeps what earlier days carried.
        $this->assertSame(['2026-10-07' => 21500, '2026-10-08' => 21500], Watermark::prune(['2026-10-06' => 21500, '2026-10-07' => 21401, '2026-10-08' => 21402], '2026-11-14', 38));
    }

    public function test_first_day_reaching(): void
    {
        $entries = ['2026-10-14' => 21417, '2026-10-20' => 21489, '2026-10-21' => 21490, '2026-10-22' => 21495];

        $this->assertSame('2026-10-21', Watermark::firstDayReaching($entries, 21490));
        $this->assertSame('2026-10-14', Watermark::firstDayReaching($entries, 21000));
        $this->assertSame('2026-10-22', Watermark::firstDayReaching($entries, 21495));
        $this->assertNull(Watermark::firstDayReaching($entries, 21496));
        $this->assertSame('2026-10-20', Watermark::firstDayReaching(['2026-10-20' => 21495, '2026-10-21' => 21400], 21490));
    }

    public function test_max_id_in_records_respects_until(): void
    {
        $info = Fixtures::raw('derived/bootstrap-boundary.json')['_derived'];
        $records = Records::load('derived/bootstrap-boundary.json');
        $window = new Window(FixedClock::atCapture()->now(), 30);
        $this->assertSame($info['boundary_ts'], $window->boundaryEnd());

        // The record at D-1 23:59:59 counts; the two on day D do not.
        $this->assertSame(21418, Watermark::maxIdInRecords($records, $window->boundaryEnd()));
        $this->assertSame($info['max_id_until_boundary'], Watermark::maxIdInRecords($records, $window->boundaryEnd()));
        $this->assertSame(21417, Watermark::maxIdInRecords($records, $window->boundaryEnd() - 1));
        $this->assertSame(21426, Watermark::maxIdInRecords($records));          // unbounded: too high
        $this->assertSame(21425, Watermark::maxIdInRecords($records, $window->boundaryEnd() + 1));
        $this->assertNull(Watermark::maxIdInRecords([]));
        $this->assertNull(Watermark::maxIdInRecords($records, Window::dayStart('2026-09-01')));   // nothing that early
    }

    public function test_bootstrap_from_the_live_capture(): void
    {
        $client = new FixtureApiClient();
        $window = new Window(FixedClock::atCapture()->now(), 30);
        [$from, $to] = $window->bootstrapRange();
        $records = ChangeLog::parse((new BmltApi($client))->changes(self::ROOT, ['start_date' => $from, 'end_date' => $to]));

        $this->assertSame(['start_date' => '2026-09-15', 'end_date' => '2026-10-14'], $client->calls()[0]['params']);
        $this->assertArrayNotHasKey('service_body_id', $client->calls()[0]['params']);
        $this->assertCount(219, $records);
        $max = Watermark::maxIdInRecords($records, $window->boundaryEnd());
        $this->assertSame(21417, $max);
        $this->assertSame(21418, Watermark::earliestNewId([$window->boundaryDay() => $max], $window->boundaryDay()));

        // All five live candidates are above that boundary.
        foreach (Fixtures::load('live/_candidates.json') as $c) {
            $this->assertGreaterThan($max, (int) $c['meeting_id']);
        }
    }

    public function test_max_id_in_search_includes_unpublished(): void
    {
        $all = Fixtures::load('live/ids-1155-all.json');
        $published = Fixtures::load('live/ids-1155-published.json');

        $this->assertSame(575, count($all));
        $this->assertSame(379, count($published));
        $this->assertSame([], array_diff(array_column($published, 'id_bigint'), array_column($all, 'id_bigint')));
        $unpublished = array_values(array_diff(array_column($all, 'id_bigint'), array_column($published, 'id_bigint')));
        $this->assertCount(196, $unpublished);
        $this->assertSame(21193, Watermark::maxIdInSearch(array_map(static fn (string $id): array => ['id_bigint' => $id], $unpublished)));

        $this->assertSame(21480, Watermark::maxIdInSearch($all));
        $this->assertSame(21480, Watermark::maxIdInSearch($published));
        $this->assertSame(7, Watermark::maxIdInSearch([['id_bigint' => '7'], ['id_bigint' => 'x'], 'junk', ['other' => '99'], ['id_bigint' => 3]]));
        $this->assertSame(0, Watermark::maxIdInSearch([]));
    }

    public function test_empty_bootstrap_gives_no_boundary(): void
    {
        // A whole-server bootstrap with no records: no max ID, so no entry, so no earliest new ID (not 1).
        $window = new Window(FixedClock::atCapture()->now(), 30);
        $client = (new FixtureApiClient())->route('GetChanges', ['end_date' => '2026-10-14'], 'derived/window-empty.json');
        [$from, $to] = $window->bootstrapRange();
        $records = ChangeLog::parse((new BmltApi($client))->changes(self::ROOT, ['start_date' => $from, 'end_date' => $to]));

        $this->assertSame([], $records);
        $this->assertNull(Watermark::maxIdInRecords($records, $window->boundaryEnd()));

        // A 0 that reached storage anyway (older code) is dropped, never read as "earliest new ID 1".
        $this->assertSame([], Watermark::normalise(['2026-10-14' => 0, '2026-10-15' => '0']));
        $this->assertNull(Watermark::earliestNewId(['2026-10-14' => 0], '2026-10-14'));
        $this->assertNull(Watermark::firstDayReaching(['2026-10-14' => 0], 1));
    }

    public function test_oversized_ids_rejected(): void
    {
        $huge = '99999999999999999999';   // 20 digits: (int) saturates to PHP_INT_MAX
        $max18 = '999999999999999999';

        $this->assertSame(21480, Watermark::maxIdInSearch([['id_bigint' => '21480'], ['id_bigint' => $huge], ['id_bigint' => PHP_INT_MAX]]));
        $this->assertSame(Watermark::MAX_ID, Watermark::maxIdInSearch([['id_bigint' => $max18]]));
        $this->assertSame(0, Watermark::maxIdInSearch([['id_bigint' => '1234567890123456789']]));   // 19 digits

        $this->assertSame(['2026-10-14' => 21417], Watermark::normalise(['2026-10-14' => 21417, '2026-10-15' => $huge, '2026-10-16' => PHP_INT_MAX]));
        $this->assertSame(21418, Watermark::earliestNewId(['2026-10-14' => 21417, '2026-10-13' => $huge], '2026-10-14'));
        $this->assertSame(Watermark::MAX_ID + 1, Watermark::earliestNewId(['2026-10-14' => $max18], '2026-10-14'));

        // A change record whose meeting_id overflowed to PHP_INT_MAX when cast does not raise the boundary.
        $records = Records::parse([Records::row(1, 21417, 100, 'new', false, '1'), Records::row(2, 21418, 200, 'new', false, '1')]);
        $overflowed = ChangeRecord::fromArray(['meeting_id' => $huge] + Records::row(3, 1, 150, 'new', false, '1'));
        $this->assertSame(PHP_INT_MAX, $overflowed->meetingId());
        $records[] = $overflowed;
        $this->assertSame(21418, Watermark::maxIdInRecords($records));
        $this->assertSame(21417, Watermark::maxIdInRecords($records, 150));
    }
}
