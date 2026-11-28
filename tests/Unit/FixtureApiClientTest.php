<?php

namespace NewMeetings\Tests;

use LogicException;
use NewMeetings\Core\ApiException;
use NewMeetings\Tests\Fakes\FixedClock;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;

/**
 * The fake that later milestones build on: it must filter like the server or its tests prove nothing.
 */
class FixtureApiClientTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    /** @var array<string, mixed> */
    private array $meta;

    protected function setUp(): void
    {
        $this->meta = Fixtures::meta();
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function get(FixtureApiClient $client, string $switcher, array $params = []): array
    {
        return $client->get(self::ROOT, $switcher, $params);
    }

    public function test_server_info_and_bodies_come_from_live(): void
    {
        $client = new FixtureApiClient();

        $this->assertSame(Fixtures::load('live/server-info.json'), $this->get($client, 'GetServerInfo'));
        $this->assertSame(Fixtures::load('live/service-bodies.json'), $this->get($client, 'GetServiceBodies'));
    }

    public function test_unknown_switcher_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->get(new FixtureApiClient(), 'GetFormats');
    }

    public function test_window_by_body_applies_start_date(): void
    {
        $client = new FixtureApiClient();
        $all = Fixtures::load('live/changes-window-1155.json');
        $start = $this->meta['start_date'];

        $this->assertSame($all, $this->get($client, 'GetChanges', ['start_date' => $start, 'service_body_id' => 1155]));

        $day = gmdate('Y-m-d', (int) $all[0]['date_int']);   // the newest record's day: a strict subset
        $expected = array_values(array_filter($all, static fn (array $r): bool => (int) $r['date_int'] >= strtotime($day . ' UTC')));
        $got = $this->get($client, 'GetChanges', ['start_date' => $day, 'service_body_id' => '1155']);
        $this->assertSame($expected, $got);
        $this->assertLessThan(count($all), count($got));
    }

    public function test_end_date_covers_its_whole_day(): void
    {
        $client = new FixtureApiClient();
        $all = Fixtures::load('live/changes-window-1155.json');
        $oldest = (int) $all[count($all) - 1]['date_int'];
        $day = gmdate('Y-m-d', $oldest);

        $got = $this->get($client, 'GetChanges', ['start_date' => $this->meta['start_date'], 'end_date' => $day, 'service_body_id' => 1155]);

        $this->assertNotEmpty($got);
        foreach ($got as $r) {
            $this->assertSame($day, gmdate('Y-m-d', (int) $r['date_int']));
        }

        // The day before the oldest record has nothing.
        $before = gmdate('Y-m-d', $oldest - 86400);
        $this->assertSame([], $this->get($client, 'GetChanges', ['start_date' => $this->meta['start_date'], 'end_date' => $before, 'service_body_id' => 1155]));
    }

    public function test_changes_are_newest_first(): void
    {
        $client = (new FixtureApiClient())->route('GetChanges', [], 'derived/same-second-pair.json');
        $got = $this->get($client, 'GetChanges', ['meeting_id' => 21496, 'start_date' => '2026-01-01']);

        $keys = array_map(static fn (array $r): array => [(int) $r['date_int'], (int) $r['change_id']], $got);
        $sorted = $keys;
        rsort($sorted);
        $this->assertSame($sorted, $keys);
    }

    public function test_meeting_id_filters_a_routed_response(): void
    {
        $all = Fixtures::load('live/changes-window-1155.json');
        $client = (new FixtureApiClient())->route('GetChanges', [], 'live/changes-window-1155.json');
        $id = $all[0]['meeting_id'];
        $expected = array_values(array_filter($all, static fn (array $r): bool => $r['meeting_id'] === $id));

        $got = $this->get($client, 'GetChanges', ['meeting_id' => (int) $id, 'start_date' => '2020-01-01']);

        $this->assertSame($expected, $got);
        $this->assertLessThan(count($all), count($got));
    }

    public function test_bad_date_is_http_422(): void
    {
        try {
            $this->get(new FixtureApiClient(), 'GetChanges', ['start_date' => '2026-13-45', 'service_body_id' => 1155]);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(422, $e->getHttpStatus());
        }
    }

    public function test_whole_server_call_without_bounds_is_http_500(): void
    {
        try {
            $this->get(new FixtureApiClient(), 'GetChanges', ['start_date' => '2026-10-14']);
            $this->fail('Expected ApiException');
        } catch (ApiException $e) {
            $this->assertSame(500, $e->getHttpStatus());
        }
    }

    public function test_start_before_the_capture_range_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('captured from');
        $this->get(new FixtureApiClient(), 'GetChanges', ['start_date' => '2020-01-01', 'service_body_id' => 1155]);
    }

    public function test_bootstrap_range_is_served_from_the_whole_server_capture(): void
    {
        $client = new FixtureApiClient();
        $start = gmdate('Y-m-d', (int) $this->meta['window_start'] - 30 * 86400);
        $end = $this->meta['start_date'];

        $got = $this->get($client, 'GetChanges', ['start_date' => $start, 'end_date' => $end]);

        $this->assertSame(count(Fixtures::load('live/bootstrap.json.gz')), count($got));

        // A narrower range returns a subset.
        $one = $this->get($client, 'GetChanges', ['start_date' => $end, 'end_date' => $end]);
        $this->assertSame(Fixtures::load('live/end-date-day.json'), $one);
    }

    public function test_bootstrap_outside_the_capture_range_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->get(new FixtureApiClient(), 'GetChanges', ['start_date' => '2026-08-01', 'end_date' => $this->meta['start_date']]);
    }

    public function test_meeting_history_prefers_the_longer_named_file(): void
    {
        $client = new FixtureApiClient();

        $this->assertCount(5, $this->get($client, 'GetChanges', ['meeting_id' => 19116, 'start_date' => '2024-01-01']));
        $this->assertCount(1, $this->get($client, 'GetChanges', ['meeting_id' => 21480, 'start_date' => '2025-10-01']));
        // Only the changes from the start day on.
        $this->assertCount(2, $this->get($client, 'GetChanges', ['meeting_id' => 19116, 'start_date' => '2026-01-01']));
    }

    public function test_moved_meeting_is_filed_under_the_body(): void
    {
        $client = new FixtureApiClient();
        $old = $this->get($client, 'GetChanges', ['meeting_id' => 19116, 'service_body_id' => 1163, 'start_date' => '2024-01-01']);
        $new = $this->get($client, 'GetChanges', ['meeting_id' => 19116, 'service_body_id' => 1158, 'start_date' => '2024-01-01']);

        $this->assertCount(3, $old);
        $this->assertCount(2, $new);
        $this->assertSame([], array_intersect(array_column($old, 'change_id'), array_column($new, 'change_id')));
    }

    public function test_history_without_a_fixture_is_refused(): void
    {
        $this->expectException(LogicException::class);
        $this->get(new FixtureApiClient(), 'GetChanges', ['meeting_id' => 99999, 'start_date' => '2026-01-01']);
    }

    public function test_search_by_ids_returns_published_only_by_default(): void
    {
        $client = new FixtureApiClient();
        $rows = $this->get($client, 'GetSearchResults', ['meeting_ids[]' => [21430, 21429, 21480, 99999]]);

        $ids = array_column($rows, 'id_bigint');
        sort($ids);
        $this->assertSame(['21430', '21480'], $ids);
        $this->assertArrayHasKey('meeting_name', $rows[0]);
    }

    public function test_search_negative_ids_exclude_and_data_field_key_filters(): void
    {
        $client = new FixtureApiClient();

        $rows = $this->get($client, 'GetSearchResults', ['meeting_ids[]' => [21430, 21480, -21480], 'data_field_key' => 'id_bigint,meeting_name,nope']);

        $this->assertSame([['id_bigint' => '21430', 'meeting_name' => 'The Chatterbox']], array_map(static fn (array $r): array => $r, $rows));
    }

    public function test_search_with_unknown_fields_only_returns_full_rows(): void
    {
        $rows = $this->get(new FixtureApiClient(), 'GetSearchResults', ['meeting_ids[]' => [21430], 'data_field_key' => 'nope']);

        $this->assertArrayHasKey('meeting_name', $rows[0]);
    }

    public function test_search_by_services_modes(): void
    {
        $client = new FixtureApiClient();
        $base = ['services[]' => [1155], 'recursive' => 1, 'data_field_key' => 'id_bigint'];

        $published = $this->get($client, 'GetSearchResults', $base);
        $all = $this->get($client, 'GetSearchResults', $base + ['advanced_published' => 0]);
        $unpublished = $this->get($client, 'GetSearchResults', $base + ['advanced_published' => -1]);

        $this->assertSame(Fixtures::load('live/ids-1155-published.json'), $published);
        $this->assertSame(Fixtures::load('live/ids-1155-all.json'), $all);
        $this->assertCount(count($all) - count($published), $unpublished);
        $this->assertSame([], array_intersect(array_column($unpublished, 'id_bigint'), array_column($published, 'id_bigint')));
    }

    public function test_search_by_other_services_is_refused(): void
    {
        $client = new FixtureApiClient();

        foreach (
            [
                ['services[]' => [1163], 'recursive' => 1],
                ['services[]' => [1155]],
                [],
            ] as $params
        ) {
            try {
                $this->get($client, 'GetSearchResults', $params);
                $this->fail('Expected LogicException for ' . json_encode($params));
            } catch (LogicException $e) {
                $this->assertStringContainsString('no live fixture', $e->getMessage());
            }
        }
    }

    public function test_route_serves_a_derived_file_and_later_routes_win(): void
    {
        $client = (new FixtureApiClient())
            ->route('GetChanges', ['service_body_id' => 1155], 'derived/utc-boundary.json')
            ->route('GetChanges', ['service_body_id' => 1155], 'derived/window-empty.json');

        $this->assertSame([], $this->get($client, 'GetChanges', ['start_date' => '2026-10-14', 'service_body_id' => 1155]));
        // Another body is not matched by the routes and falls through to the defaults.
        $this->assertNotEmpty($this->get($client, 'GetChanges', ['start_date' => '2026-10-14', 'service_body_id' => 1163]));
    }

    public function test_route_criteria_compare_as_strings_and_lists_in_order(): void
    {
        $client = (new FixtureApiClient())
            ->route('GetSearchResults', ['services[]' => [1155, 2001]], [['id_bigint' => '5']]);

        $hit = $this->get($client, 'GetSearchResults', ['services[]' => ['1155', '2001']]);
        $this->assertSame([['id_bigint' => '5']], $hit);

        $this->expectException(LogicException::class);   // different order: no match, no default for it
        $this->get($client, 'GetSearchResults', ['services[]' => [2001, 1155]]);
    }

    public function test_route_can_match_the_root(): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', ['@root' => 'https://other.example/main_server'], 'derived/server-info-aggregator.json');

        $this->assertTrue($client->get('https://other.example/main_server', 'GetServerInfo', [])[0]['aggregator_mode_enabled']);
        $this->assertFalse($client->get(self::ROOT, 'GetServerInfo', [])[0]['aggregator_mode_enabled']);
    }

    public function test_calls_are_recorded_in_order(): void
    {
        $client = new FixtureApiClient();
        $this->get($client, 'GetServerInfo');
        $this->get($client, 'GetChanges', ['start_date' => $this->meta['start_date'], 'service_body_id' => 1155]);
        $this->get($client, 'GetServiceBodies');

        $this->assertSame(3, $client->callCount());
        $this->assertSame(['GetServerInfo', 'GetChanges', 'GetServiceBodies'], array_column($client->calls(), 'switcher'));
        $this->assertCount(1, $client->callsTo('GetChanges'));
        $this->assertSame(1155, $client->callsTo('GetChanges')[0]['params']['service_body_id']);
        $this->assertSame(self::ROOT, $client->calls()[0]['root']);
    }

    public function test_fail_on_nth_call_only(): void
    {
        $client = (new FixtureApiClient())->failOnCall(2);

        $this->get($client, 'GetServerInfo');
        try {
            $this->get($client, 'GetServiceBodies');
            $this->fail('Call 2 should fail');
        } catch (ApiException $e) {
            $this->assertStringContainsString('call 2', $e->getMessage());
        }
        $this->get($client, 'GetServiceBodies');

        $this->assertSame(3, $client->callCount(), 'a failed call is still recorded');
    }

    public function test_fail_on_call_with_a_chosen_exception(): void
    {
        $boom = new ApiException('cURL error 28', 0, 'https://x');
        $client = (new FixtureApiClient())->failOnCall(1, $boom);

        $this->expectExceptionObject($boom);
        $this->get($client, 'GetServerInfo');
    }

    public function test_on_call_can_advance_a_clock(): void
    {
        $clock = new FixedClock(1000);
        $client = (new FixtureApiClient())->onCall(static function () use ($clock): void {
            $clock->advance(5);
        });

        $this->get($client, 'GetServerInfo');
        $this->get($client, 'GetServiceBodies');

        $this->assertSame(1010, $clock->now());
    }
}
