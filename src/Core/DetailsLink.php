<?php

namespace NewMeetings\Core;

/**
 * The link from a listed meeting to its details page (spec §Compact layout, Deltas C1 to C3).
 *
 * Crouton shows a meeting's details on any page carrying its shortcode when the URL has ?meeting-id=<id>
 * (crouton-core.js:683-688, 777-788). So the link is crouton's meeting_details_href, or its
 * virtual_meeting_details_href for a virtual meeting, plus meeting-id; when both are blank it is the
 * New meetings page; without crouton there is no link.
 *
 *  - Virtual means venue_type 2 only. A hybrid meeting (3) uses the normal href. A blank virtual href falls
 *    back to the normal one, as crouton does.
 *  - The separator comes from the href actually used: "&" when it already has a query string, else "?"
 *    (crouton takes it from the normal href even when it uses the virtual one; that is its quirk).
 *  - &root_server=<root> is added when the server this list reads differs from crouton's saved one, once both
 *    are normalised (crouton normalises its saved value but not a shortcode's, Delta C1). Crouton's details
 *    view drops the page shortcode's attributes, so the link has to carry it (Delta C2).
 *
 * Pure: the result is not escaped; the renderer applies esc_url.
 */
class DetailsLink
{
    public const VENUE_VIRTUAL = 2;

    /**
     * @param array<string, mixed> $row           The GetSearchResults row.
     * @param array<string, mixed> $croutonOpts   Crouton's options: root_server, meeting_details_href, virtual_meeting_details_href.
     * @param string|null          $pageUrl       The New meetings page, or null when none is set.
     * @param string               $effectiveRoot The root server this list reads.
     * @param bool                 $croutonActive Whether crouton is active.
     */
    public static function build(array $row, array $croutonOpts, ?string $pageUrl, string $effectiveRoot, bool $croutonActive): ?string
    {
        $id = (int) ($row['id_bigint'] ?? 0);
        if (!$croutonActive || $id < 1) {
            return null;
        }

        $base = '';
        if ((int) ($row['venue_type'] ?? 0) === self::VENUE_VIRTUAL) {
            $base = trim(self::string($croutonOpts['virtual_meeting_details_href'] ?? ''));
        }
        if ($base === '') {
            $base = trim(self::string($croutonOpts['meeting_details_href'] ?? ''));
        }
        if ($base === '') {
            $base = trim($pageUrl ?? '');
        }
        if ($base === '') {
            return null;
        }

        $query = 'meeting-id=' . $id;
        $effective = Url::normaliseRoot(trim($effectiveRoot));
        $saved = Url::normaliseRoot(trim(self::string($croutonOpts['root_server'] ?? '')));
        if ($effective !== '' && $effective !== $saved) {
            $query .= '&root_server=' . rawurlencode($effective);
        }

        // A fragment stays at the end of the URL; the separator is chosen from what comes before it.
        $fragment = '';
        $hash = strpos($base, '#');
        if ($hash !== false) {
            $fragment = substr($base, $hash);
            $base = substr($base, 0, $hash);
        }
        $separator = strpos($base, '?') !== false ? '&' : '?';
        if (substr($base, -1) === '?' || substr($base, -1) === '&') {
            $separator = '';
        }

        return $base . $separator . $query . $fragment;
    }

    /**
     * @param mixed $value
     */
    private static function string($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
