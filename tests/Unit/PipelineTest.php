<?php

namespace NewMeetings\Tests;

use NewMeetings\Core\BmltApi;
use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\ChangeRecord;
use NewMeetings\Core\Confirmer;
use NewMeetings\Core\NewMeeting;
use NewMeetings\Core\NewMeetingFinder;
use NewMeetings\Core\RepublishCheck;
use NewMeetings\Core\ServiceBodyTree;
use NewMeetings\Core\Truncation;
use NewMeetings\Core\Watermark;
use NewMeetings\Core\Window;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use PHPUnit\Framework\TestCase;

/**
 * Algorithm steps 1 to 5 chained over the live capture, the way the refresh (M4) will chain them.
 * The earliest new ID comes from the captured whole-server bootstrap
 * (no watermark state yet), and today's watermark entry from the region's ID-only search.
 */
class PipelineTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    /**
     * @param array<int, int> $services
     *
     * @return array{meetings: NewMeeting[], truncated: int[], watermark: array<string, int>, client: FixtureApiClient, eni: int, events: int, lookups: int}
     */
    private function pipeline(array $services, bool $recursive, int $days = 30, int $months = 12, ?FixtureApiClient $client = null, ?int $eni = null): array
    {
        $client = $client ?? new FixtureApiClient();
        $api = new BmltApi($client);
        $window = new Window(FixedClock::atCapture()->now(), $days);

        $tree = ServiceBodyTree::fromApi($api->serviceBodies(self::ROOT));
        $allowed = $tree->expand($services, $recursive);

        $cap = $api->serverInfo(self::ROOT)['changesPerMeeting'];

        // R2: no watermark state yet, so bootstrap the D-1 entry from the whole-server D-30..D-1 call.
        $watermark = [];
        if ($eni === null) {
            [$from, $to] = $window->bootstrapRange();
            $boot = ChangeLog::parse($api->changes(self::ROOT, ['start_date' => $from, 'end_date' => $to]));
            $bootMax = Watermark::maxIdInRecords($boot, $window->boundaryEnd());
            if ($bootMax !== null) {
                $watermark[$window->boundaryDay()] = $bootMax;
            }
            // No records at all: no boundary, no entry saved, and the ID rule treats nothing as new (the M4 rule).
            $eni = Watermark::earliestNewId($watermark, $window->boundaryDay()) ?? Watermark::MAX_ID + 1;
        }

        $rows = [];
        foreach ($tree->queryBodiesFor($services) as $body) {
            $rows = array_merge($rows, $api->changes(self::ROOT, ['start_date' => $window->changesStartDate(), 'service_body_id' => $body]));
        }
        $records = ChangeLog::parse($rows);
        $events = ChangeLog::candidateEvents($records, $window->start());
        $byMeeting = ChangeLog::byMeeting($records);
        $truncated = Truncation::truncatedMeetingIds($byMeeting, $cap);

        // R4: today's watermark observation.
        $ids = $api->idsInBodies(self::ROOT, $tree->queryBodiesFor($services));
        $watermark = Watermark::merge($watermark, [$window->today() => max(Watermark::maxIdInSearch($ids), Watermark::maxIdInRecords($records) ?? 0)]);

        $verdicts = [];
        foreach ($events as $e) {
            if (RepublishCheck::needsLookup($e, $eni)) {
                $history = ChangeLog::parse($api->changes(self::ROOT, RepublishCheck::lookupParams($e, $months)));
                $verdicts[$e->changeId()] = RepublishCheck::evaluate($history, $e, $months, $cap);
            }
        }
        $found = NewMeetingFinder::find($events, $verdicts, $truncated, $byMeeting, $eni, $watermark, $window->start(), $months);
        $firstPublish = array_map(static fn (array $f): int => $f['first_publish'], $found);
        $search = $firstPublish === [] ? [] : $api->searchByIds(self::ROOT, array_keys($firstPublish));

        return [
            'meetings' => Confirmer::confirm($search, $allowed, $firstPublish, NewMeetingFinder::viaTruncation($found)),
            'truncated' => $truncated,
            'watermark' => $watermark,
            'client' => $client,
            'eni' => $eni,
            'events' => count($events),
            'lookups' => count($verdicts),
        ];
    }

    /**
     * @param NewMeeting[] $meetings
     *
     * @return array<int, array{int, string, string, string, string}>
     */
    private function table(array $meetings): array
    {
        return array_map(static fn (NewMeeting $m): array => [
            $m->id(),
            gmdate('Y-m-d H:i:s', $m->firstPublishTs()),
            (string) $m->row()['meeting_name'],
            (string) $m->row()['service_body_bigint'],
            $m->row()['weekday_tinyint'] . ' ' . $m->row()['start_time'],
        ], $meetings);
    }

    public function test_region_1155_live_window(): void
    {
        $result = $this->pipeline([1155], true);

        $this->assertSame(21418, $result['eni']);
        $this->assertSame(5, $result['events']);
        $this->assertSame(0, $result['lookups']);
        $this->assertSame([
            [21480, '2026-11-10 00:12:25', 'Hang in There', '1157', '4 09:00:00'],
            [21479, '2026-11-10 00:09:21', 'Hang in There', '1157', '4 09:00:00'],
            [21430, '2026-10-24 22:04:48', 'The Chatterbox', '1162', '3 18:00:00'],
        ], $this->table($result['meetings']));

        $calls = array_map(static fn (array $c): string => $c['switcher'] . ' ' . json_encode($c['params']), $result['client']->calls());
        $this->assertSame([
            'GetServiceBodies []',
            'GetServerInfo []',
            'GetChanges {"start_date":"2026-09-15","end_date":"2026-10-14"}',
            'GetChanges {"start_date":"2026-10-14","service_body_id":1155}',
            'GetSearchResults {"services[]":[1155],"recursive":1,"advanced_published":0,"data_field_key":"id_bigint"}',
            'GetSearchResults {"meeting_ids[]":[21429,21430,21431,21479,21480]}',
        ], $calls);
        $this->assertSame([], $result['truncated']);
        $this->assertSame(['2026-10-14' => 21417, '2026-11-14' => 21480], $result['watermark']);
        $this->assertSame([false, false, false], array_map(static fn (NewMeeting $m): bool => $m->viaTruncation(), $result['meetings']));

        fwrite(STDERR, PHP_EOL . 'Golden list, region 1155, captured window (first publish UTC, newest first):' . PHP_EOL);
        foreach ($this->table($result['meetings']) as $row) {
            fwrite(STDERR, '  ' . implode(' | ', $row) . PHP_EOL);
        }
    }

    public function test_areas_use_the_region_query_body(): void
    {
        $area1157 = $this->pipeline([1157], true);
        $this->assertSame([21480, 21479], array_map(static fn (NewMeeting $m): int => $m->id(), $area1157['meetings']));
        $this->assertSame(1155, $area1157['client']->callsTo('GetChanges')[1]['params']['service_body_id']);
        $this->assertSame([1155], $area1157['client']->callsTo('GetSearchResults')[0]['params']['services[]']);

        // 1163 (the spec's area example) had no new meetings in the captured window.
        $this->assertSame([], $this->pipeline([1163], true)['meetings']);
        $this->assertSame([21430], array_map(static fn (NewMeeting $m): int => $m->id(), $this->pipeline([1162], false)['meetings']));
    }

    public function test_shorter_window_drops_older_meetings(): void
    {
        // 7 days back from Nov 14 20:55:30 UTC starts Nov 7: only the two Nov 10 creations remain. The capture has
        // no bootstrap for that window, so the boundary is given (any value at or below 21479 gives this list).
        $result = $this->pipeline([1155], true, 7, 12, null, 21418);

        $this->assertSame([21480, 21479], array_map(static fn (NewMeeting $m): int => $m->id(), $result['meetings']));
    }

    public function test_no_search_call_without_candidates(): void
    {
        $client = (new FixtureApiClient())->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');
        $result = $this->pipeline([1155], true, 30, 12, $client);

        $this->assertSame([], $result['meetings']);
        // Only the ID-only watermark search: never GetSearchResults&meeting_ids[] with no IDs (Delta N1).
        $search = $client->callsTo('GetSearchResults');
        $this->assertCount(1, $search);
        $this->assertArrayNotHasKey('meeting_ids[]', $search[0]['params']);
    }

    public function test_change_records_are_not_display_rows(): void
    {
        $window = ChangeLog::parse((new BmltApi(new FixtureApiClient()))->changes(self::ROOT, ['start_date' => '2026-10-14', 'service_body_id' => 1155]));
        $this->assertContainsOnlyInstancesOf(ChangeRecord::class, $window);
        $this->assertCount(23, $window);
    }

    public function test_empty_bootstrap_sets_no_boundary(): void
    {
        // A quiet server: the whole-server D-30..D-1 call returns nothing. No D-1 entry is made, and the earliest
        // new ID is not 1 (which would make every truncated old meeting new).
        $client = (new FixtureApiClient())->route('GetChanges', ['end_date' => '2026-10-14'], 'derived/window-empty.json');
        $result = $this->pipeline([1155], true, 30, 12, $client);

        $this->assertSame(Watermark::MAX_ID + 1, $result['eni']);
        $this->assertSame(['2026-11-14' => 21480], $result['watermark']);
        // Every created event now gets the defensive restore lookup; each history has its creation record.
        $this->assertSame(5, $result['lookups']);
        $this->assertSame([21480, 21479, 21430], array_map(static fn (NewMeeting $m): int => $m->id(), $result['meetings']));
    }
}
