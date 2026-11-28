<?php

namespace NewMeetings\Render;

/**
 * The custom compact template: HTML with {{field}} placeholders, rendered server-side (spec §Custom templates).
 *
 * Escape first, then substitute, in one pass over the template, so a value is never read as markup or as another
 * placeholder:
 *
 *  - a placeholder inside an href or src attribute: the whole attribute value is built from the raw values and
 *    passed through esc_url (a javascript: URL becomes empty);
 *  - a field named *_link or *_url elsewhere: esc_url;
 *  - every other placeholder: esc_html (quotes included, so it is safe inside any other attribute too);
 *  - an unknown placeholder is empty.
 *
 * The result then goes through wp_kses_post: kses on the template alone is not enough (<a href="{{comments}}">
 * survives it), and esc_html leaves a javascript: URL intact, hence both steps.
 */
class Template
{
    private const PATTERN = '/(?<attr>\b(?:href|src)\s*=\s*)(?:"(?<dq>[^"]*)"|\'(?<sq>[^\']*)\'|(?<uq>[^\s"\'<>`]+))|\{\{\s*(?<tok>[A-Za-z0-9_]+)\s*\}\}/i';
    private const TOKEN = '/\{\{\s*([A-Za-z0-9_]+)\s*\}\}/';

    /**
     * @param string               $tpl    The template.
     * @param array<string, mixed> $tokens Computed values (weekday, start_time, new_since, ...); they win over the row.
     * @param array<string, mixed> $row    The meeting's GetSearchResults row: any field key is a placeholder.
     */
    public function render(string $tpl, array $tokens, array $row): string
    {
        $values = [];
        foreach (array_merge($row, $tokens) as $key => $value) {
            if (is_scalar($value) || $value === null) {
                $values[strtolower((string) $key)] = (string) $value;
            }
        }

        $out = preg_replace_callback(
            self::PATTERN,
            function (array $m) use ($values): string {
                if ($m['attr'] !== null) {
                    $inner = $m['dq'] ?? $m['sq'] ?? $m['uq'] ?? '';
                    if (preg_match(self::TOKEN, $inner) !== 1) {
                        return $m[0];   // the author's own value: wp_kses_post still checks its protocol
                    }
                    $raw = (string) preg_replace_callback(
                        self::TOKEN,
                        static fn (array $t): string => $values[strtolower($t[1])] ?? '',
                        $inner
                    );

                    return $m['attr'] . '"' . self::url($raw) . '"';
                }
                $name = strtolower((string) $m['tok']);
                $value = $values[$name] ?? '';

                return preg_match('/(_link|_url)$/', $name) === 1 ? esc_url($value) : esc_html($value);
            },
            $tpl,
            -1,
            $replaced,
            PREG_UNMATCHED_AS_NULL
        );

        return wp_kses_post((string) $out);
    }

    /**
     * esc_url on a whole attribute value. esc_url turns a value with no scheme into "http://value"; a relative
     * path ("meetings/?id=5") means something else, so that prefix is taken off again.
     */
    private static function url(string $raw): string
    {
        $url = esc_url($raw);
        $first = substr(ltrim($raw), 0, 1);
        if (strpos($raw, ':') === false && !in_array($first, ['/', '#', '?', ''], true) && strpos($url, 'http://') === 0) {
            $url = substr($url, 7);
        }

        return $url;
    }
}
