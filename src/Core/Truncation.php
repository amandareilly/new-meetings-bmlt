<?php

namespace NewMeetings\Core;

/**
 * Change-log cap (spec §Change-log cap): a root server may keep only the last N changes per meeting
 * (GetServerInfo changesPerMeeting; 0 means unlimited). A meeting whose records number N or more, with no
 * creation record among them, may have lost earlier records.
 *
 * The spec says "exactly changesPerMeeting". This uses >= (Delta N17, approved by the owner 2026-11-14):
 * when an admin lowers the cap, bmlt-server prunes a meeting only on its next save, so a meeting can keep
 * more than N records until then. Known blind spots are in build plan §6.3 (after N17).
 */
class Truncation
{
    /**
     * @param ChangeRecord[] $recordsForMeeting
     */
    public static function isTruncated(array $recordsForMeeting, int $cap): bool
    {
        if ($cap <= 0) {
            return false;
        }
        if (count($recordsForMeeting) < $cap) {
            return false;
        }
        foreach ($recordsForMeeting as $r) {
            if ($r->isCreation()) {
                return false;
            }
        }

        return true;
    }

    /**
     * IDs (ascending) of the meetings whose window records look truncated.
     *
     * @param array<int, ChangeRecord[]> $byMeeting ChangeLog::byMeeting() of the raw window response.
     *
     * @return int[]
     */
    public static function truncatedMeetingIds(array $byMeeting, int $cap): array
    {
        $ids = [];
        foreach ($byMeeting as $id => $records) {
            if (self::isTruncated($records, $cap)) {
                $ids[] = (int) $id;
            }
        }
        sort($ids);

        return $ids;
    }
}
