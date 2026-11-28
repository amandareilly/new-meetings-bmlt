<?php

namespace NewMeetings\Core;

use InvalidArgumentException;
use LogicException;
use NewMeetings\Contracts\ApiClient;

/**
 * Typed facade over the Semantic API: builds the parameters for each call and checks the response shape.
 *
 * Every method throws ApiException (or its subclass InvalidResponse) when a call fails or the response
 * is not shaped as documented. Nothing is cached here.
 *
 * All values in GetChanges, GetSearchResults and GetServiceBodies are strings (Delta S2). This class only
 * casts what it interprets itself (GetServerInfo). Row values are returned as the server sent them;
 * Core\ChangeRecord and Core\ServiceBodyTree cast their own rows.
 */
class BmltApi
{
    /** Meeting IDs per GetSearchResults call, so one request URL stays short. */
    public const SEARCH_CHUNK = 100;

    /** Fields every GetChanges record must carry for the change log code to work with it. */
    private const CHANGE_FIELDS = ['change_id', 'meeting_id', 'date_int', 'change_type'];

    private ApiClient $client;

    public function __construct(ApiClient $client)
    {
        $this->client = $client;
    }

    /**
     * GetServerInfo, reduced to what the plugin uses.
     *
     * "changesPerMeeting" is the change-log cap (0 means unlimited). "aggregator" is
     * aggregator_mode_enabled, which bmlt-server reports as a real boolean (Delta S3) but which is cast
     * defensively, so true, "1", 1 and "true" all count.
     *
     * @return array{changesPerMeeting: int, aggregator: bool, version: string}
     */
    public function serverInfo(string $root): array
    {
        $data = $this->client->get($root, 'GetServerInfo', []);
        if (!self::isList($data) || !isset($data[0]) || !is_array($data[0])) {
            throw $this->invalid($root, 'GetServerInfo', 'expected a one-element array');
        }
        $info = $data[0];

        $cap = $info['changesPerMeeting'] ?? null;
        if (is_string($cap) && ctype_digit($cap)) {
            $cap = (int) $cap;
        }
        if (!is_int($cap) || $cap < 0) {
            throw $this->invalid($root, 'GetServerInfo', 'changesPerMeeting is missing or not a non-negative integer');
        }

        $version = $info['version'] ?? '';

        return [
            'changesPerMeeting' => $cap,
            'aggregator' => in_array($info['aggregator_mode_enabled'] ?? false, [true, '1', 1, 'true'], true),
            'version' => is_scalar($version) ? (string) $version : '',
        ];
    }

    /**
     * GetServiceBodies: the rows as sent (all string values).
     *
     * An empty list, or one in which no row has a usable ID (a positive integer of up to 18 digits), is an
     * InvalidResponse: every root server has at least one body, and caching an empty tree would make every
     * refresh succeed with an empty list and overwrite the last good one.
     *
     * @return array<int, array<string, mixed>>
     */
    public function serviceBodies(string $root): array
    {
        $rows = $this->rows($root, 'GetServiceBodies', $this->client->get($root, 'GetServiceBodies', []), ['id', 'parent_id']);
        if ($rows === []) {
            throw $this->invalid($root, 'GetServiceBodies', 'no service bodies');
        }
        foreach ($rows as $row) {
            $id = $row['id'];
            if ((is_int($id) && $id > 0) || (is_string($id) && preg_match('/^0*[1-9]\d{0,17}$/', $id) === 1)) {
                return $rows;
            }
        }

        throw $this->invalid($root, 'GetServiceBodies', 'no row has a usable id');
    }

    /**
     * GetChanges with the given parameters (start_date, end_date, service_body_id, meeting_id).
     *
     * The response must be a bare JSON array of records (Delta S4). A wrapped envelope such as
     * {"data": []} is an InvalidResponse, not an empty list. An aggregator or a server with no change
     * log answers [].
     *
     * Returns the raw record rows; Core\ChangeRecord::fromArray() casts them (M2).
     *
     * @param array<string, mixed> $params
     *
     * @return array<int, array<string, mixed>>
     */
    public function changes(string $root, array $params): array
    {
        $rows = $this->client->get($root, 'GetChanges', $params);

        return $this->rows($root, 'GetChanges', $rows, self::CHANGE_FIELDS);
    }

    /**
     * GetSearchResults for specific meeting IDs, in chunks of SEARCH_CHUNK, merged in order.
     *
     * Never sends advanced_published, so the server's default applies: only meetings that are still
     * published and not deleted come back. An empty ID list throws before any call, because the server
     * treats an empty meeting_ids[] as "no filter" and would return every meeting on it (Delta N1).
     *
     * @param array<int, int|string> $ids
     *
     * @return array<int, array<string, mixed>> Full search rows.
     *
     * @throws LogicException           When $ids is empty.
     * @throws InvalidArgumentException When an ID is not a positive integer (a negative one would exclude).
     */
    public function searchByIds(string $root, array $ids): array
    {
        $unique = [];
        foreach ($ids as $id) {
            $unique[self::positiveInt($id, 'meeting ID')] = true;
        }
        if ($unique === []) {
            throw new LogicException('searchByIds() needs at least one meeting ID: an empty filter returns every meeting on the server.');
        }

        $merged = [];
        foreach (array_chunk(array_keys($unique), self::SEARCH_CHUNK) as $chunk) {
            $rows = $this->client->get($root, 'GetSearchResults', ['meeting_ids[]' => $chunk]);
            foreach ($this->rows($root, 'GetSearchResults', $rows, ['id_bigint']) as $row) {
                $merged[] = $row;
            }
        }

        return $merged;
    }

    /**
     * Every meeting ID in the given service bodies and their children, published or not
     * (advanced_published=0, which is public), as rows like ['id_bigint' => '21480'].
     *
     * This feeds the ID watermark. An empty body list throws before any call, because without services
     * the server would list every meeting ID it has.
     *
     * @param array<int, int|string> $bodyIds
     *
     * @return array<int, array<string, mixed>>
     *
     * @throws LogicException           When $bodyIds is empty.
     * @throws InvalidArgumentException When an ID is not a positive integer.
     */
    public function idsInBodies(string $root, array $bodyIds): array
    {
        $unique = [];
        foreach ($bodyIds as $id) {
            $unique[self::positiveInt($id, 'service body ID')] = true;
        }
        if ($unique === []) {
            throw new LogicException('idsInBodies() needs at least one service body ID: without services the server lists every meeting.');
        }

        $rows = $this->client->get($root, 'GetSearchResults', [
            'services[]' => array_keys($unique),
            'recursive' => 1,
            'advanced_published' => 0,
            'data_field_key' => 'id_bigint',
        ]);

        return $this->rows($root, 'GetSearchResults', $rows, ['id_bigint']);
    }

    /**
     * Check that $data is a list of arrays that each carry $required keys.
     *
     * @param array<mixed>      $data
     * @param array<int,string> $required
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows(string $root, string $switcher, array $data, array $required): array
    {
        if (!self::isList($data)) {
            throw $this->invalid($root, $switcher, 'expected a bare JSON array, got an object');
        }
        foreach ($data as $i => $row) {
            if (!is_array($row)) {
                throw $this->invalid($root, $switcher, 'row ' . $i . ' is not an object');
            }
            foreach ($required as $key) {
                if (!array_key_exists($key, $row)) {
                    throw $this->invalid($root, $switcher, 'row ' . $i . ' has no "' . $key . '"');
                }
            }
        }

        return $data;
    }

    private function invalid(string $root, string $switcher, string $problem): InvalidResponse
    {
        return new InvalidResponse($switcher . ': ' . $problem, 0, Url::api($root, $switcher));
    }

    /**
     * array_is_list() needs PHP 8.1.
     *
     * @param array<mixed> $data
     */
    private static function isList(array $data): bool
    {
        $i = 0;
        foreach ($data as $key => $unused) {
            if ($key !== $i++) {
                return false;
            }
        }

        return true;
    }

    private static function positiveInt(mixed $value, string $what): int
    {
        if (is_string($value) && ctype_digit($value)) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1) {
            throw new InvalidArgumentException('A ' . $what . ' must be a positive integer.');
        }

        return $value;
    }
}
