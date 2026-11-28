<?php

namespace NewMeetings\Core;

/**
 * Algorithm step 2 (spec §What counts as new): is a publish event a first publish, or a republish?
 *
 * Every 0 to 1 event, and every created-published event whose meeting ID is below the earliest new ID (a
 * restore keeps its old ID, spec §Restores), needs its own history lookup:
 * GetChanges&meeting_id=<id>&start_date=<publish date - dormancy period>. Records at or after the publish
 * record are ignored by change_id, never by date_int. If any remaining record inside the dormancy period
 * shows the meeting published, the event is a republish and is discarded (the event, not the meeting).
 * A truncated history that shows no publish passes only for a meeting ID at or above the earliest new ID.
 */
class RepublishCheck
{
    /**
     * Whether $e needs a history lookup. A created-published event at or above the earliest new ID is a
     * brand-new meeting, so it passes without one.
     */
    public static function needsLookup(CandidateEvent $e, int $earliestNewId): bool
    {
        if (!$e->isCreated()) {
            return true;
        }

        return $e->meetingId() < $earliestNewId;
    }

    /**
     * GetChanges parameters for the lookup of $e.
     *
     * @return array{meeting_id: int, start_date: string}
     */
    public static function lookupParams(CandidateEvent $e, int $dormancyMonths): array
    {
        return [
            'meeting_id' => $e->meetingId(),
            'start_date' => Window::dormancyStartDate($e->dateInt(), $dormancyMonths),
        ];
    }

    /**
     * Judge $e against its meeting's history (the lookup response, parsed).
     *
     * "Before the event" is change_id < the event's change_id. "Inside the dormancy period" is
     * date_int >= Window::dormancyStart(event date, months), to the second: the lookup's start_date is a
     * whole UTC day, so its response can hold records from up to a day before the period, and those are
     * ignored here. Records of other meetings are ignored too.
     *
     * The history is truncated (Truncation::isTruncated) when the meeting's records in the response number
     * $cap or more with no creation record: then a publish before the surviving records may have been pruned.
     *
     * @param ChangeRecord[] $history
     */
    public static function evaluate(array $history, CandidateEvent $e, int $dormancyMonths, int $cap): HistoryVerdict
    {
        $from = Window::dormancyStart($e->dateInt(), $dormancyMonths);
        $publishedBefore = false;
        $own = [];
        foreach ($history as $r) {
            if ($r->meetingId() !== $e->meetingId()) {
                continue;
            }
            $own[] = $r;
            if ($r->changeId() < $e->changeId() && $r->dateInt() >= $from && $r->showsPublished()) {
                $publishedBefore = true;
            }
        }

        return new HistoryVerdict($publishedBefore, Truncation::isTruncated($own, $cap));
    }

    /**
     * Whether $e survives step 2 given its verdict: no publish before it, and, when the history is truncated
     * (so an earlier publish may have been pruned), a meeting ID at or above the earliest new ID.
     */
    public static function passes(HistoryVerdict $v, CandidateEvent $e, int $earliestNewId): bool
    {
        if ($v->publishedBefore()) {
            return false;
        }

        return !$v->truncated() || $e->meetingId() >= $earliestNewId;
    }
}
