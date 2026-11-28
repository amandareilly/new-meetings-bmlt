<?php

namespace NewMeetings\Core;

/**
 * Root server URL helpers. Pure: no WordPress calls.
 */
class Url
{
    /**
     * Normalise a root server URL exactly as crouton does (includes/TableOptions.php:94,123):
     * strip a trailing "/<file>.php", then trailing slashes.
     *
     * Crouton normalises its saved option but not the shortcode attribute, so we do it for every root
     * before comparing, keying state or writing [bmlt_tabs root_server=...]. The regex is crouton's,
     * quirks included, so the results always match.
     */
    public static function normaliseRoot(string $url): string
    {
        $stripped = preg_replace('/^(.*)\/(.*php)$/', '$1', $url);

        // untrailingslashit() is rtrim($value, '/\\').
        return rtrim($stripped ?? $url, '/\\');
    }

    /**
     * True for an absolute http or https URL with a host and no whitespace.
     */
    public static function isHttpUrl(string $url): bool
    {
        if ($url === '' || preg_match('/\s/', $url) === 1) {
            return false;
        }

        $parts = parse_url($url);
        if ($parts === false || !isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            return false;
        }

        return in_array(strtolower($parts['scheme']), ['http', 'https'], true);
    }

    /**
     * Build the full Semantic API URL for one call:
     * {root}/client_interface/json/?switcher={switcher}&key=value&...
     *
     * Keys and values are percent-encoded, so "meeting_ids[]" becomes "meeting_ids%5B%5D". An array value
     * is sent once per element under a "[]" key (the suffix is added when the key lacks it). Booleans
     * become 1 or 0, and null values and empty arrays are dropped.
     *
     * @param array<string, mixed> $params
     */
    public static function api(string $root, string $switcher, array $params = []): string
    {
        $url = rtrim($root, '/') . '/client_interface/json/?switcher=' . rawurlencode($switcher);

        foreach ($params as $key => $value) {
            $key = (string) $key;
            if (is_array($value)) {
                $name = substr($key, -2) === '[]' ? $key : $key . '[]';
                foreach ($value as $item) {
                    $url .= self::pair($name, $item);
                }
                continue;
            }
            $url .= self::pair($key, $value);
        }

        return $url;
    }

    private static function pair(string $key, mixed $value): string
    {
        if ($value === null) {
            return '';
        }
        if (is_bool($value)) {
            $value = $value ? '1' : '0';
        }

        return '&' . rawurlencode($key) . '=' . rawurlencode((string) $value);
    }
}
