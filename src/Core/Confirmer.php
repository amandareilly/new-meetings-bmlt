<?php

namespace NewMeetings\Core;

/**
 * Algorithm steps 3 and 5: keep the candidates that GetSearchResults&meeting_ids[]=... returned (so they
 * are still published and not deleted) and whose current service_body_bigint is an allowed body, then sort
 * by first-publish date, newest first, with the higher ID first on a tie.
 *
 * Display fields come from the search row, never from a change snapshot (where contact fields come back
 * as ******** and formats are keys).
 */
class Confirmer
{
    /**
     * @param array<int, mixed>  $rows           GetSearchResults rows for the candidate IDs.
     * @param array<int, int>    $allowedBodyIds ServiceBodyTree::expand() of the configured bodies.
     * @param array<int, int>    $firstPublish   Meeting ID => first-publish Unix time.
     * @param array<int, int>    $viaTruncation  IDs whose date is a truncated-history estimate.
     *
     * @return NewMeeting[]
     */
    public static function confirm(array $rows, array $allowedBodyIds, array $firstPublish, array $viaTruncation = []): array
    {
        $allowed = array_flip(array_map('intval', $allowedBodyIds));
        $estimated = array_flip(array_map('intval', $viaTruncation));

        $kept = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = self::int($row['id_bigint'] ?? null);
            $body = self::int($row['service_body_bigint'] ?? null);
            if ($id === 0 || isset($kept[$id]) || !isset($firstPublish[$id]) || !isset($allowed[$body])) {
                continue;
            }
            $kept[$id] = new NewMeeting($id, (int) $firstPublish[$id], $row, isset($estimated[$id]));
        }

        $list = array_values($kept);
        usort($list, static function (NewMeeting $a, NewMeeting $b): int {
            return [$b->firstPublishTs(), $b->id()] <=> [$a->firstPublishTs(), $a->id()];
        });

        return $list;
    }

    /**
     * @param mixed $value
     */
    private static function int($value): int
    {
        if (is_int($value)) {
            return max(0, $value);
        }
        if (is_string($value) && ctype_digit($value)) {
            return (int) $value;
        }

        return 0;
    }
}
