<?php
/**
 * Build the derived fixtures (tests/fixtures/derived) from the captured ones (tests/fixtures/live).
 * Build plan section 5.2.
 *
 *   php bin/build-fixtures.php [--live=DIR] [--out=DIR]
 *
 * Deterministic: the same live files always give byte-identical output, so running this twice leaves
 * `git diff tests/fixtures/derived` clean (CI checks that). Nothing here reads the clock or the network.
 * Change a derived fixture by editing this script and re-running it, never by hand: a re-capture then
 * regenerates every derived file with the new live data.
 *
 * Every file is {"_derived": {"source": [...], "edit": "...", ...}, "response": <the API response body>}.
 * Dates are relative to tests/fixtures/live/_meta.json (window_start, day_d) so they stay inside the
 * captured window. Records that are cloned from live ones get synthetic meeting IDs (21490+ and 20500)
 * so they cannot be mistaken for real meetings. Reads and writes only JSON; needs no WordPress.
 *
 * `make fixtures-derived` runs this.
 */

const DAY = 86400;
/** Change IDs above every live change ID (48003 is the newest at capture), for synthetic records. */
const SYNTH_CHANGE_ID = 49000;

$root = dirname(__DIR__);
$liveDir = $root . '/tests/fixtures/live';
$outDir = $root . '/tests/fixtures/derived';
foreach (array_slice($argv, 1) as $arg) {
    if (strpos($arg, '--live=') === 0) {
        $liveDir = rtrim(substr($arg, 7), '/');
    } elseif (strpos($arg, '--out=') === 0) {
        $outDir = rtrim(substr($arg, 6), '/');
    } else {
        fwrite(STDERR, "usage: php bin/build-fixtures.php [--live=DIR] [--out=DIR]\n");
        exit(2);
    }
}

if (!is_file($liveDir . '/_meta.json')) {
    echo 'No ' . $liveDir . '/_meta.json yet (run `make fixtures` on a machine that can reach the root server): nothing to derive.' . PHP_EOL;
    exit(0);
}

// ---------------------------------------------------------------------------------------------
// Helpers
// ---------------------------------------------------------------------------------------------

function fail(string $message): void
{
    fwrite(STDERR, 'build-fixtures: ' . $message . PHP_EOL);
    exit(1);
}

/** @return array<mixed> */
function read_json(string $path): array
{
    if (!is_file($path)) {
        fail('missing live fixture ' . $path);
    }
    $text = (string) file_get_contents($path);
    if (substr($path, -3) === '.gz') {
        $text = (string) gzdecode($text);
    }
    $data = json_decode($text, true);
    if (!is_array($data)) {
        fail($path . ' is not JSON');
    }

    return $data;
}

/**
 * A live GetChanges-style record built from a template record (a live record's shape and non-snapshot
 * fields) and a template snapshot.
 *
 * $before and $after: false = no such snapshot key, null = snapshot without a "published" key,
 * "0" / "1" = snapshot with that published flag.
 *
 * @param array<string, mixed> $tpl     Live record to copy user, body and name fields from.
 * @param array<string, mixed> $snap    Snapshot to copy (a live record's json_data.after).
 * @param false|null|string    $before
 * @param false|null|string    $after
 *
 * @return array<string, mixed>
 */
function make_record(array $tpl, array $snap, string $type, int $changeId, int $meetingId, int $ts, $before, $after, string $details): array
{
    $json = [];
    foreach (['before' => $before, 'after' => $after] as $side => $published) {
        if ($published === false) {
            continue;
        }
        $copy = $snap;
        $copy['id_bigint'] = (string) $meetingId;
        unset($copy['published']);
        if ($published !== null) {
            // The server emits "published" right after "time_zone"; keep that order.
            $head = [];
            $tail = [];
            $seen = false;
            foreach ($copy as $key => $value) {
                if ($seen) {
                    $tail[$key] = $value;
                } else {
                    $head[$key] = $value;
                }
                if ($key === 'time_zone') {
                    $seen = true;
                }
            }
            $copy = $head + ['published' => $published] + $tail;
        }
        $json[$side] = $copy;
    }

    return [
        'date_int' => (string) $ts,
        'date_string' => gmdate('g:i A, n/j/Y', $ts),
        'change_type' => 'comdef_change_type_' . $type,
        'change_id' => (string) $changeId,
        'meeting_id' => (string) $meetingId,
        'meeting_name' => (string) ($snap['meeting_name'] ?? $tpl['meeting_name']),
        'user_id' => $tpl['user_id'],
        'user_name' => 'redacted',
        'service_body_id' => $tpl['service_body_id'],
        'service_body_name' => $tpl['service_body_name'],
        'meeting_exists' => $type === 'delete' ? '0' : '1',
        'details' => $details,
        'json_data' => $json,
    ];
}

/**
 * Newest first, as the server answers: date_int then change_id, descending.
 *
 * @param array<int, array<string, mixed>> $records
 *
 * @return array<int, array<string, mixed>>
 */
function newest_first(array $records): array
{
    usort($records, static function (array $a, array $b): int {
        return [(int) $b['date_int'], (int) $b['change_id']] <=> [(int) $a['date_int'], (int) $a['change_id']];
    });

    return array_values($records);
}

/**
 * @param array<int, array<string, mixed>> $records
 *
 * @return array<string, mixed>
 */
function first_where(array $records, callable $test): array
{
    foreach ($records as $record) {
        if ($test($record)) {
            return $record;
        }
    }
    fail('no live record matches the template filter; was the capture empty?');

    return [];
}

/**
 * @param array<string, mixed> $record
 *
 * @return array<string, mixed>
 */
function with_published(array $record, $before, $after): array
{
    foreach (['before' => $before, 'after' => $after] as $side => $published) {
        if (!isset($record['json_data'][$side])) {
            continue;
        }
        if ($published === null) {
            unset($record['json_data'][$side]['published']);
        } else {
            $record['json_data'][$side]['published'] = $published;
        }
    }

    return $record;
}

/**
 * @param array<string, mixed> $record
 *
 * @return array<string, mixed>
 */
function at_time(array $record, int $ts): array
{
    $record['date_int'] = (string) $ts;
    $record['date_string'] = gmdate('g:i A, n/j/Y', $ts);

    return $record;
}

/** @var array<string, string> $written */
$written = [];

/**
 * @param array<int, string>   $source
 * @param array<string, mixed> $extra
 * @param array<mixed>         $response
 */
function write_derived(string $outDir, string $name, array $source, string $edit, array $extra, array $response): void
{
    global $written;
    $doc = [
        '_derived' => ['built_by' => 'bin/build-fixtures.php', 'source' => $source, 'edit' => $edit] + $extra,
        'response' => $response,
    ];
    $json = json_encode($doc, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    if (!is_dir($outDir) && !mkdir($outDir, 0777, true) && !is_dir($outDir)) {
        fail('cannot create ' . $outDir);
    }
    file_put_contents($outDir . '/' . $name, $json . "\n");
    $written[$name] = $name;
}

// ---------------------------------------------------------------------------------------------
// Live inputs
// ---------------------------------------------------------------------------------------------

$meta = read_json($liveDir . '/_meta.json');
$windowStart = (int) $meta['window_start'];
$dayD = (new DateTimeImmutable($meta['day_d'] . ' 00:00:00', new DateTimeZone('UTC')))->getTimestamp();
$region = (int) $meta['region'];

$serverInfo = read_json($liveDir . '/server-info.json');
$bodies = read_json($liveDir . '/service-bodies.json');
$window = read_json($liveDir . '/changes-window-' . $region . '.json');
$bootstrap = read_json($liveDir . '/bootstrap.json.gz');
$search = read_json($liveDir . '/search-candidates.json');
$truncBase = read_json($liveDir . '/history/named-21028.json');
$newTpl = read_json($liveDir . '/history/21430.json')[0];       // a live "created published" record

if (($newTpl['change_type'] ?? '') !== 'comdef_change_type_new') {
    fail('history/21430.json no longer starts with a creation record; update the template choice');
}
$tplSnap = $newTpl['json_data']['after'];

$bootMaxId = 0;
$bootMaxChange = 0;
foreach ($bootstrap as $record) {
    $bootMaxId = max($bootMaxId, (int) $record['meeting_id']);
    $bootMaxChange = max($bootMaxChange, (int) $record['change_id']);
}
$earliestNewId = $bootMaxId + 1;   // what the plugin computes from this bootstrap (D-1 watermark + 1)
$cap = (int) $serverInfo[0]['changesPerMeeting'];

// ---------------------------------------------------------------------------------------------
// GetServerInfo variants (the live key is blanked: it is the server's public Google Maps key, and
// derived files should not copy it around)
// ---------------------------------------------------------------------------------------------

$info = $serverInfo[0];
$info['google_api_key'] = null;

$agg = $info;
$agg['aggregator_mode_enabled'] = true;
write_derived($outDir, 'server-info-aggregator.json', ['live/server-info.json'],
    'aggregator_mode_enabled set to true (a real boolean, as bmlt-server sends it); google_api_key set to null.',
    [], [$agg]);

$aggString = $info;
$aggString['aggregator_mode_enabled'] = '1';
write_derived($outDir, 'server-info-aggregator-string.json', ['live/server-info.json'],
    'aggregator_mode_enabled set to the string "1" (older or proxied servers); google_api_key set to null.',
    [], [$aggString]);

write_derived($outDir, 'aggregator-changes.json', [],
    'An aggregator writes no change records, so GetChanges answers []. Same as live/aggregator-changes.json when it was captured.',
    [], []);

$unlimited = $info;
$unlimited['changesPerMeeting'] = '0';
write_derived($outDir, 'server-info-unlimited.json', ['live/server-info.json'],
    'changesPerMeeting set to "0" (unlimited), so no history is ever truncated; google_api_key set to null.',
    [], [$unlimited]);

write_derived($outDir, 'window-empty.json', [],
    'A window with no change records: GetChanges answers [].',
    [], []);

// ---------------------------------------------------------------------------------------------
// UTC day boundaries
// ---------------------------------------------------------------------------------------------

$liveNew = [];
foreach ($window as $record) {
    if ($record['change_type'] === 'comdef_change_type_new') {
        $liveNew[(int) $record['meeting_id']] = $record;
    }
}
$boundaryPlan = [
    21429 => [$windowStart - 1, 'window_start - 1'],
    21430 => [$windowStart, 'window_start'],
    21431 => [$windowStart + 1, 'window_start + 1'],
    21479 => [$dayD - 1, 'D-1 23:59:59 UTC (the last second of the padding day)'],
];
$boundaryRecords = [];
$boundaryNotes = [];
foreach ($boundaryPlan as $id => [$ts, $label]) {
    if (!isset($liveNew[$id])) {
        fail('live window has no creation record for meeting ' . $id);
    }
    $boundaryRecords[] = at_time($liveNew[$id], $ts);
    $boundaryNotes[(string) $id] = $label;
}
write_derived($outDir, 'utc-boundary.json', ['live/changes-window-' . $region . '.json', 'live/_meta.json'],
    'Four live creation records (meetings 21429, 21430, 21431, 21479) with date_int moved to the seconds around the window start. '
    . 'Only the records at window_start and window_start + 1 are inside the exact window; the other two are on the padding day D-1 '
    . '(GetChanges start_date = D-1 returns the whole day) or just before the start.',
    [
        'window_start' => $windowStart,
        'day_d' => $meta['day_d'],
        'date_int_of_meeting' => $boundaryNotes,
        'inside_exact_window' => [21430, 21431],
    ],
    newest_first($boundaryRecords));

// ---------------------------------------------------------------------------------------------
// Bootstrap end_date boundary
// ---------------------------------------------------------------------------------------------

$boundaryTs = $dayD - 1;   // D-1 23:59:59 UTC: the last second end_date=D-1 covers
$bootTpl = first_where($bootstrap, static fn (array $r): bool => $r['change_type'] === 'comdef_change_type_new'
    && isset($r['json_data']['after']));
$bootSnap = $bootTpl['json_data']['after'];
$synth = [
    [$earliestNewId, $boundaryTs, 1],               // inside: the last second of D-1
    [$earliestNewId + 7, $dayD, 2],                 // outside: first second of D
    [$earliestNewId + 8, $dayD + 6 * 3600 + 1800, 3], // outside: later on D
];
$spliced = $bootstrap;
foreach ($synth as [$id, $ts, $k]) {
    $spliced[] = make_record($bootTpl, $bootSnap, 'new', $bootMaxChange + $k, $id, $ts, false, '1', 'The meeting was created.');
}
write_derived($outDir, 'bootstrap-boundary.json', ['live/bootstrap.json.gz', 'live/_meta.json'],
    'The live whole-server bootstrap (D-30..D-1) plus three synthetic creation records cloned from a live one: meeting ' . $earliestNewId
    . ' at D-1 23:59:59 UTC (inside end_date=D-1) and meetings ' . ($earliestNewId + 7) . ' and ' . ($earliestNewId + 8)
    . ' on day D (outside it), so the file looks like an unbounded response. A correct bound ignores records after D-1 23:59:59.',
    [
        'boundary_ts' => $boundaryTs,
        'live_max_meeting_id' => $bootMaxId,
        'max_id_until_boundary' => $earliestNewId,
        'max_id_unbounded' => $earliestNewId + 8,
    ],
    newest_first($spliced));

// ---------------------------------------------------------------------------------------------
// Histories for the republish check
// ---------------------------------------------------------------------------------------------

$cid = SYNTH_CHANGE_ID;

// A restore: a "new" record with an ID below the earliest new ID, for a meeting that was published before.
$restoreId = 20500;
$restoreHistory = [
    make_record($newTpl, $tplSnap, 'new', $cid + 3, $restoreId, $windowStart + 2 * DAY, false, '1', 'The meeting was created.'),
    make_record($newTpl, $tplSnap, 'delete', $cid + 2, $restoreId, $windowStart - 199 * DAY, '1', false, 'The meeting was deleted.'),
    make_record($newTpl, $tplSnap, 'new', $cid + 1, $restoreId, $windowStart - 200 * DAY, false, '1', 'The meeting was created.'),
];
write_derived($outDir, 'restore-published.json', ['live/history/21430.json', 'live/bootstrap.json.gz'],
    'No restore was found on wszf (live/restores.json is empty), and a published restore never has been, so this is built: the history of meeting '
    . $restoreId . ' (an ID below the earliest new ID) cloned from live meeting 21430. It was created published 200 days before the window, '
    . 'deleted a day later, and re-created ("restored") published inside the window. The prior published history makes the restore a republish.',
    [
        'meeting_id' => $restoreId,
        'earliest_new_id' => $earliestNewId,
        'restore_change_id' => $cid + 3,
    ],
    $restoreHistory);

// Two records in the same second: a publish, an unpublish and a republish, plus an earlier creation.
$pairId = 21496;
$pairTs = $windowStart + 3 * DAY;
write_derived($outDir, 'same-second-pair.json', ['live/history/21430.json'],
    'History of synthetic meeting ' . $pairId . ' cloned from live meeting 21430: created unpublished 2 days before, then three records in ONE second: '
    . 'published (change ' . ($cid + 11) . '), unpublished (' . ($cid + 12) . ') and published again (' . ($cid + 13) . '). '
    . 'Judging change ' . ($cid + 13) . ' by date_int would ignore the other two and call it a first publish; judging by change_id sees the republish.',
    [
        'meeting_id' => $pairId,
        'date_int_of_pair' => $pairTs,
        'republish_change_id' => $cid + 13,
    ],
    newest_first([
        make_record($newTpl, $tplSnap, 'change', $cid + 13, $pairId, $pairTs, '0', '1', 'The meeting was published.'),
        make_record($newTpl, $tplSnap, 'change', $cid + 12, $pairId, $pairTs, '1', '0', 'The meeting was unpublished.'),
        make_record($newTpl, $tplSnap, 'change', $cid + 11, $pairId, $pairTs, '0', '1', 'The meeting was published.'),
        make_record($newTpl, $tplSnap, 'new', $cid + 10, $pairId, $pairTs - 2 * DAY, false, '0', 'The meeting was created.'),
    ]));

// Dormancy: published, unpublished more than 12 months ago, republished inside the window.
$dormantId = 21497;
write_derived($outDir, 'dormancy-expired.json', ['live/history/21430.json'],
    'History of synthetic meeting ' . $dormantId . ': created published 400 days before the window start, unpublished a day later, republished '
    . '5 days into the window. With the default 12 month dormancy the republish lookup starts after the first two records, '
    . 'so the meeting counts as new.',
    [
        'meeting_id' => $dormantId,
        'republish_change_id' => $cid + 22,
        'republish_date_int' => $windowStart + 5 * DAY,
    ],
    newest_first([
        make_record($newTpl, $tplSnap, 'change', $cid + 22, $dormantId, $windowStart + 5 * DAY, '0', '1', 'The meeting was published.'),
        make_record($newTpl, $tplSnap, 'change', $cid + 21, $dormantId, $windowStart - 399 * DAY, '1', '0', 'The meeting was unpublished.'),
        make_record($newTpl, $tplSnap, 'new', $cid + 20, $dormantId, $windowStart - 400 * DAY, false, '1', 'The meeting was created.'),
    ]));

// Several publish events for one meeting inside the window (none existed on wszf at capture time).
$multiId = 21494;
write_derived($outDir, 'several-publish-events.json', ['live/history/21430.json'],
    'No live meeting had two publish events inside the window at capture time (wszf had 18 in an earlier month), so this is built: '
    . 'synthetic meeting ' . $multiId . ' created published on window day 1 (event 1), unpublished on day 2, published again on day 3 (event 2). '
    . 'It serves as both the window response and the history for that meeting. Event 2 is a republish; event 1 is the first publish.',
    [
        'meeting_id' => $multiId,
        'first_publish_change_id' => $cid + 30,
        'republish_change_id' => $cid + 32,
    ],
    newest_first([
        make_record($newTpl, $tplSnap, 'change', $cid + 32, $multiId, $windowStart + 3 * DAY, '0', '1', 'The meeting was published.'),
        make_record($newTpl, $tplSnap, 'change', $cid + 31, $multiId, $windowStart + 2 * DAY, '1', '0', 'The meeting was unpublished.'),
        make_record($newTpl, $tplSnap, 'new', $cid + 30, $multiId, $windowStart + 1 * DAY, false, '1', 'The meeting was created.'),
    ]));

// Clock skew: change_id order and date_int order disagree. Created unpublished (day 1), published (change +101,
// day 3), unpublished (change +102, dated day 2: earlier, though it came later), published again (+103, day 4).
$skewId = 21493;
write_derived($outDir, 'clock-skew.json', ['live/history/21430.json'],
    'History of synthetic meeting ' . $skewId . ' whose change_id order and date_int order disagree: created unpublished (change ' . ($cid + 100)
    . ', window day 1), published (' . ($cid + 101) . ', day 3), unpublished (' . ($cid + 102) . ', dated day 2) and published again ('
    . ($cid + 103) . ', day 4). By change_id, ' . ($cid + 101) . ' is a first publish on day 3; ordered by date_int, the unpublish would come '
    . 'before it, both publishes would look like republishes, and the meeting would not be new.',
    [
        'meeting_id' => $skewId,
        'first_publish_change_id' => $cid + 101,
        'first_publish_date_int' => $windowStart + 3 * DAY,
        'change_id_order' => [$cid + 100, $cid + 101, $cid + 102, $cid + 103],
        'date_int_order' => [$cid + 100, $cid + 102, $cid + 101, $cid + 103],
    ],
    newest_first([
        make_record($newTpl, $tplSnap, 'change', $cid + 103, $skewId, $windowStart + 4 * DAY, '0', '1', 'The meeting was published.'),
        make_record($newTpl, $tplSnap, 'change', $cid + 102, $skewId, $windowStart + 2 * DAY, '1', '0', 'The meeting was unpublished.'),
        make_record($newTpl, $tplSnap, 'change', $cid + 101, $skewId, $windowStart + 3 * DAY, '0', '1', 'The meeting was published.'),
        make_record($newTpl, $tplSnap, 'new', $cid + 100, $skewId, $windowStart + 1 * DAY, false, '0', 'The meeting was created.'),
    ]));

// ---------------------------------------------------------------------------------------------
// Truncated histories (spec "Change-log cap")
// ---------------------------------------------------------------------------------------------

// Base: live meeting 21028's four surviving edit records (published 1 to 1), whose creation record was pruned.
$edits = [];
foreach (newest_first($truncBase) as $record) {
    if ($record['change_type'] === 'comdef_change_type_change') {
        $edits[] = $record;
    }
}
$edits = array_reverse($edits);   // oldest first
if (count($edits) < 4) {
    fail('live/history/named-21028.json no longer has four change records');
}
$edits = array_slice($edits, -4);

/**
 * Window records for one meeting: $count edits (the four live ones, then clones of the newest), one per day
 * from window day 1, none of them a creation record.
 *
 * @param array<int, array<string, mixed>> $edits
 *
 * @return array<int, array<string, mixed>>
 */
function truncated_records(array $edits, int $meetingId, int $count, int $windowStart, int $firstChange): array
{
    $records = [];
    for ($k = 0; $k < $count; $k++) {
        $base = $edits[min($k, count($edits) - 1)];
        $record = at_time($base, $windowStart + ($k + 1) * DAY);
        $record['change_id'] = (string) ($firstChange + $k);
        $record['meeting_id'] = (string) $meetingId;
        foreach (['before', 'after'] as $side) {
            if (isset($record['json_data'][$side])) {
                $record['json_data'][$side]['id_bigint'] = (string) $meetingId;
            }
        }
        $records[] = $record;
    }

    return newest_first($records);
}

$truncSources = ['live/history/named-21028.json', 'live/bootstrap.json.gz', 'live/server-info.json'];
$truncCommon = ' All records are published-to-published edits (no creation record), one per day from window day 1 (oldest at window_start + 1 day), '
    . 'edited from live meeting 21028, whose creation record the server pruned. changesPerMeeting is ' . $cap . '. The earliest new ID for the captured '
    . 'bootstrap is ' . $earliestNewId . '.';
write_derived($outDir, 'truncated-high-id.json', $truncSources,
    'Window records for synthetic meeting 21490, an ID at or above the earliest new ID: exactly ' . $cap . ' records, no creation record, so the history is truncated '
    . 'and the meeting counts as new if a search confirms it.' . $truncCommon,
    ['meeting_id' => 21490, 'earliest_new_id' => $earliestNewId, 'changes_per_meeting' => $cap, 'oldest_record_date_int' => $windowStart + DAY],
    truncated_records($edits, 21490, $cap, $windowStart, $cid + 40));
write_derived($outDir, 'truncated-low-id.json', $truncSources,
    'Window records for synthetic meeting 19999, an ID below the earliest new ID: exactly ' . $cap . ' records, no creation record. The meeting existed '
    . 'before the window and its publish date is unknown, so it is not new.' . $truncCommon,
    ['meeting_id' => 19999, 'earliest_new_id' => $earliestNewId, 'changes_per_meeting' => $cap, 'oldest_record_date_int' => $windowStart + DAY],
    truncated_records($edits, 19999, $cap, $windowStart, $cid + 50));
write_derived($outDir, 'over-cap.json', $truncSources,
    'Window records for synthetic meeting 21491 with ' . ($cap + 1) . ' records and no creation record: one more than changesPerMeeting, as after an admin '
    . 'lowers the cap (the server prunes a meeting only on its next save). It still counts as truncated (>=, Delta N17).' . $truncCommon,
    ['meeting_id' => 21491, 'earliest_new_id' => $earliestNewId, 'changes_per_meeting' => $cap, 'oldest_record_date_int' => $windowStart + DAY],
    truncated_records($edits, 21491, $cap + 1, $windowStart, $cid + 60));

// A truncated history that never shows the meeting published before its 0 -> 1 record: four unpublished edits
// and then the publish, exactly changesPerMeeting records, no creation record. Two meetings, one on each side
// of the earliest new ID.
$zeroToOne = [];
$zeroIds = [19998 => $cid + 80, 21492 => $cid + 90];
foreach ($zeroIds as $id => $firstChange) {
    for ($k = 0; $k < $cap - 1; $k++) {
        $zeroToOne[] = make_record($newTpl, $tplSnap, 'change', $firstChange + $k, $id, $windowStart + ($k + 1) * DAY, '0', '0', 'The meeting was changed.');
    }
    $zeroToOne[] = make_record($newTpl, $tplSnap, 'change', $firstChange + $cap - 1, $id, $windowStart + $cap * DAY, '0', '1', 'The meeting was published.');
}
write_derived($outDir, 'truncated-zero-to-one.json', ['live/history/21430.json', 'live/bootstrap.json.gz', 'live/server-info.json'],
    'Window records (and lookup histories) for synthetic meetings 19998 (below the earliest new ID) and 21492 (above it): each has '
    . ($cap - 1) . ' unpublished edits (0 to 0) on window days 1 to ' . ($cap - 1) . ' and a 0 to 1 publish on day ' . $cap . ', so '
    . $cap . ' records (changesPerMeeting) with no creation record. The history is truncated and shows no earlier publish: only the ID rule decides.',
    [
        'meeting_ids' => array_keys($zeroIds),
        'earliest_new_id' => $earliestNewId,
        'changes_per_meeting' => $cap,
        'publish_change_ids' => array_map(static fn (int $c): int => $c + $cap - 1, $zeroIds),
        'oldest_record_date_int' => $windowStart + DAY,
        'publish_date_int' => $windowStart + $cap * DAY,
    ],
    newest_first($zeroToOne));

// ---------------------------------------------------------------------------------------------
// Snapshots without "published", rollbacks, empty json_data
// ---------------------------------------------------------------------------------------------

$plain = [];
foreach ($window as $record) {
    if (
        $record['change_type'] === 'comdef_change_type_change'
        && ($record['json_data']['before']['published'] ?? null) === '1'
        && ($record['json_data']['after']['published'] ?? null) === '1'
    ) {
        $plain[] = $record;
    }
}
if (count($plain) < 4) {
    fail('live window has fewer than four published-to-published change records to derive from');
}
$legacyA = with_published($plain[0], null, '1');   // before has no flag, after published
$legacyB = with_published($plain[1], '0', null);   // before unpublished, after has no flag
$legacyC = with_published($plain[2], null, null);  // neither has a flag
$legacyD = $plain[3];
$legacyD['json_data'] = [];                         // a change with neither snapshot
write_derived($outDir, 'legacy-missing-published.json', ['live/changes-window-' . $region . '.json'],
    'Four live "change" records with the published flag removed (a snapshot omits it when it is null, Delta S5): A has no before.published and after.published "1"; '
    . 'B has before.published "0" and no after.published; C has neither; D has json_data [] (neither snapshot). None is a first-publish event.',
    [
        'records' => [
            $legacyA['change_id'] => 'A: before has no published, after "1"',
            $legacyB['change_id'] => 'B: before "0", after has no published',
            $legacyC['change_id'] => 'C: neither has published',
            $legacyD['change_id'] => 'D: json_data is []',
        ],
    ],
    newest_first([$legacyA, $legacyB, $legacyC, $legacyD]));

$rollA = $plain[0];
$rollA['change_type'] = 'comdef_change_type_rollback';
$rollA = with_published($rollA, '0', '1');
$rollB = $plain[1];
$rollB['change_type'] = 'comdef_change_type_rollback';
write_derived($outDir, 'rollback.json', ['live/changes-window-' . $region . '.json'],
    'Two live "change" records turned into comdef_change_type_rollback (legacy servers only; wszf has none): A is a rollback from unpublished to published '
    . '(a first-publish event, treated like a change), B a rollback that leaves the meeting published (not an event).',
    [
        'records' => [
            $rollA['change_id'] => 'A: rollback 0 to 1',
            $rollB['change_id'] => 'B: rollback 1 to 1',
        ],
    ],
    newest_first([$rollA, $rollB]));

// ---------------------------------------------------------------------------------------------
// Service bodies
// ---------------------------------------------------------------------------------------------

$bodyTpl = null;
foreach ($bodies as $row) {
    if ($row['id'] === '1157') {
        $bodyTpl = $row;
    }
}
if ($bodyTpl === null) {
    fail('live service bodies have no body 1157');
}
$extra = [
    ['2001', '1', 'RS', 'Second Test Region'],
    ['2002', '2001', 'AS', 'Second Test Region North Area'],
    ['2003', '2001', 'AS', 'Second Test Region South Area'],
];
$two = $bodies;
foreach ($extra as [$id, $parent, $type, $name]) {
    $two[] = ['id' => $id, 'parent_id' => $parent, 'name' => $name, 'description' => $name, 'type' => $type]
        + ['url' => '', 'helpline' => '', 'world_id' => '', 'meeting_update_url' => ''];
}
write_derived($outDir, 'bodies-two-regions.json', ['live/service-bodies.json'],
    'The live service bodies plus a second region subtree under the zone: RS 2001 (parent 1) with areas 2002 and 2003, so services such as 1155,2001 '
    . 'need two query bodies.',
    ['added_ids' => ['2001', '2002', '2003']],
    $two);

$noParent = [];
$changed = [];
foreach ($bodies as $row) {
    if ($row['parent_id'] === '0') {
        $row['parent_id'] = '';
        $changed[] = $row['id'];
    }
    $noParent[] = $row;
}
write_derived($outDir, 'bodies-root-empty-parent.json', ['live/service-bodies.json'],
    'The live service bodies with the root body\'s parent_id "0" replaced by "" (what bmlt-server source says it sends, Delta S1; wszf actually sends "0"). '
    . 'Both mean "no parent".',
    ['root_ids' => $changed],
    $noParent);

// ---------------------------------------------------------------------------------------------
// A meeting first published in one area and then moved to another (spec §Edge cases, reassigned meetings)
// ---------------------------------------------------------------------------------------------

$movedLive = read_json($liveDir . '/history/moved-19116-in-1158.json');
$moveTpl = first_where($movedLive, static fn (array $r): bool => ($r['json_data']['before']['service_body_bigint'] ?? '') === '1163'
    && ($r['json_data']['after']['service_body_bigint'] ?? '') === '1158');
$movedId = 21495;
$fromTpl = $newTpl;
$fromTpl['service_body_id'] = '1163';
$fromTpl['service_body_name'] = 'South East Barrio Area';
$fromSnap = $tplSnap;
$fromSnap['service_body_bigint'] = '1163';
$moveRecord = at_time($moveTpl, $windowStart + 2 * DAY);
$moveRecord['change_id'] = (string) ($cid + 71);
$moveRecord['meeting_id'] = (string) $movedId;
foreach (['before', 'after'] as $side) {
    $moveRecord['json_data'][$side]['id_bigint'] = (string) $movedId;
}
write_derived($outDir, 'moved-meeting.json', ['live/history/moved-19116-in-1158.json', 'live/history/21430.json'],
    'Region window records for synthetic meeting ' . $movedId . ': created published in area 1163 on window day 1 (filed under 1163), then moved to '
    . 'area 1158 on day 2 by a clone of live meeting 19116\'s move record (change 46930, filed under 1158, published 1 to 1). An area 1158 query sees '
    . 'only the move; the region query sees the publish. search-synthetic.json has its current row, in body 1158.',
    [
        'meeting_id' => $movedId,
        'publish_change_id' => $cid + 70,
        'publish_date_int' => $windowStart + DAY,
        'from_body' => 1163,
        'to_body' => 1158,
    ],
    newest_first([
        $moveRecord,
        make_record($fromTpl, $fromSnap, 'new', $cid + 70, $movedId, $windowStart + DAY, false, '1', 'The meeting was created.'),
    ]));

// ---------------------------------------------------------------------------------------------
// Search rows for the synthetic meetings (GetSearchResults&meeting_ids[]=...), so step 3 can confirm them
// ---------------------------------------------------------------------------------------------

$searchTpl = first_where($search, static fn (array $r): bool => $r['id_bigint'] === '21430');
$synthRows = [];
$synthBodies = [
    20500 => ['1162', 'North County Inland Area'],    // restore-published
    21494 => ['1162', 'North County Inland Area'],    // several-publish-events
    21495 => ['1158', 'Habla Hispana Area'],          // moved-meeting, after the move
    21496 => ['1162', 'North County Inland Area'],    // same-second-pair
    21497 => ['1162', 'North County Inland Area'],    // dormancy-expired
    21490 => ['1157', 'Central Area'],                // truncated-high-id
    19999 => ['1157', 'Central Area'],                // truncated-low-id
    21491 => ['1157', 'Central Area'],                // over-cap
    19998 => ['1162', 'North County Inland Area'],    // truncated-zero-to-one, low ID
    21492 => ['1162', 'North County Inland Area'],    // truncated-zero-to-one, high ID
    21493 => ['1162', 'North County Inland Area'],    // clock-skew
];
foreach ($synthBodies as $id => [$body, $bodyName]) {
    $row = $searchTpl;
    $row['id_bigint'] = (string) $id;
    $row['service_body_bigint'] = $body;
    $row['service_body_name'] = $bodyName;
    $row['meeting_name'] = 'Synthetic meeting ' . $id;
    $synthRows[] = $row;
}
write_derived($outDir, 'search-synthetic.json', ['live/search-candidates.json'],
    'Live search row of meeting 21430 cloned once per synthetic meeting ID, with id_bigint, service_body_bigint, service_body_name and meeting_name '
    . 'changed: the published, current rows that GetSearchResults would return for the synthetic histories.',
    ['meeting_ids' => array_keys($synthBodies)],
    $synthRows);

// ---------------------------------------------------------------------------------------------
// Hostile search row
// ---------------------------------------------------------------------------------------------

$row = first_where($search, static fn (array $r): bool => $r['id_bigint'] === '21430');
$row['id_bigint'] = '21498';
$row['meeting_name'] = '<script>alert(1)</script>Evil "Meeting" & <b>Sons</b>';
$row['location_text'] = '<img src=x onerror=alert(2)>';
$row['location_municipality'] = '</style><svg onload=alert(3)>';
$row['comments'] = '<a href="javascript:alert(4)">click</a> {{meeting_name}}';
$row['virtual_meeting_link'] = 'javascript:alert(5)';
$row['venue_type'] = '2';
write_derived($outDir, 'hostile-row.json', ['live/search-candidates.json'],
    'One live search row (meeting 21430) re-ID\'d to synthetic meeting 21498, with HTML and script payloads in meeting_name, location_text, '
    . 'location_municipality, comments and a javascript: virtual_meeting_link, for the escaping tests.',
    ['meeting_id' => 21498],
    [$row]);

echo 'Built ' . count($written) . ' derived fixtures in ' . $outDir . PHP_EOL;
foreach ($written as $name) {
    echo '  ' . $name . PHP_EOL;
}
