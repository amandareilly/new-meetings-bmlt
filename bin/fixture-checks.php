<?php
/**
 * Print the build plan's "checks" block (the one bin/capture-fixtures.sh prints after a capture) from the
 * fixtures already committed in tests/fixtures/live. Nothing is fetched and nothing depends on today's
 * date: every time below comes from _meta.json and the records themselves.
 *
 *   php bin/fixture-checks.php [--live=DIR]
 *
 * The first block repeats the capture script's lines, in its order and with its labels. "Also noted" adds
 * facts a reviewer needs that the capture script does not print. Needs PHP 8.0+ and zlib; no jq.
 */

$liveDir = dirname(__DIR__) . '/tests/fixtures/live';
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--live=') === 0) {
        $liveDir = rtrim(substr($arg, 7), '/');
    } else {
        fwrite(STDERR, "usage: php bin/fixture-checks.php [--live=DIR]\n");
        exit(2);
    }
}

/** @return array<mixed>|null */
function load(string $dir, string $name): ?array
{
    $path = $dir . '/' . $name;
    if (!is_file($path)) {
        return null;
    }
    $text = (string) file_get_contents($path);
    if (substr($name, -3) === '.gz') {
        $text = (string) gzdecode($text);
    }
    $data = json_decode($text, true);

    return is_array($data) ? $data : null;
}

/** JSON type name, like jq's `type`. */
function jtype(mixed $v): string
{
    if (is_array($v)) {
        return $v === [] || array_keys($v) === range(0, count($v) - 1) ? 'array' : 'object';
    }

    return match (true) {
        is_string($v) => 'string',
        is_bool($v) => 'boolean',
        is_int($v), is_float($v) => 'number',
        default => 'null',
    };
}

function j(mixed $v): string
{
    return (string) json_encode($v, JSON_UNESCAPED_SLASHES);
}

function utc(int $ts): string
{
    return gmdate('Y-m-d H:i:s', $ts) . ' UTC';
}

function line(string $label, string $value): void
{
    echo str_pad($label . ':', 42) . $value . PHP_EOL;
}

$meta = load($liveDir, '_meta.json');
if ($meta === null) {
    fwrite(STDERR, "No _meta.json in $liveDir: nothing to check.\n");
    exit(1);
}
$region = (int) $meta['region'];
$ws = (int) $meta['window_start'];
$names = [
    'info' => 'server-info.json',
    'bodies' => 'service-bodies.json',
    'window' => "changes-window-$region.json",
    'boot' => 'bootstrap.json.gz',
    'endday' => 'end-date-day.json',
    'idsAll' => "ids-$region-all.json",
    'idsPub' => "ids-$region-published.json",
    'search' => 'search-candidates.json',
    'cands' => '_candidates.json',
    'restores' => 'restores.json',
];
$d = [];
foreach ($names as $key => $file) {
    $d[$key] = load($liveDir, $file);
    if ($d[$key] === null) {
        fwrite(STDERR, "Missing or unreadable live fixture: $file\n");
        exit(1);
    }
}
$window = $d['window'];
$boot = $d['boot'];
$cap = (int) ($d['info'][0]['changesPerMeeting'] ?? 0);
$changeTypes = ['comdef_change_type_change', 'comdef_change_type_rollback'];

// Candidate first-publish events, as the capture script finds them (date_int >= window_start).
$events = [];
foreach ($window as $r) {
    $b = $r['json_data']['before']['published'] ?? '';
    $a = $r['json_data']['after']['published'] ?? '';
    if ((int) $r['date_int'] < $ws) {
        continue;
    }
    if (
        ($r['change_type'] === 'comdef_change_type_new' && $a === '1')
        || (in_array($r['change_type'], $changeTypes, true) && $b === '0' && $a === '1')
    ) {
        $events[] = $r;
    }
}
$eventMeetings = [];
foreach ($events as $r) {
    $eventMeetings[$r['meeting_id']][] = $r;
}

// Truncated histories in the window: count >= cap and no creation record.
$byMeeting = [];
foreach ($window as $r) {
    $byMeeting[$r['meeting_id']][] = $r;
}
$truncated = [];
foreach ($byMeeting as $id => $records) {
    $hasNew = in_array('comdef_change_type_new', array_column($records, 'change_type'), true);
    if ($cap > 0 && count($records) >= $cap && !$hasNew) {
        $truncated[] = $id;
    }
}
sort($truncated, SORT_NUMERIC);

$missing = static function (array $records): int {
    $n = 0;
    foreach ($records as $r) {
        if ($r['change_type'] !== 'comdef_change_type_change') {
            continue;
        }
        $j = is_array($r['json_data'] ?? null) ? $r['json_data'] : [];
        if (($j['before']['published'] ?? null) === null || ($j['after']['published'] ?? null) === null) {
            $n++;
        }
    }

    return $n;
};

$noParent = [];
foreach ($d['bodies'] as $row) {
    if ($row['parent_id'] === '' || $row['parent_id'] === '0') {
        $noParent[] = ['id' => $row['id'], 'parent_id' => $row['parent_id'], 'type' => $row['type']];
    }
}

$changeTypesSeen = [];
foreach ($window as $r) {
    unset($r['json_data']);
    foreach ($r as $v) {
        $changeTypesSeen[jtype($v)] = true;
    }
}
$searchTypesSeen = [];
foreach ($d['search'] as $row) {
    foreach ($row as $v) {
        $searchTypesSeen[jtype($v)] = true;
    }
}
ksort($changeTypesSeen);
ksort($searchTypesSeen);

$endDay = array_map(static fn (array $r): int => (int) $r['date_int'], $d['endday']);
$bootMaxId = 0;
$hours = array_fill(0, 24, 0);
foreach ($boot as $r) {
    $bootMaxId = max($bootMaxId, (int) $r['meeting_id']);
    $hours[(int) gmdate('G', (int) $r['date_int'])]++;
}
$hist = [];
foreach ($hours as $h => $n) {
    if ($n > 0) {
        $hist[] = sprintf('%02d:%d', $h, $n);
    }
}
$restoreId = $d['restores'][0]['meeting_id'] ?? null;

echo '== checks: fixtures committed in ' . str_replace(dirname(__DIR__) . '/', '', $liveDir) . ' (nothing fetched)' . PHP_EOL;
line('captured_at (_meta.json)', utc((int) $meta['captured_at']) . ' (' . $meta['captured_at'] . ') from ' . $meta['root']);
line('window', $meta['days'] . ' days from ' . utc($ws) . ' (D=' . $meta['day_d'] . ', start_date=' . $meta['start_date'] . ')');
line('GetChanges envelope (expect array)', jtype($window));
line('changesPerMeeting', (string) $cap);
line('aggregator_mode_enabled type (wszf)', jtype($d['info'][0]['aggregator_mode_enabled'] ?? null));
line('bodies with no parent', j($noParent));
line('scalar types in change records', j(array_keys($changeTypesSeen)));
line('scalar types in search results', j(array_keys($searchTypesSeen)));
line('end_date day covers (UTC)', $endDay === [] ? 'empty' : utc(min($endDay)) . ' .. ' . utc(max($endDay)));
line('bootstrap max id / records', $bootMaxId . ' / ' . count($boot));
line('region ids all / published', count($d['idsAll']) . ' / ' . count($d['idsPub']));
line('candidate events / meetings', count($events) . ' / ' . count($eventMeetings));
line('meetings with >= 2 events', j(array_values(array_map('intval', array_keys(array_filter($eventMeetings, static fn (array $e): bool => count($e) >= 2))))));
line('truncated in window', $truncated === [] ? '(none)' : implode(' ', $truncated));
line('restore found', $restoreId !== null ? (string) $restoreId : 'none (hand-build restore fixture)');
line('records missing a published flag', (string) $missing($window));
line('UTC hour histogram (bootstrap)', implode(' ', $hist));
line('sizes/timings', basename($liveDir) . '/_calls.tsv');

$aggInfo = load($liveDir, 'aggregator-server-info.json');
$aggChanges = load($liveDir, 'aggregator-changes.json');
if ($aggInfo !== null && ($meta['aggregator_root'] ?? null)) {
    line(
        'aggregator root / flag / changes',
        $meta['aggregator_root'] . ' / ' . j($aggInfo[0]['aggregator_mode_enabled'] ?? null) . ' / ' . ($aggChanges === null ? 'n/a' : (string) count($aggChanges))
    );
} else {
    line('aggregator', 'not captured (derived fixtures are used)');
}

// ---------------------------------------------------------------------------------------------
echo PHP_EOL . '== also noted' . PHP_EOL;

$last = $boot === [] ? null : max(array_map(static fn (array $r): int => (int) $r['date_int'], $boot));
line('bootstrap newest record', $last === null ? 'none' : utc($last) . ' (D-1 = ' . $meta['start_date'] . ' has ' . count($endDay) . ' records)');
line('earliest new ID from bootstrap', (string) ($bootMaxId + 1) . ' (max id ' . $bootMaxId . ' + 1)');
$ids = array_map(static fn (array $r): int => (int) $r['meeting_id'], $events);
line('candidate event IDs vs earliest new ID', $ids === [] ? 'none' : 'min ' . min($ids) . ', max ' . max($ids) . '; all above the boundary: ' . (min($ids) > $bootMaxId ? 'yes' : 'NO'));
$fileCands = array_map(static fn (array $r): string => $r['change_id'], $d['cands']);
$mine = array_map(static fn (array $r): string => $r['change_id'], $events);
sort($fileCands);
sort($mine);
line('matches _candidates.json', $fileCands === $mine ? 'yes' : 'NO');

$counts = [];
foreach ($window as $r) {
    $t = str_replace('comdef_change_type_', '', $r['change_type']);
    $counts[$t] = ($counts[$t] ?? 0) + 1;
}
ksort($counts);
$parts = [];
foreach ($counts as $t => $n) {
    $parts[] = "$t:$n";
}
line('window records by type', count($window) . ' (' . implode(' ', $parts) . ')');
line('bootstrap records missing a flag', (string) $missing($boot));

$publishedIds = array_column($d['search'], 'id_bigint');
line('search-candidates (published only)', implode(' ', $publishedIds));

// Truncated histories outside the window (named in the spec).
$histDir = $liveDir . '/history';
$full = [];
foreach (['named-19116', 'named-21028'] as $name) {
    $h = load($histDir, $name . '.json');
    if ($h !== null) {
        $hasNew = in_array('comdef_change_type_new', array_column($h, 'change_type'), true);
        $full[] = $name . ': ' . count($h) . ' records, creation record ' . ($hasNew ? 'present' : 'absent') . ($cap > 0 && count($h) >= $cap && !$hasNew ? ' (truncated)' : '');
    }
}
line('captured histories at the cap', $full === [] ? 'none' : implode('; ', $full));

// Scrub status over every live file.
$unscrubbed = 0;
$files = glob($liveDir . '/*.json*') ?: [];
$files = array_merge($files, glob($histDir . '/*.json') ?: []);
$walk = static function (mixed $node) use (&$walk, &$unscrubbed): void {
    if (!is_array($node)) {
        return;
    }
    if (isset($node['user_name']) && $node['user_name'] !== 'redacted') {
        $unscrubbed++;
    }
    foreach ($node as $child) {
        $walk($child);
    }
};
foreach ($files as $file) {
    $walk(load(dirname($file), basename($file)));
}
line('user_name values not "redacted"', (string) $unscrubbed . ' in ' . count($files) . ' files');

$gkey = $d['info'][0]['google_api_key'] ?? null;
line('google_api_key in live/server-info.json', is_string($gkey) && $gkey !== '' ? 'PRESENT (' . substr($gkey, 0, 6) . '..., ' . strlen($gkey) . ' chars): the server publishes it, but it is not in the capture script\'s scrub list' : 'absent or null');
