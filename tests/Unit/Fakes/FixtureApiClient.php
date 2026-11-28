<?php

namespace NewMeetings\Tests\Fakes;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use NewMeetings\Contracts\ApiClient;
use NewMeetings\Core\ApiException;

/**
 * An ApiClient that answers from tests/fixtures instead of the network.
 *
 * Default routes (all from the live capture, so a test needs no setup):
 *
 *  GetServerInfo      live/server-info.json (live/aggregator-server-info.json for the captured aggregator root)
 *  GetServiceBodies   live/service-bodies.json
 *  GetChanges         + service_body_id and meeting_id: live/history/moved-{meeting}-in-{body}.json
 *                     + meeting_id:                     live/history/named-{id}.json, else live/history/{id}.json
 *                     + service_body_id:                live/changes-window-{id}.json
 *                     + end_date, neither of those:     live/bootstrap.json.gz (the whole-server D-30..D-1 call)
 *                     none of these bounds:             HTTP 500, as the real server answers a whole-server call
 *  GetSearchResults   + meeting_ids[]: live/search-candidates.json
 *                     + services[] (the captured region, recursive=1): live/ids-{region}-{all|published}.json
 *
 * Like the server (ChangeRepository.php:51-70), GetChanges applies start_date (from 00:00 UTC), end_date
 * (through 23:59:59) and meeting_id, and answers newest first (date_int, then change_id, descending). It
 * does NOT filter by service_body_id: the body picks the file, and a body's file already holds the body's
 * records and those of its children. GetSearchResults applies meeting_ids[] (negatives exclude),
 * advanced_published (default published only; 0 all; anything else unpublished only) and data_field_key.
 *
 * A request that a live file cannot answer faithfully (a start_date before the file's capture range, a body
 * or meeting with no file) throws LogicException, so a test fails loudly instead of passing on partial data.
 *
 * route() overrides the defaults, for example to serve a derived fixture.
 *
 * Every call is recorded. failOnCall() and failAll() make calls throw ApiException; onCall() lets a test
 * advance a FixedClock per call.
 */
class FixtureApiClient implements ApiClient
{
    /** @var array<int, array{root: string, switcher: string, params: array<string, mixed>}> */
    private array $calls = [];

    /** @var array<int, array{switcher: string, criteria: array<string, mixed>, source: string|array<mixed>}> */
    private array $routes = [];

    /** @var array<int, ApiException> */
    private array $failures = [];

    private ?ApiException $failAll = null;

    /** @var callable|null */
    private $onCall = null;

    /**
     * Serve $source for calls to $switcher whose params contain every $criteria entry.
     *
     * $criteria values compare as strings (1155 matches "1155"); a list compares element by element.
     * The special key "@root" matches the root argument. $source is a path under tests/fixtures
     * ("derived/window-empty.json") or the response data itself. Later routes win over earlier ones,
     * and all of them win over the defaults.
     *
     * @param array<string, mixed>  $criteria
     * @param string|array<mixed>   $source
     */
    public function route(string $switcher, array $criteria, $source): self
    {
        $this->routes[] = ['switcher' => $switcher, 'criteria' => $criteria, 'source' => $source];

        return $this;
    }

    /**
     * Make the Nth call (1-based, counting every call to this client) throw. Later calls work normally.
     */
    public function failOnCall(int $n, ?ApiException $e = null): self
    {
        $this->failures[$n] = $e ?? new ApiException('Simulated failure on call ' . $n, 0, 'https://fixture.invalid');

        return $this;
    }

    /**
     * Make every call throw, from now on.
     */
    public function failAll(?ApiException $e = null): self
    {
        $this->failAll = $e ?? new ApiException('Simulated outage', 0, 'https://fixture.invalid');

        return $this;
    }

    /**
     * Call $fn($callNumber, $switcher, $params) at the start of every call, after it is recorded.
     */
    public function onCall(callable $fn): self
    {
        $this->onCall = $fn;

        return $this;
    }

    /**
     * @return array<int, array{root: string, switcher: string, params: array<string, mixed>}>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    /**
     * Recorded calls to one switcher.
     *
     * @return array<int, array{root: string, switcher: string, params: array<string, mixed>}>
     */
    public function callsTo(string $switcher): array
    {
        return array_values(array_filter($this->calls, static fn (array $c): bool => $c['switcher'] === $switcher));
    }

    public function callCount(): int
    {
        return count($this->calls);
    }

    public function get(string $root, string $switcher, array $params): array
    {
        $this->calls[] = ['root' => $root, 'switcher' => $switcher, 'params' => $params];
        $n = count($this->calls);

        if ($this->onCall !== null) {
            ($this->onCall)($n, $switcher, $params);
        }
        if ($this->failAll !== null) {
            throw $this->failAll;
        }
        if (isset($this->failures[$n])) {
            throw $this->failures[$n];
        }

        [$source, $covered] = $this->resolve($root, $switcher, $params);
        $data = is_array($source) ? $source : Fixtures::load($source);

        switch ($switcher) {
            case 'GetChanges':
                return $this->serveChanges($data, $params, $covered);
            case 'GetSearchResults':
                return $this->serveSearch($data, $params);
            default:
                return $data;
        }
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{0: string|array<mixed>, 1: array{start: ?string, end: ?string}|null}
     */
    private function resolve(string $root, string $switcher, array $params): array
    {
        foreach (array_reverse($this->routes) as $route) {
            if ($route['switcher'] === $switcher && $this->matches($route['criteria'], $root, $params)) {
                return [$route['source'], null];
            }
        }

        $meta = Fixtures::meta();
        switch ($switcher) {
            case 'GetServerInfo':
                $aggregator = $meta['aggregator_root'] ?? null;
                if (
                    is_string($aggregator) && $aggregator !== '' && rtrim($root, '/') === rtrim($aggregator, '/')
                    && Fixtures::exists('live/aggregator-server-info.json')
                ) {
                    return ['live/aggregator-server-info.json', null];
                }

                return ['live/server-info.json', null];

            case 'GetServiceBodies':
                return ['live/service-bodies.json', null];

            case 'GetChanges':
                return $this->resolveChanges($params);

            case 'GetSearchResults':
                return [$this->resolveSearch($params, $meta), null];
        }

        throw new LogicException('FixtureApiClient has no fixture for switcher ' . $switcher);
    }

    /**
     * @param array<string, mixed> $params
     *
     * @return array{0: string, 1: array{start: ?string, end: ?string}|null}
     */
    private function resolveChanges(array $params): array
    {
        $meeting = $params['meeting_id'] ?? null;
        $body = $params['service_body_id'] ?? null;

        if ($meeting !== null && $body !== null) {
            $file = 'live/history/moved-' . $meeting . '-in-' . $body . '.json';
            $candidates = [$file];
        } elseif ($meeting !== null) {
            $candidates = ['live/history/named-' . $meeting . '.json', 'live/history/' . $meeting . '.json'];
        } elseif ($body !== null) {
            $candidates = ['live/changes-window-' . $body . '.json'];
        } elseif (isset($params['end_date'])) {
            return ['live/bootstrap.json.gz', Fixtures::coverage('live/bootstrap.json')];
        } else {
            throw new ApiException(
                'HTTP 500 (a GetChanges call needs service_body_id, meeting_id or end_date)',
                500,
                'https://fixture.invalid'
            );
        }

        foreach ($candidates as $file) {
            if (Fixtures::exists($file)) {
                return [$file, Fixtures::coverage($file)];
            }
        }

        throw new LogicException('FixtureApiClient has no live fixture for GetChanges ' . $this->describe($params)
            . ' (looked for ' . implode(', ', $candidates) . '). Add a route().');
    }

    /**
     * @param array<string, mixed> $params
     * @param array<string, mixed> $meta
     *
     * @return string|array<mixed>
     */
    private function resolveSearch(array $params, array $meta)
    {
        if (isset($params['meeting_ids[]']) || isset($params['meeting_ids'])) {
            return 'live/search-candidates.json';
        }

        $services = $this->idList($params, 'services');
        $region = (int) $meta['region'];
        if ($services === [$region] && (string) ($params['recursive'] ?? '') === '1') {
            $mode = (string) ($params['advanced_published'] ?? '1');
            if ($mode === '0') {
                return 'live/ids-' . $region . '-all.json';
            }
            if ($mode === '1') {
                return 'live/ids-' . $region . '-published.json';
            }

            // Any other value means "unpublished only": all IDs minus the published ones.
            $published = array_column(Fixtures::load('live/ids-' . $region . '-published.json'), 'id_bigint');

            return array_values(array_filter(
                Fixtures::load('live/ids-' . $region . '-all.json'),
                static fn (array $row): bool => !in_array($row['id_bigint'], $published, true)
            ));
        }

        throw new LogicException('FixtureApiClient has no live fixture for GetSearchResults ' . $this->describe($params)
            . ' (live data covers services[]=' . $region . '&recursive=1 and meeting_ids[]). Add a route().');
    }

    /**
     * @param array<string, mixed>                         $criteria
     * @param array<string, mixed>                         $params
     */
    private function matches(array $criteria, string $root, array $params): bool
    {
        foreach ($criteria as $key => $want) {
            $have = $key === '@root' ? $root : ($params[$key] ?? null);
            if ($have === null) {
                return false;
            }
            if (is_array($want) || is_array($have)) {
                if (array_map('strval', (array) $want) !== array_map('strval', (array) $have)) {
                    return false;
                }
            } elseif ((string) $want !== (string) $have) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<mixed>                                $records
     * @param array<string, mixed>                        $params
     * @param array{start: ?string, end: ?string}|null    $covered
     *
     * @return array<mixed>
     */
    private function serveChanges(array $records, array $params, ?array $covered): array
    {
        if (!$this->isList($records)) {
            return $records;   // an envelope or other odd shape (a test of the caller's validation) passes through untouched
        }
        $start = $this->day($params, 'start_date', false);
        $end = $this->day($params, 'end_date', true);

        if ($covered !== null && $covered['start'] !== null) {
            $from = $this->day(['d' => $covered['start']], 'd', false);
            if ($start === null || $start < $from) {
                throw new LogicException('FixtureApiClient: the fixture was captured from ' . $covered['start']
                    . ', but this call asks from ' . ($params['start_date'] ?? '(no start_date)') . '. Re-capture or add a route().');
            }
        }
        if ($covered !== null && $covered['end'] !== null) {
            $to = $this->day(['d' => $covered['end']], 'd', true);
            if ($end === null || $end > $to) {
                throw new LogicException('FixtureApiClient: the fixture was captured through ' . $covered['end']
                    . ', but this call asks through ' . ($params['end_date'] ?? '(no end_date)') . '. Re-capture or add a route().');
            }
        }

        $meeting = isset($params['meeting_id']) ? (string) $params['meeting_id'] : null;
        $out = [];
        foreach ($records as $record) {
            if (!is_array($record) || !isset($record['date_int'], $record['change_id'], $record['meeting_id'])) {
                $out[] = $record;   // malformed data (a test of the caller's validation) passes through untouched
                continue;
            }
            $ts = (int) $record['date_int'];
            if (($start !== null && $ts < $start) || ($end !== null && $ts > $end)) {
                continue;
            }
            if ($meeting !== null && (string) $record['meeting_id'] !== $meeting) {
                continue;
            }
            $out[] = $record;
        }

        if (array_filter($out, 'is_array') === $out) {
            usort($out, static function (array $a, array $b): int {
                return [(int) ($b['date_int'] ?? 0), (int) ($b['change_id'] ?? 0)] <=> [(int) ($a['date_int'] ?? 0), (int) ($a['change_id'] ?? 0)];
            });
        }

        return $out;
    }

    /**
     * @param array<mixed>         $rows
     * @param array<string, mixed> $params
     *
     * @return array<mixed>
     */
    private function serveSearch(array $rows, array $params): array
    {
        if (!$this->isList($rows)) {
            return $rows;
        }
        $include = [];
        $exclude = [];
        foreach ($this->idList($params, 'meeting_ids') as $id) {
            if ($id < 0) {
                $exclude[-$id] = true;
            } else {
                $include[$id] = true;
            }
        }

        $mode = (string) ($params['advanced_published'] ?? '1');
        $out = [];
        foreach ($rows as $row) {
            if (!is_array($row) || !isset($row['id_bigint'])) {
                $out[] = $row;   // malformed data passes through untouched
                continue;
            }
            $id = (int) $row['id_bigint'];
            if ($include !== [] && !isset($include[$id])) {
                continue;
            }
            if (isset($exclude[$id])) {
                continue;
            }
            if (isset($row['published'])) {
                $published = (string) $row['published'] === '1';
                if (($mode === '1' && !$published) || ($mode !== '1' && $mode !== '0' && $published)) {
                    continue;
                }
            }
            $out[] = $row;
        }

        if (isset($params['data_field_key']) && $out !== []) {
            $keep = array_flip(array_filter(array_map('trim', explode(',', (string) $params['data_field_key']))));
            $filtered = array_map(static fn ($row): array => is_array($row) ? array_intersect_key($row, $keep) : [], $out);
            if (array_filter($filtered) !== []) {
                $out = $filtered;
            }
        }

        return $out;
    }

    /**
     * @param array<mixed> $data
     */
    private function isList(array $data): bool
    {
        return $data === [] || array_keys($data) === range(0, count($data) - 1);
    }

    /**
     * Unix time of a Y-m-d parameter (end of day for $endOfDay), or null when absent. Bad dates are HTTP 422.
     *
     * @param array<string, mixed> $params
     */
    private function day(array $params, string $key, bool $endOfDay): ?int
    {
        if (!isset($params[$key])) {
            return null;
        }
        $text = (string) $params[$key];
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $text, new DateTimeZone('UTC'));
        if ($date === false || $date->format('Y-m-d') !== $text) {
            throw new ApiException('HTTP 422 (' . $key . ' must be Y-m-d)', 422, 'https://fixture.invalid');
        }

        return $date->getTimestamp() + ($endOfDay ? 86399 : 0);
    }

    /**
     * Integer list from "name[]" (list) or "name" (list or comma string).
     *
     * @param array<string, mixed> $params
     *
     * @return array<int, int>
     */
    private function idList(array $params, string $name): array
    {
        $value = $params[$name . '[]'] ?? $params[$name] ?? [];
        if (is_string($value)) {
            $value = explode(',', $value);
        }

        return array_values(array_map('intval', array_filter((array) $value, static fn ($v): bool => $v !== '' && $v !== null)));
    }

    /**
     * @param array<string, mixed> $params
     */
    private function describe(array $params): string
    {
        return json_encode($params, JSON_UNESCAPED_SLASHES) ?: '';
    }
}
