<?php

namespace NewMeetings\Core;

/**
 * The ID watermark (spec §Change-log cap): one entry per UTC day, the highest meeting ID seen that day,
 * never decreasing from one day to the next. Pure functions over array<string Y-m-d, int id>.
 *
 * BMLT assigns meeting IDs in increasing order and a restore keeps its old ID, so a meeting whose ID is
 * above the highest ID that existed on D - 1 was created inside a window starting on D. The earliest new
 * ID for that window is the D - 1 entry plus 1.
 */
class Watermark
{
    /** Retention beyond the longest window: D - 1 is one day before the window start, plus a week. */
    public const KEEP_EXTRA_DAYS = 1 + 7;

    /**
     * Largest meeting ID accepted: 18 digits. Anything longer is bad data, and an ID near PHP_INT_MAX would
     * overflow to a float at "+ 1" (earliestNewId) and poison every later window.
     */
    public const MAX_ID = 999999999999999999;

    /**
     * The earliest new ID for a window whose D - 1 is $boundaryDay: that day's entry (in the normalised
     * view) plus 1, or null when there is no entry for that day (the refresh then bootstraps one). Entries
     * are always at least 1 (normalise() drops 0), so this never answers 1 for "nothing seen".
     *
     * @param array<string, int> $entries
     */
    public static function earliestNewId(array $entries, string $boundaryDay): ?int
    {
        $view = self::normalise($entries);

        return isset($view[$boundaryDay]) ? $view[$boundaryDay] + 1 : null;
    }

    /**
     * The first day (oldest first, normalised view) whose entry is at or above $id, or null when none is.
     *
     * @param array<string, int> $entries
     */
    public static function firstDayReaching(array $entries, int $id): ?string
    {
        foreach (self::normalise($entries) as $day => $max) {
            if ($max >= $id) {
                return $day;
            }
        }

        return null;
    }

    /**
     * The highest meeting ID among change records, ignoring records after $untilTs when given (the bootstrap
     * passes D - 1 23:59:59, so a response that runs past its end_date cannot raise the boundary).
     *
     * Null when no record counts (an empty bootstrap on a quiet server): there is then no boundary, and the
     * caller must not store an entry or treat any ID as new by the ID rule. IDs above MAX_ID are ignored.
     *
     * @param ChangeRecord[] $records
     */
    public static function maxIdInRecords(array $records, ?int $untilTs = null): ?int
    {
        $max = null;
        foreach ($records as $r) {
            $id = self::id($r->meetingId());
            if ($id !== null && ($untilTs === null || $r->dateInt() <= $untilTs)) {
                $max = max($max ?? 0, $id);
            }
        }

        return $max;
    }

    /**
     * The highest id_bigint among GetSearchResults rows (the advanced_published=0 ID-only call, which
     * includes unpublished meetings). Only positive IDs of up to 18 digits count. 0 when none does.
     *
     * @param array<int, mixed> $rows
     */
    public static function maxIdInSearch(array $rows): int
    {
        $max = 0;
        foreach ($rows as $row) {
            $id = self::id(is_array($row) ? ($row['id_bigint'] ?? null) : null);
            if ($id !== null) {
                $max = max($max, $id);
            }
        }

        return $max;
    }

    /**
     * Sorted by day, invalid keys and values dropped (an ID must be 1 to MAX_ID: an int, or a string of up
     * to 18 digits), and each entry raised to at least the entry before it, so the view never decreases.
     *
     * @param array<mixed> $entries
     *
     * @return array<string, int>
     */
    public static function normalise(array $entries): array
    {
        $clean = [];
        foreach ($entries as $day => $value) {
            $id = self::id($value);
            if (!is_string($day) || !self::isDay($day) || $id === null) {
                continue;
            }
            $clean[$day] = $id;
        }
        ksort($clean, SORT_STRING);

        $running = 0;
        foreach ($clean as $day => $id) {
            $running = max($running, $id);
            $clean[$day] = $running;
        }

        return $clean;
    }

    /**
     * Per day, the higher of the two entries; then normalised. Commutative, so concurrent refreshes can
     * merge their observations in either order.
     *
     * @param array<string, int> $a
     * @param array<string, int> $b
     *
     * @return array<string, int>
     */
    public static function merge(array $a, array $b): array
    {
        $out = self::normalise($a);
        foreach (self::normalise($b) as $day => $id) {
            $out[$day] = max($out[$day] ?? 0, $id);
        }

        return self::normalise($out);
    }

    /**
     * Normalise, then drop entries older than $today - $keepDays (an entry for exactly that day is kept).
     * Normalising first keeps the never-decreasing view intact for the days that remain.
     *
     * @param array<string, int> $entries
     *
     * @return array<string, int>
     */
    public static function prune(array $entries, string $today, int $keepDays): array
    {
        $oldest = Window::addDays($today, -max(0, $keepDays));

        return array_filter(
            self::normalise($entries),
            static fn (string $day): bool => strcmp($day, $oldest) >= 0,
            ARRAY_FILTER_USE_KEY
        );
    }

    /**
     * Days of entries to keep for the longest window any shortcode has used: that window's D - 1, plus a week.
     */
    public static function keepDays(int $maxDays): int
    {
        return max(1, $maxDays) + self::KEEP_EXTRA_DAYS;
    }

    /**
     * A meeting ID from 1 to MAX_ID, from an int or a string of 1 to 18 digits; else null.
     *
     * @param mixed $value
     */
    private static function id($value): ?int
    {
        if (is_string($value) && preg_match('/^[0-9]{1,18}$/', $value) === 1) {
            $value = (int) $value;
        }
        if (!is_int($value) || $value < 1 || $value > self::MAX_ID) {
            return null;
        }

        return $value;
    }

    private static function isDay(string $day): bool
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $day) !== 1) {
            return false;
        }
        [$y, $m, $d] = array_map('intval', explode('-', $day));

        return checkdate($m, $d, $y);
    }
}
