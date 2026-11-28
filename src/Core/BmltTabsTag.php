<?php

namespace NewMeetings\Core;

/**
 * The [bmlt_tabs ...] text that the crouton page swaps into the content crouton scans (spec §New meetings
 * page, plan §2.5, Delta C4). Pure: no WordPress calls.
 *
 * Crouton reads the shortcode attributes with shortcode_parse_atts() (crouton:public/TablePublic.php:183), so
 * every value here is written in double quotes with [, ] and " removed: a ] ends the shortcode and a " ends
 * the value. The meeting IDs are written meeting_ids%5B%5D=, which crouton turns back into meeting_ids[]=
 * (crouton:includes/TableOptions.php:102).
 */
class BmltTabsTag
{
    public const TAG = 'bmlt_tabs';

    /** Attributes this class writes itself, so a passthrough value can't replace or duplicate them. */
    public const OWN = ['root_server', 'custom_query', 'service_body', 'service_body_parent'];

    /**
     * The custom_query attribute value: "&meeting_ids%5B%5D=21480&meeting_ids%5B%5D=21479".
     *
     * Never empty (Delta C4): a blank attribute makes crouton fall back to its saved site-wide custom_query
     * (TableOptions.php:103), and "" in crouton's JS is a whole-server query (crouton-core.js:229-231).
     *
     * @param int[] $ids
     *
     * @throws \InvalidArgumentException when $ids holds no positive ID
     */
    public static function customQuery(array $ids): string
    {
        return self::idQuery($ids, 'meeting_ids%5B%5D');
    }

    /**
     * The same query as crouton holds it after decoding (TableOptions.php:102): "&meeting_ids[]=21480&...".
     * This is the value crouton_configuration gets, and what crouton's own details view builds
     * (TablePublic.php:357).
     *
     * @param int[] $ids
     *
     * @throws \InvalidArgumentException when $ids holds no positive ID
     */
    public static function configQuery(array $ids): string
    {
        return self::idQuery($ids, 'meeting_ids[]');
    }

    /**
     * The tag for a non-empty list: [bmlt_tabs root_server="..." custom_query="&meeting_ids%5B%5D=..." ...].
     *
     * @param int[]                 $ids      The new meetings, in list order.
     * @param array<string, string> $pass     Passthrough attributes (Atts::passthrough()).
     * @param bool                  $withRoot Write root_server (when it differs from crouton's saved root).
     *
     * @throws \InvalidArgumentException when $ids holds no positive ID
     */
    public static function forList(string $root, array $ids, array $pass, bool $withRoot): string
    {
        $own = $withRoot ? ['root_server' => $root] : [];
        $own['custom_query'] = self::customQuery($ids);

        return self::tag($own, $pass);
    }

    /**
     * The regular crouton finder for the configured bodies, for the empty state:
     * [bmlt_tabs service_body_parent="12,34" ...]. Never service_body="...", which leaves out child
     * bodies under crouton's defaults; service_body_parent forces recursion (TablePublic.php:440-442).
     *
     * @param int[]                 $services
     * @param array<string, string> $pass
     *
     * @throws \InvalidArgumentException when $services holds no positive ID
     */
    public static function forFinder(string $root, array $services, array $pass, bool $withRoot): string
    {
        $ids = self::positiveIds($services);
        if ($ids === []) {
            throw new \InvalidArgumentException('the finder needs at least one service body');
        }
        $own = $withRoot ? ['root_server' => $root] : [];
        $own['service_body_parent'] = implode(',', $ids);

        return self::tag($own, $pass);
    }

    /**
     * Crouton's own finder, from its saved service bodies: no service_body_parent, so crouton falls back to
     * its settings (TablePublic.php:418-437). For an empty state where no configured body is on the server:
     * never an empty or unknown parent.
     *
     * @param array<string, string> $pass
     */
    public static function forSavedFinder(array $pass): string
    {
        return self::tag([], $pass);
    }

    /**
     * The tag for the ?meeting-id= details view. Crouton rewrites the first scanned tag to bmlt_handlebar and
     * drops its attributes there (TablePublic.php:177-179), so attributes would be ignored.
     */
    public static function forDetails(): string
    {
        return '[' . self::TAG . ']';
    }

    /**
     * A passthrough value as it can be written inside double quotes: [, ] and " removed, control characters
     * and runs of whitespace turned into one space, trimmed.
     */
    public static function cleanValue(string $value): string
    {
        $value = str_replace(['[', ']', '"'], '', $value);
        $value = preg_replace('/[\x00-\x1F\x7F]+|\s+/u', ' ', $value) ?? '';

        return trim($value);
    }

    /**
     * @param array<string, string> $own
     * @param array<string, mixed>  $pass
     */
    private static function tag(array $own, array $pass): string
    {
        $parts = [];
        foreach ($own as $name => $value) {
            $parts[] = $name . '="' . self::cleanValue($value) . '"';
        }
        foreach ($pass as $name => $value) {
            if (!is_string($name) || preg_match('/^[a-z_]+$/', $name) !== 1 || in_array($name, self::OWN, true)) {
                continue;
            }
            if (!is_scalar($value)) {
                continue;
            }
            $parts[] = $name . '="' . self::cleanValue((string) $value) . '"';
        }

        return '[' . self::TAG . ($parts === [] ? '' : ' ' . implode(' ', $parts)) . ']';
    }

    /**
     * @param int[] $ids
     */
    private static function idQuery(array $ids, string $key): string
    {
        $ids = self::positiveIds($ids);
        if ($ids === []) {
            throw new \InvalidArgumentException('custom_query needs at least one meeting ID (an empty one lists every meeting)');
        }

        return implode('', array_map(static fn (int $id): string => '&' . $key . '=' . $id, $ids));
    }

    /**
     * Positive integers (ints, or digit strings of up to 18 digits), unique, in order.
     *
     * @param array<int|string, mixed> $ids
     *
     * @return int[]
     */
    private static function positiveIds(array $ids): array
    {
        $out = [];
        foreach ($ids as $id) {
            if (is_string($id) && ctype_digit($id) && strlen($id) <= 18) {
                $id = (int) $id;
            }
            if (is_int($id) && $id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }
}
