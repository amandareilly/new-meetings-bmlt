<?php

namespace NewMeetings;

use NewMeetings\Core\Query;
use NewMeetings\Core\Url;
use NewMeetings\Core\Watermark;

/**
 * new_meetings_options: site-wide defaults, their sanitizers and a typed read (build plan §3.1).
 *
 * sanitize() is the register_setting() callback (M5). It is idempotent, because WordPress runs it twice
 * when the option is first added. A key missing from the input keeps the stored value (or the default),
 * so a settings form must post the checkboxes with a hidden "0" before them.
 */
class Options
{
    public const OPTION = 'new_meetings_options';

    /** Range clamps (Delta N8): [min, max]. */
    public const RANGES = [
        'days' => [1, 365],
        'dormancy_months' => [1, 60],
        'limit' => [0, 100],
        'cache_minutes' => [5, 1440],
    ];

    public const BADGE_MAX = 30;
    public const SHOW_AREA = ['auto', '0', '1'];

    /**
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'root_server' => '',
            'services' => [],
            'recursive' => 1,
            'days' => 30,
            'dormancy_months' => 12,
            'limit' => 5,
            'page_id' => 0,
            'cache_minutes' => 60,
            'badge_text' => 'New',
            // '' means the built-in "No new meetings in the last %d days" (Delta N6).
            'empty_text' => '',
            // Owner decision Q3: the area name only on lists that cover child bodies.
            'show_area' => 'auto',
            'compact_template' => '',
            'custom_css' => '',
            // Clicking a meeting in the compact list opens a popup with its details (off: the name is a link).
            'popup' => 0,
            // The same meeting entered once per day shows as one item (Core\Repeats).
            'combine' => 1,
            // Reserved for the post-v1 crouton badge; not shown in v1.
            'crouton_integration' => 0,
            // Part of every list transient key; Refresh now bumps it (Delta N14).
            'cache_generation' => 1,
        ];
    }

    /**
     * The stored options over the defaults, typed. No sanitizer side effects (no settings errors).
     *
     * @return array<string, mixed>
     */
    public static function get(): array
    {
        $stored = get_option(self::OPTION, []);
        $stored = is_array($stored) ? $stored : [];

        return self::clean($stored, self::defaults(), false);
    }

    /**
     * The register_setting() sanitizer: the input over the stored options, every field checked.
     *
     * @param mixed $in
     *
     * @return array<string, mixed>
     */
    public static function sanitize($in): array
    {
        $old = get_option(self::OPTION, []);
        $old = self::clean(is_array($old) ? $old : [], self::defaults(), false);

        return self::clean(is_array($in) ? $in : [], $old, true);
    }

    /**
     * The default list query from the options (the Settings status panel and Refresh now use it).
     *
     * @param array<string, mixed>|null $options Options::get() when null.
     */
    public static function query(?array $options = null): Query
    {
        $o = $options ?? self::get();

        return new Query(
            (string) $o['root_server'],
            $o['services'],
            (bool) $o['recursive'],
            (int) $o['days'],
            (int) $o['dormancy_months']
        );
    }

    /**
     * Refresh now (Delta N14): bump cache_generation, so every list transient key changes at once (this
     * works with an object cache too, where transients can't be listed). Returns the new generation.
     * Callers then use a fresh Wp\Services::listService() (call Services::reset()), which reads it.
     */
    public static function bumpGeneration(): int
    {
        $o = self::get();
        $o['cache_generation'] = (int) $o['cache_generation'] + 1;
        update_option(self::OPTION, $o);

        return $o['cache_generation'];
    }

    /**
     * @param array<string, mixed> $in   Raw values; missing keys take $base.
     * @param array<string, mixed> $base Clean values (stored or defaults).
     *
     * @return array<string, mixed>
     */
    private static function clean(array $in, array $base, bool $report): array
    {
        $d = self::defaults();
        $base += $d;
        $has = static fn (string $k): bool => array_key_exists($k, $in);
        $out = [];

        $out['root_server'] = $has('root_server') ? self::root($in['root_server'], (string) $base['root_server'], $report) : self::root($base['root_server'], '', false);
        $out['services'] = self::services($has('services') ? $in['services'] : $base['services']);
        $out['recursive'] = self::flag($has('recursive') ? $in['recursive'] : $base['recursive']);
        foreach (self::RANGES as $key => [$min, $max]) {
            $out[$key] = self::clamp($has($key) ? $in[$key] : $base[$key], $min, $max, (int) $d[$key]);
        }
        $out['page_id'] = self::pageId($has('page_id') ? $in['page_id'] : $base['page_id'], $report);
        $out['badge_text'] = self::badge($has('badge_text') ? $in['badge_text'] : $base['badge_text']);
        $out['empty_text'] = sanitize_text_field(self::str($has('empty_text') ? $in['empty_text'] : $base['empty_text']));
        $out['show_area'] = self::showArea($has('show_area') ? $in['show_area'] : $base['show_area']);
        $out['compact_template'] = wp_kses_post(self::str($has('compact_template') ? $in['compact_template'] : $base['compact_template']));
        $out['custom_css'] = $has('custom_css') ? self::css($in['custom_css'], (string) $base['custom_css'], $report) : self::css($base['custom_css'], '', false);
        $out['popup'] = self::flag($has('popup') ? $in['popup'] : $base['popup']);
        $out['combine'] = self::flag($has('combine') ? $in['combine'] : $base['combine']);
        $out['crouton_integration'] = self::flag($has('crouton_integration') ? $in['crouton_integration'] : $base['crouton_integration']);
        // Never lowered by a form post (the form doesn't send it); Refresh now raises it.
        $out['cache_generation'] = max(1, self::positive($base['cache_generation']), $has('cache_generation') ? self::positive($in['cache_generation']) : 0);

        return array_replace(array_fill_keys(array_keys($d), null), $out);
    }

    /**
     * The root server URL: it must be written with an explicit http:// or https:// (esc_url_raw() would
     * otherwise prepend http:// to "bmlt.example.org/main_server"), and may not carry a query, a fragment or
     * a user name or password. The scheme and host are lowercased, then the URL is normalised exactly as
     * crouton does (Delta C1). An invalid value keeps the old one, with a settings error when $report.
     *
     * @param mixed $value
     */
    private static function root($value, string $old, bool $report): string
    {
        $raw = trim(self::str($value));
        if ($raw === '') {
            return '';
        }
        $url = preg_match('#^https?://#i', $raw) === 1 ? esc_url_raw($raw, ['http', 'https']) : '';
        $parts = $url === '' ? false : parse_url($url);
        if (
            $parts === false || !Url::isHttpUrl($url)
            || isset($parts['query']) || isset($parts['fragment']) || isset($parts['user']) || isset($parts['pass'])
        ) {
            self::error(
                $report,
                'root_server',
                __('The root server must be an http:// or https:// URL with no query, fragment or user name.', 'new-meetings-bmlt')
            );

            return $old;
        }
        $clean = strtolower($parts['scheme']) . '://' . strtolower($parts['host'])
            . (isset($parts['port']) ? ':' . $parts['port'] : '') . ($parts['path'] ?? '');

        return Url::normaliseRoot($clean);
    }

    /**
     * Positive integers (a list or "12,34"), unique, in the order given.
     *
     * @param mixed $value
     *
     * @return int[]
     */
    private static function services($value): array
    {
        if (is_string($value) || is_int($value)) {
            $value = preg_split('/[\s,]+/', (string) $value, -1, PREG_SPLIT_NO_EMPTY);
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $id) {
            $id = self::positive($id);
            if ($id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * A positive integer of up to 18 digits (an int or a digit string), else 0. Not absint(): that turns
     * -4 into 4, and a 20-digit string into PHP_INT_MAX.
     *
     * @param mixed $value
     */
    private static function positive($value): int
    {
        if (is_int($value)) {
            return $value > 0 && $value <= Watermark::MAX_ID ? $value : 0;
        }
        if (is_string($value) && preg_match('/^\s*0*([1-9]\d{0,17})\s*$/', $value, $m) === 1) {
            return (int) $m[1];
        }

        return 0;
    }

    /**
     * @param mixed $value
     */
    private static function flag($value): int
    {
        return empty($value) ? 0 : 1;
    }

    /**
     * An integer clamped to [min, max]; a non-numeric value takes the default.
     *
     * @param mixed $value
     */
    private static function clamp($value, int $min, int $max, int $default): int
    {
        if (!is_numeric($value)) {
            return $default;
        }

        return max($min, min($max, (int) $value));
    }

    /**
     * absint; 0 unless it is a published page.
     *
     * @param mixed $value
     */
    private static function pageId($value, bool $report): int
    {
        $id = is_scalar($value) ? absint($value) : 0;
        if ($id === 0) {
            return 0;
        }
        if (get_post_type($id) !== 'page' || get_post_status($id) !== 'publish') {
            self::error($report, 'page_id', __('The New meetings page must be a published page.', 'new-meetings-bmlt'));

            return 0;
        }

        return $id;
    }

    /**
     * @param mixed $value
     */
    private static function badge($value): string
    {
        $text = sanitize_text_field(self::str($value));

        return function_exists('mb_substr') ? mb_substr($text, 0, self::BADGE_MAX) : substr($text, 0, self::BADGE_MAX);
    }

    /**
     * @param mixed $value
     */
    private static function showArea($value): string
    {
        $v = is_bool($value) ? ($value ? '1' : '0') : (is_scalar($value) ? (string) $value : '');

        return in_array($v, self::SHOW_AREA, true) ? $v : 'auto';
    }

    /**
     * Custom CSS: any "<" keeps the old value (with a settings error when $report), else wp_strip_all_tags.
     * Rejecting "<" outright means "</style>" in any spelling can't be saved (spec §Custom templates).
     *
     * @param mixed $value
     */
    private static function css($value, string $old, bool $report): string
    {
        $css = self::str($value);
        if (strpos($css, '<') !== false) {
            self::error($report, 'custom_css', __('Custom CSS can\'t contain "<". The previous CSS was kept.', 'new-meetings-bmlt'));

            return $old;
        }

        return wp_strip_all_tags($css);
    }

    /**
     * @param mixed $value
     */
    private static function str($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }

    private static function error(bool $report, string $code, string $message): void
    {
        if ($report && function_exists('add_settings_error')) {
            add_settings_error(self::OPTION, 'new_meetings_' . $code, $message);
        }
    }
}
