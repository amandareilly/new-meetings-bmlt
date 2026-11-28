<?php

namespace NewMeetings\Tests\Fakes;

use NewMeetings\Core\ChangeLog;
use NewMeetings\Core\ChangeRecord;

/**
 * Change records for tests: parsed fixture files, and inline rows shaped like GetChanges records.
 */
final class Records
{
    /**
     * A fixture file, parsed (ordered by change_id).
     *
     * @return ChangeRecord[]
     */
    public static function load(string $relative): array
    {
        return ChangeLog::parse(Fixtures::load($relative));
    }

    /**
     * One GetChanges-shaped row. $before / $after: false = no such snapshot, null = a snapshot without
     * "published", "0" / "1" = that flag.
     *
     * @param false|null|string $before
     * @param false|null|string $after
     *
     * @return array<string, mixed>
     */
    public static function row(int $changeId, int $meetingId, int $ts, string $type, $before, $after, int $body = 1162): array
    {
        $json = [];
        foreach (['before' => $before, 'after' => $after] as $side => $flag) {
            if ($flag === false) {
                continue;
            }
            $json[$side] = ['id_bigint' => (string) $meetingId, 'service_body_bigint' => (string) $body];
            if ($flag !== null) {
                $json[$side]['published'] = $flag;
            }
        }

        return [
            'date_int' => (string) $ts,
            'change_type' => 'comdef_change_type_' . $type,
            'change_id' => (string) $changeId,
            'meeting_id' => (string) $meetingId,
            'service_body_id' => (string) $body,
            'json_data' => $json === [] ? [] : $json,
        ];
    }

    /**
     * Parsed inline rows.
     *
     * @param array<int, array<string, mixed>> $rows
     *
     * @return ChangeRecord[]
     */
    public static function parse(array $rows): array
    {
        return ChangeLog::parse($rows);
    }
}
