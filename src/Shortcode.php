<?php

namespace NewMeetings;

use NewMeetings\Core\Atts;
use NewMeetings\Core\ListResult;
use NewMeetings\Core\NewMeeting;
use NewMeetings\Core\Repeats;
use NewMeetings\Render\CompactList;
use NewMeetings\Wp\Services;

/**
 * The [new_meetings] shortcode: the compact widget, and the built-in full list used when crouton isn't
 * rendering the page (build plan §2.5, spec §Widget).
 *
 * compact: the newest `limit` meetings (0 = all), then a "See all" link. full: crouton's markup when crouton
 * is active and this is the shortcode CroutonBridge swapped into the content crouton scanned; otherwise the
 * compact layout with no limit and no "See all" (the built-in list). An empty list prints empty_text. A missing root server or service body prints a hint
 * to users who can change settings, and empty_text to everyone else.
 */
class Shortcode
{
    public const TAG = 'new_meetings';
    public const STYLE = 'new-meetings';
    public const POPUP_SCRIPT = 'new-meetings-popup';

    /**
     * @param CroutonBridge|null $bridge The crouton page bridge (null: never the crouton page).
     */
    public function __construct(private ?CroutonBridge $bridge = null)
    {
    }

    /**
     * @param array<int|string, mixed>|string $atts
     */
    public function render($atts = []): string
    {
        $options = Options::get();
        $a = Atts::parse(is_array($atts) ? $atts : [], $options);
        $query = $a->query();

        $this->enqueueStyle((string) $options['custom_css']);

        // The crouton page: only for the shortcode crouton scanned (CroutonBridge). Checked before the list
        // is read, so the ?meeting-id= details view makes no API call.
        if ($a->isFull() && $this->bridge !== null && Crouton::active()) {
            $swap = $this->bridge->consume(is_array($atts) ? $atts : []);
            if ($swap !== null) {
                return $this->croutonPage($swap);
            }
        }

        if ($query->root() === '' || $query->services() === []) {
            return $this->empty($a, $this->canManage() ? $this->missingSetupHint() : '');
        }

        $result = Services::listService()->get($query);
        $note = $this->canManage() ? self::unknownServicesComment($result->unknownServices(), $query->root()) : '';
        if ($result->isEmpty()) {
            $hint = $this->canManage() && $result->status() === ListResult::AGGREGATOR
                ? __('This root server is an aggregator. It keeps no change log, so no meeting can be listed as new.', 'new-meetings-bmlt')
                : '';

            return $this->empty($a, $hint) . $note;
        }

        $meetings = $a->combine() ? Repeats::combine($result->meetings()) : $result->meetings();
        $shown = !$a->isFull() && $a->limit() > 0 ? array_slice($meetings, 0, $a->limit()) : $meetings;
        $pageUrl = $this->pageUrl((int) $options['page_id']);

        $list = (new CompactList())->render($shown, [
            'show_area' => $a->showArea($meetings),
            'badge' => $a->badgeText(),
            'time_format' => (string) get_option('time_format', 'g:i a'),
            'template' => (string) $options['compact_template'],
            'crouton_active' => Crouton::active(),
            'crouton' => Crouton::options(),
            'page_url' => $pageUrl,
            'root' => $query->root(),
            'popup' => $a->popup(),
        ]);
        if ($a->popup()) {
            $this->enqueuePopup();
        }

        $more = '';
        $link = $a->moreLink() !== '' ? $a->moreLink() : $pageUrl;
        if (!$a->isFull() && $link !== '') {
            $more = '<p class="new-meetings-more"><a href="' . esc_url($link) . '">'
                . esc_html__('See all new meetings', 'new-meetings-bmlt') . '</a></p>';
        }

        return '<div class="new-meetings new-meetings-' . esc_attr($a->display()) . '">' . $list . $more . '</div>' . $note;
    }

    /**
     * The warning for configured service body IDs the root server doesn't have, as plain text (the Settings
     * status panel shows it too), or '' when there are none.
     *
     * @param int[] $ids
     */
    public static function unknownServicesText(array $ids, string $root): string
    {
        if ($ids === []) {
            return '';
        }
        $list = implode(', ', array_map('intval', $ids));

        return sprintf(
            /* translators: 1: service body ID or comma-separated IDs, 2: root server URL */
            _n('New Meetings BMLT: service body %1$s is not on %2$s', 'New Meetings BMLT: service bodies %1$s are not on %2$s', count($ids), 'new-meetings-bmlt'),
            $list,
            esc_url_raw($root)
        );
    }

    /**
     * The same warning as an HTML comment, for users who can change settings: escaped, and with no "--" left
     * in it, so it can't end the comment early.
     *
     * @param int[] $ids
     */
    public static function unknownServicesComment(array $ids, string $root): string
    {
        $text = self::unknownServicesText($ids, $root);
        if ($text === '') {
            return '';
        }

        return '<!-- ' . str_replace('--', '-&#45;', esc_html($text)) . ' -->';
    }

    /**
     * The empty text: the attribute or setting, else "No new meetings in the last N days".
     * In a custom text, {days} becomes the number of days, so the text follows the days setting.
     */
    public static function emptyTextFor(Atts $a): string
    {
        $days = $a->query()->days();
        if ($a->emptyText() !== '') {
            return str_replace('{days}', number_format_i18n($days), $a->emptyText());
        }

        return sprintf(
            /* translators: %d: number of days */
            _n('No new meetings in the last %d day', 'No new meetings in the last %d days', $days, 'new-meetings-bmlt'),
            $days
        );
    }

    /**
     * Crouton's own markup for the swapped tag. In the empty state, empty_text comes first as a notice and
     * the tag is the regular finder (spec §New meetings page).
     *
     * Users who can change settings also get the unknown-services comment, as on the built-in list.
     *
     * @param array{mode: string, tag: string, empty_text: string, unknown: int[], root: string} $swap
     */
    private function croutonPage(array $swap): string
    {
        $notice = $swap['mode'] === CroutonBridge::MODE_FINDER
            ? '<div class="new-meetings-notice">' . esc_html($swap['empty_text']) . '</div>'
            : '';
        $note = $this->canManage() ? self::unknownServicesComment($swap['unknown'], $swap['root']) : '';

        return '<div class="new-meetings new-meetings-crouton">' . $notice . do_shortcode($swap['tag']) . '</div>' . $note;
    }

    /**
     * The empty state: empty_text, plus a hint for users who can fix the setup.
     */
    private function empty(Atts $a, string $hint): string
    {
        $text = self::emptyTextFor($a);
        $html = '<div class="new-meetings new-meetings-empty"><p class="new-meetings-notice">' . esc_html($text) . '</p>';
        if ($hint !== '') {
            $html .= '<p class="new-meetings-notice new-meetings-hint">' . esc_html($hint) . '</p>';
        }

        return $html . '</div>';
    }

    private function missingSetupHint(): string
    {
        return __('New Meetings BMLT: set a root server and at least one service body in the plugin settings, or with the root_server and services attributes.', 'new-meetings-bmlt');
    }

    private function canManage(): bool
    {
        return current_user_can('manage_options');
    }

    /**
     * The permalink of the New meetings page, or '' when none is set or it isn't published.
     */
    private function pageUrl(int $pageId): string
    {
        if ($pageId < 1 || get_post_status($pageId) !== 'publish') {
            return '';
        }
        $url = get_permalink($pageId);

        return is_string($url) ? $url : '';
    }

    /**
     * The ?ver= of a plugin asset: the plugin version plus the file's modification time, so a browser fetches
     * the new file after an update even when the version number stays the same (betas of one version).
     */
    public static function assetVersion(string $relative): string
    {
        $mtime = @filemtime(dirname(__DIR__) . '/' . $relative);

        return NEW_MEETINGS_VERSION . ($mtime !== false ? '.' . $mtime : '');
    }

    /**
     * The popup script (in the footer, so it works for a shortcode rendered after wp_head), with its labels.
     */
    private function enqueuePopup(): void
    {
        if (!wp_script_is(self::POPUP_SCRIPT, 'registered')) {
            wp_register_script(
                self::POPUP_SCRIPT,
                plugins_url('js/new-meetings-popup.js', dirname(__DIR__) . '/new-meetings-bmlt.php'),
                [],
                self::assetVersion('js/new-meetings-popup.js'),
                ['in_footer' => true, 'strategy' => 'defer']
            );
            wp_localize_script(self::POPUP_SCRIPT, 'NewMeetingsPopup', [
                'close' => __('Close', 'new-meetings-bmlt'),
                'directions' => __('Get directions', 'new-meetings-bmlt'),
                'join' => __('Join online', 'new-meetings-bmlt'),
                'phone' => __('Join by phone', 'new-meetings-bmlt'),
                'details' => __('Full meeting details', 'new-meetings-bmlt'),
                'virtual' => __('Online meeting', 'new-meetings-bmlt'),
                'newTab' => __('(opens in a new tab)', 'new-meetings-bmlt'),
            ]);
        }
        wp_enqueue_script(self::POPUP_SCRIPT);
    }

    /**
     * The stylesheet, and the Custom CSS setting as inline style (it is sanitized when saved; a "<" is
     * refused again here).
     */
    private function enqueueStyle(string $css): void
    {
        if (!wp_style_is(self::STYLE, 'registered')) {
            wp_register_style(self::STYLE, plugins_url('css/new-meetings.css', dirname(__DIR__) . '/new-meetings-bmlt.php'), [], self::assetVersion('css/new-meetings.css'));
        }
        wp_enqueue_style(self::STYLE);

        $css = trim($css);
        if ($css === '' || strpos($css, '<') !== false) {
            return;
        }
        $added = wp_styles()->get_data(self::STYLE, 'after');
        if (!is_array($added) || !in_array($css, $added, true)) {
            wp_add_inline_style(self::STYLE, $css);
        }
    }
}
