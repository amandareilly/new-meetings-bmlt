<?php

namespace NewMeetings\Tests;

use InvalidArgumentException;
use LogicException;
use NewMeetings\Core\ApiException;
use NewMeetings\Core\BmltApi;
use NewMeetings\Core\InvalidResponse;
use NewMeetings\Tests\Fakes\FixtureApiClient;
use NewMeetings\Tests\Fakes\Fixtures;
use PHPUnit\Framework\TestCase;

class BmltApiTest extends TestCase
{
    private const ROOT = 'https://bmlt.wszf.org/main_server';

    private function api(FixtureApiClient $client): BmltApi
    {
        return new BmltApi($client);
    }

    public function test_server_info_casts_types(): void
    {
        $client = new FixtureApiClient();
        $info = $this->api($client)->serverInfo(self::ROOT);

        // The live capture has changesPerMeeting "5" (a string) and aggregator_mode_enabled false (a boolean).
        $this->assertSame(5, $info['changesPerMeeting']);
        $this->assertFalse($info['aggregator']);
        $this->assertSame(Fixtures::load('live/server-info.json')[0]['version'], $info['version']);
        $this->assertSame(['changesPerMeeting', 'aggregator', 'version'], array_keys($info));

        $this->assertSame([['root' => self::ROOT, 'switcher' => 'GetServerInfo', 'params' => []]], $client->calls());
    }

    public function test_server_info_unlimited_cap_is_zero(): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', [], 'derived/server-info-unlimited.json');

        $this->assertSame(0, $this->api($client)->serverInfo(self::ROOT)['changesPerMeeting']);
    }

    /**
     * @return array<string, array{mixed, bool}>
     */
    public function aggregatorFlagProvider(): array
    {
        return [
            'true' => [true, true],
            'string 1' => ['1', true],
            'int 1' => [1, true],
            'string true' => ['true', true],
            'false' => [false, false],
            'string 0' => ['0', false],
            'int 0' => [0, false],
            'string false' => ['false', false],
            'empty string' => ['', false],
            'null' => [null, false],
        ];
    }

    /**
     * @dataProvider aggregatorFlagProvider
     *
     * @param mixed $flag
     */
    public function test_aggregator_flag_cast(mixed $flag, bool $expected): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', [], [['changesPerMeeting' => '5', 'aggregator_mode_enabled' => $flag]]);

        $this->assertSame($expected, $this->api($client)->serverInfo(self::ROOT)['aggregator']);
    }

    public function test_aggregator_flag_missing_is_false(): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', [], [['changesPerMeeting' => '5']]);

        $this->assertFalse($this->api($client)->serverInfo(self::ROOT)['aggregator']);
    }

    public function test_aggregator_flag_bool_or_string(): void
    {
        foreach (['derived/server-info-aggregator.json', 'derived/server-info-aggregator-string.json'] as $file) {
            $client = (new FixtureApiClient())->route('GetServerInfo', [], $file);
            $this->assertTrue($this->api($client)->serverInfo(self::ROOT)['aggregator'], $file);
        }

        // The captured aggregator (when the capture reached it), asked for by its own root.
        $live = Fixtures::liveOrSkip($this, 'aggregator-server-info.json');
        $this->assertTrue(in_array($live[0]['aggregator_mode_enabled'], [true, '1', 1, 'true'], true));
        $root = (string) Fixtures::meta()['aggregator_root'];
        $this->assertTrue($this->api(new FixtureApiClient())->serverInfo($root)['aggregator']);
        $this->assertFalse($this->api(new FixtureApiClient())->serverInfo(self::ROOT)['aggregator']);
    }

    /**
     * @return array<string, array{mixed}>
     */
    public function badServerInfoProvider(): array
    {
        return [
            'empty list' => [[]],
            'object not list' => [['version' => '4.2.9', 'changesPerMeeting' => '5']],
            'row is not an object' => [['x']],
            'no changesPerMeeting' => [[['version' => '4.2.9']]],
            'negative cap' => [[['changesPerMeeting' => '-1']]],
            'non numeric cap' => [[['changesPerMeeting' => 'five']]],
            'float cap' => [[['changesPerMeeting' => 5.5]]],
            'null cap' => [[['changesPerMeeting' => null]]],
        ];
    }

    /**
     * @dataProvider badServerInfoProvider
     *
     * @param mixed $body
     */
    public function test_server_info_rejects_bad_shapes(mixed $body): void
    {
        $client = (new FixtureApiClient())->route('GetServerInfo', [], $body);

        $this->expectException(InvalidResponse::class);
        $this->api($client)->serverInfo(self::ROOT);
    }

    public function test_service_bodies_returns_live_rows(): void
    {
        $rows = $this->api(new FixtureApiClient())->serviceBodies(self::ROOT);

        $this->assertSame(Fixtures::load('live/service-bodies.json'), $rows);
        $this->assertSame('1155', array_column($rows, 'id', 'name')['San Diego Imperial Counties Region']);
    }

    public function test_service_bodies_rejects_wrapped_envelope(): void
    {
        $client = (new FixtureApiClient())->route('GetServiceBodies', [], ['data' => []]);

        $this->expectException(InvalidResponse::class);
        $this->api($client)->serviceBodies(self::ROOT);
    }

    public function test_service_bodies_rejects_empty_or_unusable_ids(): void
    {
        $cases = [
            'empty list' => [],
            'blank ids' => [['id' => '', 'parent_id' => ''], ['id' => '0', 'parent_id' => '0']],
            'non-numeric ids' => [['id' => 'abc', 'parent_id' => '1'], ['id' => [1155], 'parent_id' => '1']],
            'oversized id' => [['id' => '1234567890123456789', 'parent_id' => '0']],
        ];
        foreach ($cases as $name => $rows) {
            $client = (new FixtureApiClient())->route('GetServiceBodies', [], $rows);
            try {
                $this->api($client)->serviceBodies(self::ROOT);
                $this->fail($name . ': expected InvalidResponse');
            } catch (InvalidResponse $e) {
                $this->assertStringContainsString('GetServiceBodies', $e->getMessage(), $name);
            }
        }

        // One usable row is enough; the tree skips the others.
        $client = (new FixtureApiClient())->route('GetServiceBodies', [], [['id' => '', 'parent_id' => ''], ['id' => '1155', 'parent_id' => '1']]);
        $this->assertCount(2, $this->api($client)->serviceBodies(self::ROOT));
    }

    public function test_changes_returns_the_records_unchanged(): void
    {
        $client = new FixtureApiClient();
        $params = ['start_date' => Fixtures::meta()['start_date'], 'service_body_id' => 1155];

        $rows = $this->api($client)->changes(self::ROOT, $params);

        $this->assertSame(Fixtures::load('live/changes-window-1155.json'), $rows);
        $this->assertSame('GetChanges', $client->calls()[0]['switcher']);
        $this->assertSame($params, $client->calls()[0]['params']);
        // Boundary values stay as the server sent them: strings (Delta S2). ChangeRecord casts them in M2.
        $this->assertIsString($rows[0]['date_int']);
        $this->assertIsString($rows[0]['meeting_id']);
    }

    public function test_changes_empty_array_is_an_empty_list(): void
    {
        foreach (['derived/window-empty.json', 'derived/aggregator-changes.json'] as $file) {
            $client = (new FixtureApiClient())->route('GetChanges', [], $file);
            $this->assertSame([], $this->api($client)->changes(self::ROOT, ['start_date' => '2026-10-14', 'service_body_id' => 1155]), $file);
        }
    }

    public function test_changes_rejects_wrapped_envelope(): void
    {
        $client = (new FixtureApiClient())->route('GetChanges', [], ['data' => []]);

        try {
            $this->api($client)->changes(self::ROOT, ['start_date' => '2026-10-14', 'service_body_id' => 1155]);
            $this->fail('A {"data": []} envelope must not be accepted as an empty list.');
        } catch (InvalidResponse $e) {
            $this->assertInstanceOf(ApiException::class, $e);
            $this->assertStringContainsString('bare JSON array', $e->getMessage());
            $this->assertStringContainsString('GetChanges', $e->getUrl());
            $this->assertStringNotContainsString('start_date', $e->getUrl());
        }
    }

    public function test_changes_rejects_a_row_that_is_not_a_record(): void
    {
        $this->expectException(InvalidResponse::class);
        $this->api((new FixtureApiClient())->route('GetChanges', [], ['nope']))->changes(self::ROOT, ['meeting_id' => 1]);
    }

    public function test_changes_rejects_a_record_missing_a_key(): void
    {
        $row = Fixtures::load('live/changes-window-1155.json')[0];
        unset($row['change_id']);

        $this->expectException(InvalidResponse::class);
        $this->expectExceptionMessage('change_id');
        $this->api((new FixtureApiClient())->route('GetChanges', [], [$row]))->changes(self::ROOT, ['meeting_id' => 1]);
    }

    public function test_search_by_ids_refuses_empty(): void
    {
        $client = new FixtureApiClient();

        try {
            $this->api($client)->searchByIds(self::ROOT, []);
            $this->fail('An empty ID list must throw: the server would return every meeting.');
        } catch (LogicException $e) {
            $this->assertSame(0, $client->callCount());
        }
    }

    public function test_ids_in_bodies_refuses_empty(): void
    {
        $client = new FixtureApiClient();

        try {
            $this->api($client)->idsInBodies(self::ROOT, []);
            $this->fail('An empty body list must throw: the server would list every meeting.');
        } catch (LogicException $e) {
            $this->assertSame(0, $client->callCount());
        }
    }

    /**
     * @return array<string, array{array<int, mixed>}>
     */
    public function badIdsProvider(): array
    {
        return [
            'zero' => [[0]],
            'negative excludes on the server' => [[-5]],
            'negative string' => [['-5']],
            'text' => [['abc']],
            'float' => [[1.5]],
            'good then bad' => [[21480, 0]],
        ];
    }

    /**
     * @dataProvider badIdsProvider
     *
     * @param array<int, mixed> $ids
     */
    public function test_ids_must_be_positive_integers(array $ids): void
    {
        $client = new FixtureApiClient();

        try {
            $this->api($client)->searchByIds(self::ROOT, $ids);
            $this->fail('Expected InvalidArgumentException');
        } catch (InvalidArgumentException $e) {
            $this->assertSame(0, $client->callCount());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->api($client)->idsInBodies(self::ROOT, $ids);
    }

    public function test_search_by_ids_chunks_of_100(): void
    {
        $client = new FixtureApiClient();
        // Three real, still published meetings from the capture, plus 247 IDs that match nothing.
        $real = array_map('intval', array_column(Fixtures::load('live/search-candidates.json'), 'id_bigint'));
        $ids = array_merge(range(100, 346), $real);
        $this->assertCount(250, $ids);

        $rows = $this->api($client)->searchByIds(self::ROOT, $ids);

        $this->assertSame(BmltApi::SEARCH_CHUNK, 100);
        $this->assertCount(3, $client->calls());
        $sizes = array_map(static fn (array $c): int => count($c['params']['meeting_ids[]']), $client->calls());
        $this->assertSame([100, 100, 50], $sizes);
        $this->assertSame($ids, array_merge(...array_map(static fn (array $c): array => $c['params']['meeting_ids[]'], $client->calls())));

        // The real rows are in the last chunk; the merged result holds them all, in order.
        $got = array_map('intval', array_column($rows, 'id_bigint'));
        sort($got);
        $expected = $real;
        sort($expected);
        $this->assertSame($expected, $got);
    }

    public function test_search_by_ids_merges_chunks_in_order(): void
    {
        $client = (new FixtureApiClient())->route('GetSearchResults', [], [
            ['id_bigint' => '1', 'published' => '1'],
            ['id_bigint' => '150', 'published' => '1'],
        ]);
        $rows = $this->api($client)->searchByIds(self::ROOT, range(1, 150));

        $this->assertCount(2, $client->calls());
        $this->assertSame(['1', '150'], array_column($rows, 'id_bigint'), 'chunk 1 then chunk 2');
    }

    public function test_search_by_ids_dedupes_and_accepts_numeric_strings(): void
    {
        $client = new FixtureApiClient();

        $rows = $this->api($client)->searchByIds(self::ROOT, [21480, '21480', 21479, 21480]);

        $this->assertCount(1, $client->calls());
        $this->assertSame([21480, 21479], $client->calls()[0]['params']['meeting_ids[]']);
        $got = array_column($rows, 'id_bigint');
        sort($got);
        $this->assertSame(['21479', '21480'], $got);
    }

    public function test_search_by_ids_never_sends_advanced_published(): void
    {
        $client = new FixtureApiClient();
        $this->api($client)->searchByIds(self::ROOT, [21430]);

        $this->assertSame(['meeting_ids[]'], array_keys($client->calls()[0]['params']));
    }

    public function test_search_by_ids_returns_full_rows(): void
    {
        $rows = $this->api(new FixtureApiClient())->searchByIds(self::ROOT, [21430]);

        $this->assertCount(1, $rows);
        $this->assertSame('The Chatterbox', $rows[0]['meeting_name']);
        $this->assertSame('1162', $rows[0]['service_body_bigint']);
    }

    public function test_ids_in_bodies_params(): void
    {
        $client = new FixtureApiClient();

        $rows = $this->api($client)->idsInBodies(self::ROOT, [1155]);

        $this->assertSame(
            [[
                'root' => self::ROOT,
                'switcher' => 'GetSearchResults',
                'params' => [
                    'services[]' => [1155],
                    'recursive' => 1,
                    'advanced_published' => 0,
                    'data_field_key' => 'id_bigint',
                ],
            ]],
            $client->calls()
        );
        $this->assertSame(Fixtures::load('live/ids-1155-all.json'), $rows);
        $this->assertGreaterThan(
            count(Fixtures::load('live/ids-1155-published.json')),
            count($rows),
            'advanced_published=0 adds the unpublished meetings'
        );
    }

    public function test_ids_in_bodies_dedupes_several_bodies(): void
    {
        $client = (new FixtureApiClient())->route('GetSearchResults', [], [['id_bigint' => '7']]);

        $this->api($client)->idsInBodies(self::ROOT, ['1155', 2001, 1155]);

        $this->assertSame([1155, 2001], $client->calls()[0]['params']['services[]']);
    }

    public function test_search_rejects_wrapped_envelope(): void
    {
        $client = (new FixtureApiClient())->route('GetSearchResults', [], ['meetings' => []]);

        $this->expectException(InvalidResponse::class);
        $this->api($client)->searchByIds(self::ROOT, [1]);
    }

    public function test_failures_propagate_as_api_exceptions(): void
    {
        $api = $this->api((new FixtureApiClient())->failAll());

        foreach (
            [
                static fn () => $api->serverInfo(self::ROOT),
                static fn () => $api->serviceBodies(self::ROOT),
                static fn () => $api->changes(self::ROOT, ['meeting_id' => 1]),
                static fn () => $api->searchByIds(self::ROOT, [1]),
                static fn () => $api->idsInBodies(self::ROOT, [1155]),
            ] as $call
        ) {
            try {
                $call();
                $this->fail('Expected ApiException');
            } catch (ApiException $e) {
                $this->assertSame('Simulated outage', $e->getMessage());
            }
        }
    }
}
