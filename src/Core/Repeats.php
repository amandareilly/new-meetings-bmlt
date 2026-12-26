<?php

namespace NewMeetings\Core;

/**
 * Combines one meeting that was entered once per day (a daily meeting, seven times) into one list item.
 *
 * Meetings are combined when a member would read them as the same meeting: the same service body, name, start
 * time, length, venue type, place, online link and phone number, first published within a week of each other.
 * Only the weekday differs; two entries on the same day stay two items. Small typing differences (capital
 * letters, spaces) don't matter. Formats, comments and location notes may differ from day to day: the popup
 * shows a note with its day when not every day has it.
 *
 * A meeting with no place, link or phone number is never combined: nothing shows that it is the same one.
 */
class Repeats
{
    /** The longest time between the first and the last of a group: the days were entered as one job. */
    public const MAX_GAP = 604800;

    /**
     * @param NewMeeting[] $meetings Newest first.
     *
     * @return NewMeeting[] In the same order: each group at the place of its newest meeting.
     */
    public static function combine(array $meetings): array
    {
        $groups = [];
        $open = [];
        $days = [];
        foreach ($meetings as $meeting) {
            $key = self::key($meeting->row());
            $at = $key === '' ? null : ($open[$key] ?? null);
            $day = (int) ($meeting->row()['weekday_tinyint'] ?? 0);
            $near = $at !== null && abs($groups[$at][0]->firstPublishTs() - $meeting->firstPublishTs()) <= self::MAX_GAP;
            if ($near && !isset($days[$at][$day])) {
                $groups[$at][] = $meeting;
                $days[$at][$day] = true;
                continue;
            }
            $groups[] = [$meeting];
            $days[count($groups) - 1] = [$day => true];
            if ($key !== '' && !$near) {
                $open[$key] = count($groups) - 1;
            }
        }

        return array_map(static fn (array $g): NewMeeting => count($g) > 1 ? $g[0]->withMembers($g) : $g[0], $groups);
    }

    /**
     * What must be the same, or '' for a meeting that is never combined.
     *
     * @param array<string, mixed> $row
     */
    private static function key(array $row): string
    {
        $t = static function (string $field, string $space = ' ') use ($row): string {
            $v = is_scalar($row[$field] ?? null) ? (string) $row[$field] : '';

            return strtolower(trim((string) preg_replace('/\s+/', $space, $v)));
        };
        $street = $t('location_street');
        $where = $street !== '' ? $street : $t('location_text');
        $link = $t('virtual_meeting_link', '');
        $phone = (string) preg_replace('/\D+/', '', $t('phone_meeting_number'));
        $day = (int) $t('weekday_tinyint');
        if ($t('meeting_name') === '' || $where . $link . $phone === '' || $day < 1 || $day > 7) {
            return '';
        }

        return implode("\n", [
            $t('service_body_bigint'), $t('meeting_name'), substr($t('start_time'), 0, 5), substr($t('duration_time'), 0, 5),
            $t('venue_type'), $where, $t('location_municipality'), $link, $phone,
        ]);
    }
}
