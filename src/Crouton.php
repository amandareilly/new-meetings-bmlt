<?php

namespace NewMeetings;

use NewMeetings\Core\Url;

/**
 * Detection of crouton and reads of its saved options (docs/research/crouton.md). Crouton is optional.
 */
class Crouton
{
    public const OPTION = 'bmlt_tabs_options';

    /**
     * Whether crouton is active. The filter lets a site, or a test, override the detection.
     */
    public static function active(): bool
    {
        return (bool) apply_filters('new_meetings_crouton_active', class_exists('Crouton\Controller'));
    }

    /**
     * The crouton options this plugin needs: root_server (normalised the way crouton normalises it) and the
     * two details hrefs, all strings ('' when crouton has none).
     *
     * @return array{root_server: string, meeting_details_href: string, virtual_meeting_details_href: string}
     */
    public static function options(): array
    {
        $saved = get_option(self::OPTION, []);
        $saved = is_array($saved) ? $saved : [];
        $text = static fn (string $key): string => is_scalar($saved[$key] ?? null) ? trim((string) $saved[$key]) : '';

        return [
            'root_server' => Url::normaliseRoot($text('root_server')),
            'meeting_details_href' => $text('meeting_details_href'),
            'virtual_meeting_details_href' => $text('virtual_meeting_details_href'),
        ];
    }
}
