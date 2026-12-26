<?php

namespace NewMeetings\Render;

use NewMeetings\Core\DetailsLink;
use NewMeetings\Core\NewMeeting;

/**
 * The compact list: the built-in item (templates/compact-item.php) or the custom template per meeting.
 *
 * Context keys (all optional):
 *  show_area       bool    print the area name (Atts::showArea())
 *  badge           string  the badge text: "{badge} since Oct 14"
 *  time_format     string  PHP date format of the start time (the site's time_format)
 *  template        string  the custom compact template; '' = built-in item
 *  crouton_active  bool    details links need crouton
 *  crouton         array   Crouton::options()
 *  page_url        string  the New meetings page, for blank hrefs
 *  root            string  the root server this list reads
 *  popup           bool    clicking a meeting opens the details popup (js/new-meetings-popup.js)
 */
class CompactList
{
    /** The class of the JSON block the popup script reads, one per list. */
    public const POPUP_DATA_CLASS = 'new-meetings-popup-data';

    /**
     * @param NewMeeting[]         $meetings
     * @param array<string, mixed> $ctx
     */
    public function render(array $meetings, array $ctx): string
    {
        $template = (string) ($ctx['template'] ?? '');
        $popup = !empty($ctx['popup']);
        $renderer = new Template();
        $data = [];

        $html = '<ul class="new-meetings-list">';
        foreach ($meetings as $meeting) {
            $tokens = $this->tokens($meeting, $ctx);
            if ($popup) {
                $data[(string) $meeting->id()] = $this->popupData($meeting, $tokens, $ctx);
            }
            if ($template !== '') {
                $html .= '<li class="new-meetings-item">' . $renderer->render($template, $tokens, $meeting->row()) . '</li>';
                continue;
            }
            $html .= $this->item([
                'id' => (string) $meeting->id(),
                'popup' => $popup,
                'name' => $tokens['meeting_name'],
                'url' => $tokens['details_url'],
                'weekday' => $tokens['weekday'],
                'time' => $tokens['start_time'],
                'place' => $tokens['place'],
                'area' => $tokens['area'],
                'since' => $tokens['new_since_text'],
            ]);
        }
        $html .= '</ul>';

        if ($popup && $data !== []) {
            $html .= self::jsonBlock($data);
        }

        return $html;
    }

    /**
     * The details the popup shows for one meeting, as plain text (the script only ever sets textContent, and
     * checks every URL again). Empty values are left out.
     *
     *  name, when ("Saturday 6:30 pm – 7:30 pm"), since ("New since Nov 14"), area,
     *  place (location_text), address (street, then "City, ST 12345"), info (location_info),
     *  directions (a map link from the coordinates, in-person and hybrid only),
     *  virtual (http(s) link), virtual_info, phone, comments, details (the details page link).
     *
     * @param array<string, string> $tokens tokens() of the same meeting.
     * @param array<string, mixed>  $ctx
     *
     * @return array<string, string|string[]>
     */
    public function popupData(NewMeeting $meeting, array $tokens, array $ctx): array
    {
        $row = $meeting->row();
        // Runs of spaces in BMLT fields (seen in location_municipality) collapse to one; line breaks stay.
        $t = static fn (string $key): string => trim((string) preg_replace('/[^\S\n]+/u', ' ', self::text($row[$key] ?? '')));

        $end = $this->endTime($row['start_time'] ?? '', $row['duration_time'] ?? '', (string) ($ctx['time_format'] ?? 'g:i a'));
        $time = $tokens['start_time'] !== '' && $end !== ''
            /* translators: 1: start time, 2: end time, for example "6:30 pm" and "7:30 pm" */
            ? sprintf(__('%1$s – %2$s', 'new-meetings-bmlt'), $tokens['start_time'], $end)
            : $tokens['start_time'];

        $virtualOnly = (int) ($row['venue_type'] ?? 0) === DetailsLink::VENUE_VIRTUAL;
        $address = [];
        if (!$virtualOnly) {
            $street = $t('location_street');
            if ($street !== '') {
                $address[] = $street;
            }
            $cityLine = trim(implode(', ', array_filter([$t('location_municipality'), trim($t('location_province') . ' ' . $t('location_postal_code_1'))])));
            if ($cityLine !== '') {
                $address[] = $cityLine;
            }
        }

        $data = [
            'name' => $tokens['meeting_name'],
            'when' => trim($tokens['weekday'] . ' ' . $time),
            'since' => $tokens['new_since_text'],
            'area' => self::text($row['service_body_name'] ?? ''),
            'place' => $virtualOnly ? '' : $t('location_text'),
            'address' => $address,
            'info' => $virtualOnly ? '' : $this->note($meeting, 'location_info'),
            'directions' => $virtualOnly ? '' : self::directions($row['latitude'] ?? '', $row['longitude'] ?? ''),
            'virtual' => self::httpUrl($t('virtual_meeting_link')),
            'virtual_info' => $t('virtual_meeting_additional_info'),
            'phone' => $t('phone_meeting_number'),
            'comments' => $this->note($meeting, 'comments'),
            'details' => $tokens['details_url'],
        ];

        return array_filter($data, static fn ($v): bool => $v !== '' && $v !== []);
    }

    /**
     * The popup data as a JSON block. JSON_HEX_TAG and friends turn <, >, & and quotes into \u escapes, so no
     * value can end the script element.
     *
     * @param array<string, array<string, string|string[]>> $data
     */
    private static function jsonBlock(array $data): string
    {
        $json = wp_json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE);

        return is_string($json)
            ? '<script type="application/json" class="' . self::POPUP_DATA_CLASS . '">' . $json . '</script>'
            : '';
    }

    /**
     * A directions link for real coordinates, or ''.
     *
     * @param mixed $lat
     * @param mixed $lng
     */
    private static function directions($lat, $lng): string
    {
        $lat = trim(self::text($lat));
        $lng = trim(self::text($lng));
        if (!is_numeric($lat) || !is_numeric($lng) || ((float) $lat === 0.0 && (float) $lng === 0.0)) {
            return '';
        }
        if (abs((float) $lat) > 90 || abs((float) $lng) > 180) {
            return '';
        }

        return 'https://www.google.com/maps/dir/?api=1&destination=' . rawurlencode($lat . ',' . $lng);
    }

    /**
     * An http(s) URL with a host, or ''.
     */
    private static function httpUrl(string $url): string
    {
        if (preg_match('#^https?://[^\s/?\#]+#i', $url) !== 1) {
            return '';
        }

        return esc_url_raw($url, ['http', 'https']);
    }

    /**
     * The end time (start + duration) in the site's time format, or '' when either is missing.
     *
     * @param mixed $start
     * @param mixed $duration
     */
    private function endTime($start, $duration, string $format): string
    {
        if (
            preg_match('/^(\d{1,2}):(\d{2})/', trim(self::text($start)), $s) !== 1
            || preg_match('/^(\d{1,2}):(\d{2})/', trim(self::text($duration)), $d) !== 1
        ) {
            return '';
        }
        $minutes = (int) $d[1] * 60 + (int) $d[2];
        if ($minutes <= 0) {
            return '';
        }
        $seconds = (((int) $s[1] * 60 + (int) $s[2] + $minutes) % 1440) * 60;

        return (string) date_i18n($format, $seconds, true);
    }

    /**
     * The computed values of one meeting, as plain text (nothing is escaped here), usable as template fields:
     *
     *  weekday         the weekday name (weekday_tinyint 1 = Sunday), in the site language; for a combined
     *                  meeting "Daily", "Monday to Friday" or "Monday, Wednesday"
     *  start_time      the start time in the site's time format; the time is not converted
     *  new_since       the first-publish date, "Oct 14", in the site time zone
     *  new_since_text  "New since Oct 14" (the badge text before "since")
     *  badge_text      the badge text
     *  place           the municipality, or "Virtual" for venue_type 2
     *  area            the service body name when show_area is on, else ''
     *  details_url     the details link, or ''
     *
     * Every other field of the BMLT row (meeting_name, location_municipality, ...) is available as it is.
     *
     * @param array<string, mixed> $ctx
     *
     * @return array<string, string>
     */
    public function tokens(NewMeeting $meeting, array $ctx): array
    {
        $row = $meeting->row();
        $badge = (string) ($ctx['badge'] ?? '');
        $since = wp_date('M j', $meeting->firstPublishTs());

        $virtual = (int) ($row['venue_type'] ?? 0) === DetailsLink::VENUE_VIRTUAL;
        $place = $virtual ? __('Virtual', 'new-meetings-bmlt') : trim(self::text($row['location_municipality'] ?? ''));

        $link = DetailsLink::build(
            array_merge($row, ['id_bigint' => $meeting->id()]),
            (array) ($ctx['crouton'] ?? []),
            isset($ctx['page_url']) && $ctx['page_url'] !== '' ? (string) $ctx['page_url'] : null,
            (string) ($ctx['root'] ?? ''),
            !empty($ctx['crouton_active'])
        );

        return [
            'weekday' => $this->days($meeting),
            'start_time' => $this->startTime($row['start_time'] ?? '', (string) ($ctx['time_format'] ?? 'g:i a')),
            'new_since' => (string) $since,
            /* translators: 1: the badge text, for example "New"; 2: a date, for example "Oct 14" */
            'new_since_text' => sprintf(__('%1$s since %2$s', 'new-meetings-bmlt'), $badge, (string) $since),
            'badge_text' => $badge,
            'place' => $place,
            'area' => !empty($ctx['show_area']) ? self::text($row['service_body_name'] ?? '') : '',
            'details_url' => $link ?? '',
            'meeting_name' => self::text($row['meeting_name'] ?? ''),
        ];
    }

    /**
     * @param array<string, mixed> $item
     */
    private function item(array $item): string
    {
        ob_start();
        include dirname(__DIR__, 2) . '/templates/compact-item.php';

        return (string) ob_get_clean();
    }

    /**
     * The days of a meeting, from the site's first day of the week: "Daily", a run of three or more days as
     * "Monday to Friday", else the names.
     */
    private function days(NewMeeting $meeting): string
    {
        $on = [];
        foreach ($meeting->members() as $m) {
            $on[(int) ($m->row()['weekday_tinyint'] ?? 0)] = true;
        }
        if (count($on) === 1) {
            return $this->weekday(array_key_first($on));
        }
        if (count($on) === 7) {
            return __('Daily', 'new-meetings-bmlt');
        }
        $first = (int) get_option('start_of_week', 0);
        $week = array_map(static fn (int $i): int => ($first + $i) % 7 + 1, range(0, 6));
        // A run can cross the end of the week (Friday to Monday): start where the day before has no meeting.
        foreach ($week as $i => $day) {
            $turned = array_merge(array_slice($week, $i), array_slice($week, 0, $i));
            if (count($on) > 2 && array_filter(array_slice($turned, 0, count($on)), static fn (int $d): bool => !isset($on[$d])) === []) {
                /* translators: 1: first day, 2: last day, for example "Monday" and "Friday" */
                return sprintf(__('%1$s to %2$s', 'new-meetings-bmlt'), $this->weekday($day), $this->weekday($turned[count($on) - 1]));
            }
        }

        return implode(', ', array_map([$this, 'weekday'], array_filter($week, static fn (int $d): bool => isset($on[$d]))));
    }

    /**
     * A note field of a meeting (runs of spaces collapse to one; line breaks stay). In a combined meeting whose
     * days don't all have the same note, each note is on its own line after its day: "Friday: speaker meeting".
     */
    private function note(NewMeeting $meeting, string $key): string
    {
        $notes = [];
        foreach ($meeting->members() as $m) {
            $row = $m->row();
            $notes[(int) ($row['weekday_tinyint'] ?? 0)] = trim((string) preg_replace('/[^\S\n]+/u', ' ', self::text($row[$key] ?? '')));
        }
        if (count(array_unique($notes)) === 1) {
            return (string) reset($notes);
        }
        ksort($notes);
        $lines = [];
        foreach (array_filter($notes, static fn (string $n): bool => $n !== '') as $day => $note) {
            /* translators: 1: weekday, 2: a note about the meeting on that day */
            $lines[] = sprintf(__('%1$s: %2$s', 'new-meetings-bmlt'), $this->weekday($day), $note);
        }

        return implode("\n", $lines);
    }

    /**
     * @param mixed $number BMLT weekday_tinyint: 1 = Sunday to 7 = Saturday.
     */
    private function weekday($number): string
    {
        global $wp_locale;
        $n = (int) $number;

        return $n >= 1 && $n <= 7 ? (string) $wp_locale->get_weekday($n - 1) : '';
    }

    /**
     * "18:00:00" as the site's time format. The wall-clock time is formatted as it is: no zone conversion.
     *
     * @param mixed $time
     */
    private function startTime($time, string $format): string
    {
        if (preg_match('/^(\d{1,2}):(\d{2})/', trim(self::text($time)), $m) !== 1) {
            return '';
        }
        $seconds = ((int) $m[1] % 24) * 3600 + (int) $m[2] * 60;

        return (string) date_i18n($format, $seconds, true);
    }

    /**
     * @param mixed $value
     */
    private static function text($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
