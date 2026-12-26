<?php

namespace NewMeetings\Core;

/**
 * The [new_meetings] attributes, parsed and clamped over the site options (spec §Shortcode attributes).
 *
 * Any omitted, blank or invalid attribute falls back to the option. Nothing here is trusted: a shortcode
 * can be written by a Contributor, so every value is cleaned (text has its tags stripped, numbers are
 * clamped, URLs are checked) and the renderer still escapes on output.
 *
 *  root_server   http(s) URL, normalised as crouton does (Delta C1)
 *  services      "12" or "12,34"; service_body is crouton's name for it (services wins when both are set)
 *  recursive     include child bodies
 *  days          new window, 1 to 365
 *  dormancy      months, 1 to 60 (Delta N5)
 *  limit         0 (all) to 100
 *  display       compact or full
 *  show_area     auto, 0 or 1 (auto: see showArea())
 *  empty_text    text for an empty list
 *  more_link     overrides the New meetings page link
 *  badge_text    at most 30 characters
 *  popup         1 or 0: clicking a meeting opens the details popup
 *  combine       1 or 0: show one meeting entered once per day as one item (Repeats)
 *
 * Every other attribute is kept in passthrough() for the crouton page (M7).
 */
class Atts
{
    public const DISPLAY_COMPACT = 'compact';
    public const DISPLAY_FULL = 'full';

    /** The ranges of Options::RANGES (a test keeps them equal): [min, max]. */
    public const RANGES = [
        'days' => [1, 365],
        'dormancy_months' => [1, 60],
        'limit' => [0, 100],
    ];

    public const DEFAULT_DAYS = 30;
    public const DEFAULT_DORMANCY_MONTHS = 12;
    public const DEFAULT_LIMIT = 5;
    public const BADGE_MAX = 30;
    public const DEFAULT_BADGE = 'New';

    /**
     * Attributes this plugin controls: never passed through to crouton. custom_query is ours to write, and
     * everything starting with service_body (service_body, service_body_parent) is ours too.
     */
    public const CONTROLLED = [
        'root_server', 'services', 'recursive', 'days', 'dormancy', 'limit', 'display', 'show_area',
        'empty_text', 'more_link', 'badge_text', 'custom_query', 'popup',
        'combine',
    ];

    private function __construct(
        private Query $query,
        private string $display,
        private int $limit,
        private string $showArea,
        private string $emptyText,
        private string $moreLink,
        private string $badgeText,
        private array $passthrough,
        private bool $popup = false,
        private bool $combine = true
    ) {
    }

    /**
     * @param array<int|string, mixed> $atts    The raw shortcode attributes (anything may be missing or odd).
     * @param array<string, mixed>     $options Options::get() (missing keys take the plugin defaults).
     */
    public static function parse(array $atts, array $options): self
    {
        $recursive = self::flag($atts['recursive'] ?? null);
        $services = self::services($atts['services'] ?? null);
        if ($services === []) {
            $services = self::services($atts['service_body'] ?? null);
        }
        if ($services === []) {
            $services = self::services($options['services'] ?? []);
        }

        $optionRoot = Url::normaliseRoot(trim(self::string($options['root_server'] ?? '')));
        $root = self::root($atts['root_server'] ?? null) ?? $optionRoot;

        $query = new Query(
            $root,
            $services,
            $recursive ?? self::flag($options['recursive'] ?? null) ?? true,
            self::number($atts['days'] ?? null, 'days') ?? self::number($options['days'] ?? null, 'days') ?? self::DEFAULT_DAYS,
            self::number($atts['dormancy'] ?? null, 'dormancy_months')
                ?? self::number($options['dormancy_months'] ?? null, 'dormancy_months')
                ?? self::DEFAULT_DORMANCY_MONTHS
        );

        $display = strtolower(trim(self::string($atts['display'] ?? '')));

        $badge = self::badge($atts['badge_text'] ?? null);
        if ($badge === '') {
            $badge = self::badge($options['badge_text'] ?? null);
        }

        $emptyText = self::text($atts['empty_text'] ?? null);
        if ($emptyText === '') {
            $emptyText = self::text($options['empty_text'] ?? null);
        }

        return new self(
            $query,
            $display === self::DISPLAY_FULL ? self::DISPLAY_FULL : self::DISPLAY_COMPACT,
            self::number($atts['limit'] ?? null, 'limit') ?? self::number($options['limit'] ?? null, 'limit') ?? self::DEFAULT_LIMIT,
            self::areaMode($atts['show_area'] ?? null) ?? self::areaMode($options['show_area'] ?? null) ?? 'auto',
            $emptyText,
            self::link($atts['more_link'] ?? null),
            $badge === '' ? self::DEFAULT_BADGE : $badge,
            self::passthroughFrom($atts),
            self::flag($atts['popup'] ?? null) ?? self::flag($options['popup'] ?? null) ?? false,
            self::flag($atts['combine'] ?? null) ?? self::flag($options['combine'] ?? null) ?? true
        );
    }

    /**
     * Whether clicking a meeting in the list opens the details popup instead of following its link.
     */
    public function popup(): bool
    {
        return $this->popup;
    }

    /**
     * Whether the same meeting on different days shows as one item.
     */
    public function combine(): bool
    {
        return $this->combine;
    }

    public function query(): Query
    {
        return $this->query;
    }

    /**
     * compact or full.
     */
    public function display(): string
    {
        return $this->display;
    }

    public function isFull(): bool
    {
        return $this->display === self::DISPLAY_FULL;
    }

    /**
     * The most meetings shown; 0 means all.
     */
    public function limit(): int
    {
        return $this->limit;
    }

    /**
     * auto, 0 or 1, as configured.
     */
    public function showAreaMode(): string
    {
        return $this->showArea;
    }

    /**
     * Whether the area name is printed on each meeting (owner decision Q3, plan §3.1). 1 and 0 force it on and
     * off. auto shows it only when the list can hold meetings of child bodies: recursive is on and at least
     * one listed meeting's service_body_bigint is not one of the services asked for. The whole list decides,
     * not the part cut by limit, so the label doesn't change when the limit does.
     *
     * @param NewMeeting[] $meetings
     */
    public function showArea(array $meetings): bool
    {
        if ($this->showArea !== 'auto') {
            return $this->showArea === '1';
        }
        if (!$this->query->recursive()) {
            return false;
        }
        $services = $this->query->services();
        foreach ($meetings as $meeting) {
            if (!in_array((int) ($meeting->row()['service_body_bigint'] ?? 0), $services, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The configured empty text, or '' for the built-in "No new meetings in the last N days".
     */
    public function emptyText(): string
    {
        return $this->emptyText;
    }

    /**
     * The more_link attribute, or '' (the caller then uses the New meetings page).
     */
    public function moreLink(): string
    {
        return $this->moreLink;
    }

    public function badgeText(): string
    {
        return $this->badgeText;
    }

    /**
     * Attributes this plugin doesn't use, for the crouton page (names are [a-z_]+; values are plain strings).
     *
     * @return array<string, string>
     */
    public function passthrough(): array
    {
        return $this->passthrough;
    }

    /**
     * @param array<int|string, mixed> $atts
     *
     * @return array<string, string>
     */
    private static function passthroughFrom(array $atts): array
    {
        $out = [];
        foreach ($atts as $name => $value) {
            if (!is_string($name) || preg_match('/^[a-z_]+$/', $name) !== 1) {
                continue;
            }
            if (in_array($name, self::CONTROLLED, true) || strpos($name, 'service_body') === 0) {
                continue;
            }
            if (is_scalar($value)) {
                $out[$name] = trim((string) $value);
            }
        }

        return $out;
    }

    /**
     * Positive integers from a list or "12,34" (or spaces), unique, in order. Anything else is dropped.
     *
     * @param mixed $value
     *
     * @return int[]
     */
    private static function services($value): array
    {
        if (is_int($value)) {
            $value = [$value];
        } elseif (is_string($value)) {
            $value = preg_split('/[\s,]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        }
        $out = [];
        foreach (is_array($value) ? $value : [] as $id) {
            if (is_string($id)) {
                $id = trim($id);
                $id = ctype_digit($id) && strlen($id) <= 18 ? (int) $id : 0;
            }
            if (is_int($id) && $id > 0 && !in_array($id, $out, true)) {
                $out[] = $id;
            }
        }

        return $out;
    }

    /**
     * A shortcode root: http(s) with a host, none of the characters that could leave an attribute or tag,
     * then normalised. Null when absent or unusable (the option's root is used).
     *
     * @param mixed $value
     */
    private static function root($value): ?string
    {
        $url = trim(self::string($value));
        if ($url === '' || preg_match('/[\x00-\x20\x7F<>"\'`\\\\]/', $url) === 1 || !Url::isHttpUrl($url)) {
            return null;
        }

        return Url::normaliseRoot($url);
    }

    /**
     * true for 1/true/yes/on, false for 0/false/no/off (any case), null for anything else.
     *
     * @param mixed $value
     */
    private static function flag($value): ?bool
    {
        if (is_bool($value)) {
            return $value;
        }
        if (!is_scalar($value)) {
            return null;
        }
        $v = strtolower(trim((string) $value));
        if (in_array($v, ['1', 'true', 'yes', 'on'], true)) {
            return true;
        }
        if (in_array($v, ['0', 'false', 'no', 'off'], true)) {
            return false;
        }

        return null;
    }

    /**
     * @param mixed $value
     */
    private static function areaMode($value): ?string
    {
        if (is_string($value) && strtolower(trim($value)) === 'auto') {
            return 'auto';
        }
        $flag = self::flag($value);

        return $flag === null ? null : ($flag ? '1' : '0');
    }

    /**
     * An integer clamped to the range of $key; null when the value isn't numeric.
     *
     * @param mixed $value
     */
    private static function number($value, string $key): ?int
    {
        if (!is_int($value) && !(is_string($value) && preg_match('/^\s*-?\d+\s*$/', $value) === 1)) {
            return null;
        }
        [$min, $max] = self::RANGES[$key];

        return max($min, min($max, (int) $value));
    }

    /**
     * Plain text: tags stripped, control characters and runs of whitespace collapsed to one space.
     *
     * @param mixed $value
     */
    private static function text($value): string
    {
        $text = strip_tags(self::string($value));
        $text = preg_replace('/[\x00-\x1F\x7F\s]+/u', ' ', $text) ?? '';

        return trim($text);
    }

    /**
     * @param mixed $value
     */
    private static function badge($value): string
    {
        $text = self::text($value);

        return function_exists('mb_substr') ? mb_substr($text, 0, self::BADGE_MAX) : substr($text, 0, self::BADGE_MAX);
    }

    /**
     * An http(s) URL or a site-relative or relative one; '' for anything else (javascript:, data:, markup).
     *
     * @param mixed $value
     */
    private static function link($value): string
    {
        $url = trim(self::string($value));
        if ($url === '' || preg_match('/[\x00-\x20\x7F<>"\'`\\\\]/', $url) === 1 || strpos($url, '//') === 0) {
            return '';
        }
        if (preg_match('/^[a-z][a-z0-9+.\-]*:/i', $url) === 1) {
            return Url::isHttpUrl($url) ? $url : '';
        }

        return $url;
    }

    /**
     * @param mixed $value
     */
    private static function string($value): string
    {
        return is_scalar($value) ? (string) $value : '';
    }
}
