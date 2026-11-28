<?php

namespace NewMeetings\Core;

/**
 * Algorithm step 1 (spec §What counts as new): parse a GetChanges response, pick out the first-publish
 * events inside the exact window, and group records by meeting.
 *
 * Records are always ordered by change_id, never by date_int: a production root server had thousands of same-second pairs of
 * records for one meeting, and only change_id orders them.
 */
class ChangeLog
{
    /**
     * Cast every row, drop duplicate change_ids (so the responses of several query bodies can simply be
     * concatenated, Delta N4), and order by change_id ascending.
     *
     * @param array<int, mixed> $json Rows of one or more GetChanges responses.
     *
     * @return ChangeRecord[]
     *
     * @throws InvalidResponse When a row is not an object or lacks a usable ID, date or type.
     */
    public static function parse(array $json): array
    {
        $byChange = [];
        foreach ($json as $row) {
            if (!is_array($row)) {
                throw new InvalidResponse('GetChanges: a record is not an object');
            }
            $record = ChangeRecord::fromArray($row);
            if (!isset($byChange[$record->changeId()])) {
                $byChange[$record->changeId()] = $record;
            }
        }
        ksort($byChange);

        return array_values($byChange);
    }

    /**
     * The first-publish events at or after $windowStart (exact, to the second), ordered by change_id:
     *
     *  - a creation record whose after.published is "1";
     *  - a change or legacy rollback whose before.published is "0" and after.published is "1".
     *
     * A missing flag matches neither (Delta S5). A creation record with after.published "0" is not an event;
     * the meeting becomes a candidate only at a later 0 to 1 change. A delete is never an event. Records on
     * the padding day D-1 (GetChanges start_date is a whole UTC day) before $windowStart are dropped.
     *
     * @param ChangeRecord[] $records
     *
     * @return CandidateEvent[]
     */
    public static function candidateEvents(array $records, int $windowStart): array
    {
        $events = [];
        foreach (self::sorted($records) as $r) {
            if ($r->dateInt() < $windowStart) {
                continue;
            }
            $createdPublished = $r->isCreation() && $r->afterPublished() === true;
            $publishedLater = $r->isChange() && $r->beforePublished() === false && $r->afterPublished() === true;
            if ($createdPublished || $publishedLater) {
                $events[] = CandidateEvent::fromRecord($r);
            }
        }

        return $events;
    }

    /**
     * Records grouped by meeting ID (ascending), each group ordered by change_id ascending.
     *
     * @param ChangeRecord[] $records
     *
     * @return array<int, ChangeRecord[]>
     */
    public static function byMeeting(array $records): array
    {
        $groups = [];
        foreach (self::sorted($records) as $r) {
            $groups[$r->meetingId()][] = $r;
        }
        ksort($groups);

        return $groups;
    }

    /**
     * @param ChangeRecord[] $records
     *
     * @return ChangeRecord[]
     */
    private static function sorted(array $records): array
    {
        usort($records, static fn (ChangeRecord $a, ChangeRecord $b): int => $a->changeId() <=> $b->changeId());

        return $records;
    }
}
