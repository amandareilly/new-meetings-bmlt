<?php

namespace NewMeetings\Core;

use LogicException;

/**
 * Combine the window's events, their verdicts and the truncated-history rule into one first-publish date per
 * meeting (Algorithm steps 2 and 4, spec §Rules, Delta P1).
 *
 * Meetings whose window records are not truncated: the date is that of the earliest passing event,
 * "earliest" by change_id. A failed event is dropped on its own; the meeting's other events still count.
 *
 * Meetings whose window records are truncated (Truncation::isTruncated) with an ID at or above the earliest
 * new ID, "dated by publish" (Delta P1, approved by the owner 2026-11-14). Their window records are all
 * the records that survive:
 *
 *  (a) The earliest surviving publish record by change_id (a 0 to 1 change or rollback, or a created-published
 *      record) is the first-publish event, judged against the surviving history before it with the normal
 *      republish and dormancy checks. If it passes, its date_int is the date, exactly, and the meeting is new
 *      only if that date is inside the window (a publish on the padding day D - 1 before the start is not).
 *  (b) If there is no surviving publish record, or the earliest one is itself a republish (a surviving record
 *      before it shows the meeting published), the meeting was already published before the records that
 *      show it: the date is the spec's estimate, max(window start, min(oldest surviving record's date_int by
 *      change_id, 00:00 UTC of the first watermark day reaching its ID)) (Delta N12 for 00:00).
 *  (c) If no surviving record shows the meeting published at all, it is not new. Step 3 only lists published
 *      meetings, so this should not happen with consistent data; it is guarded anyway.
 *
 * Truncated meetings below the earliest new ID existed before the window and their publish date is unknown;
 * their events fail RepublishCheck::passes(), so they are not new (accepted limitation).
 */
class NewMeetingFinder
{
    /**
     * Meeting ID => first-publish Unix time, by meeting ID ascending.
     *
     * @param CandidateEvent[]           $events
     * @param array<int, HistoryVerdict> $verdicts     change_id => verdict, for every event that needs a lookup.
     * @param int[]                      $truncatedIds Truncation::truncatedMeetingIds() of the window records.
     * @param array<int, ChangeRecord[]> $byMeeting    ChangeLog::byMeeting() of the window records.
     * @param array<string, int>         $watermark    Watermark entries (state, bootstrap and today's observation).
     *
     * @return array<int, int>
     *
     * @throws LogicException When an event that needs a lookup has no verdict.
     */
    public static function firstPublishDates(
        array $events,
        array $verdicts,
        array $truncatedIds,
        array $byMeeting,
        int $earliestNewId,
        array $watermark,
        int $windowStart,
        int $dormancyMonths
    ): array {
        return array_map(
            static fn (array $found): int => $found['first_publish'],
            self::find($events, $verdicts, $truncatedIds, $byMeeting, $earliestNewId, $watermark, $windowStart, $dormancyMonths)
        );
    }

    /**
     * Same as firstPublishDates(), with whether each date is the truncation estimate (case (b)).
     *
     * @param CandidateEvent[]           $events
     * @param array<int, HistoryVerdict> $verdicts
     * @param int[]                      $truncatedIds
     * @param array<int, ChangeRecord[]> $byMeeting
     * @param array<string, int>         $watermark
     *
     * @return array<int, array{first_publish: int, via_truncation: bool}>
     */
    public static function find(
        array $events,
        array $verdicts,
        array $truncatedIds,
        array $byMeeting,
        int $earliestNewId,
        array $watermark,
        int $windowStart,
        int $dormancyMonths
    ): array {
        $found = [];
        foreach (self::passingEvents($events, $verdicts, $earliestNewId) as $id => $e) {
            $found[$id] = ['first_publish' => $e->dateInt(), 'via_truncation' => false];
        }

        foreach ($truncatedIds as $id) {
            $id = (int) $id;
            if ($id < $earliestNewId) {
                continue;
            }
            unset($found[$id]);
            $dated = self::datedByPublish($byMeeting[$id] ?? [], $id, $watermark, $windowStart, $dormancyMonths);
            if ($dated !== null) {
                $found[$id] = $dated;
            }
        }
        ksort($found);

        return $found;
    }

    /**
     * IDs whose date in find() is the truncation estimate (for Confirmer::confirm()).
     *
     * @param array<int, array{first_publish: int, via_truncation: bool}> $found
     *
     * @return int[]
     */
    public static function viaTruncation(array $found): array
    {
        return array_keys(array_filter($found, static fn (array $f): bool => $f['via_truncation']));
    }

    /**
     * The earliest passing event of each meeting, by change_id.
     *
     * @param CandidateEvent[]           $events
     * @param array<int, HistoryVerdict> $verdicts
     *
     * @return array<int, CandidateEvent>
     */
    private static function passingEvents(array $events, array $verdicts, int $earliestNewId): array
    {
        $first = [];
        foreach ($events as $e) {
            if (RepublishCheck::needsLookup($e, $earliestNewId)) {
                $verdict = $verdicts[$e->changeId()] ?? null;
                if (!$verdict instanceof HistoryVerdict) {
                    throw new LogicException('No history verdict for change ' . $e->changeId() . ' (meeting ' . $e->meetingId() . ').');
                }
                if (!RepublishCheck::passes($verdict, $e, $earliestNewId)) {
                    continue;
                }
            }
            $id = $e->meetingId();
            if (!isset($first[$id]) || $e->changeId() < $first[$id]->changeId()) {
                $first[$id] = $e;
            }
        }

        return $first;
    }

    /**
     * Cases (a), (b) and (c) of the class comment for one truncated meeting at or above the earliest new ID.
     * Null when it is not new.
     *
     * @param ChangeRecord[]     $records The meeting's surviving (window) records.
     * @param array<string, int> $watermark
     *
     * @return array{first_publish: int, via_truncation: bool}|null
     */
    private static function datedByPublish(array $records, int $id, array $watermark, int $windowStart, int $dormancyMonths): ?array
    {
        $own = array_values(array_filter($records, static fn (ChangeRecord $r): bool => $r->meetingId() === $id));
        usort($own, static fn (ChangeRecord $a, ChangeRecord $b): int => $a->changeId() <=> $b->changeId());
        if ($own === []) {
            return null;
        }

        foreach (ChangeLog::candidateEvents($own, PHP_INT_MIN) as $publish) {
            // (a) The earliest surviving publish record. The cap is 0 here: the meeting already qualifies by ID,
            // so only whether the history before it shows a publish matters.
            if (!RepublishCheck::evaluate($own, $publish, $dormancyMonths, 0)->publishedBefore()) {
                return $publish->dateInt() >= $windowStart
                    ? ['first_publish' => $publish->dateInt(), 'via_truncation' => false]
                    : null;
            }
            break;   // a republish: it was published before, so (b)
        }

        // (c) Never shown published: not new.
        $shown = array_filter($own, static fn (ChangeRecord $r): bool => $r->showsPublished());
        if ($shown === []) {
            return null;
        }

        // (b) Published before its oldest surviving record: the estimate.
        $candidates = [$own[0]->dateInt()];
        $day = Watermark::firstDayReaching($watermark, $id);
        if ($day !== null) {
            $candidates[] = Window::dayStart($day);
        }

        return ['first_publish' => max($windowStart, min($candidates)), 'via_truncation' => true];
    }
}
