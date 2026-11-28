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
 */
class CompactList
{
    /**
     * @param NewMeeting[]         $meetings
     * @param array<string, mixed> $ctx
     */
    public function render(array $meetings, array $ctx): string
    {
        $template = (string) ($ctx['template'] ?? '');
        $renderer = new Template();

        $html = '<ul class="new-meetings-list">';
        foreach ($meetings as $meeting) {
            $tokens = $this->tokens($meeting, $ctx);
            if ($template !== '') {
                $html .= '<li class="new-meetings-item">' . $renderer->render($template, $tokens, $meeting->row()) . '</li>';
                continue;
            }
            $html .= $this->item([
                'name' => $tokens['meeting_name'],
                'url' => $tokens['details_url'],
                'weekday' => $tokens['weekday'],
                'time' => $tokens['start_time'],
                'place' => $tokens['place'],
                'area' => $tokens['area'],
                'since' => $tokens['new_since_text'],
            ]);
        }

        return $html . '</ul>';
    }

    /**
     * The computed values of one meeting, as plain text (nothing is escaped here), usable as template fields:
     *
     *  weekday         the weekday name (weekday_tinyint 1 = Sunday), in the site language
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
            'weekday' => $this->weekday($row['weekday_tinyint'] ?? 0),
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
     * @param array<string, string> $item
     */
    private function item(array $item): string
    {
        ob_start();
        include dirname(__DIR__, 2) . '/templates/compact-item.php';

        return (string) ob_get_clean();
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
