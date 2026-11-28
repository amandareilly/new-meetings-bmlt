<?php

namespace NewMeetings;

use NewMeetings\Core\Atts;
use NewMeetings\Core\BmltTabsTag;
use NewMeetings\Wp\Services;

/**
 * The crouton page (spec §New meetings page, plan §2.5): crouton limited to the new meetings.
 *
 * Crouton 4.3.6 decides whether to start, and with which settings, before the page renders: on
 * wp_enqueue_scripts it scans the saved content of get_post(get_the_ID()) for its own shortcodes, after
 * passing it through Crouton_post_content (crouton:public/TablePublic.php:165-171, 221-229). The scan result
 * is never written back, and a [bmlt_tabs] printed later by do_shortcode() is never seen. So:
 *
 *  1. swapTag() (Crouton_post_content) replaces the first [new_meetings display="full"] in the scanned text
 *     with the [bmlt_tabs] tag for the list, or for the finder when the list is empty, and remembers the swap.
 *  2. filterConfig() (crouton_configuration, TablePublic.php:554) re-sets custom_query, extra_meetings and
 *     root_server on that page only, after crouton has let the URL replace them (TablePublic.php:410-412).
 *  3. consume() gives the shortcode handler the same tag, so do_shortcode() prints crouton's own markup
 *     (#bmlt-tabs, or the <bmlt-handlebar> details view with ?meeting-id=).
 *
 * Without a swap (crouton inactive, the shortcode outside the post content, a crouton tag earlier in the
 * content) the shortcode falls back to the built-in list.
 */
class CroutonBridge
{
    public const MODE_LIST = 'list';
    public const MODE_FINDER = 'finder';
    public const MODE_DETAILS = 'details';

    /**
     * The tags crouton scans for (TablePublic.php:170).
     */
    public const SCANNED_TAGS = ['bmlt_tabs', 'bmlt_map', 'crouton_map', 'crouton_tabs', 'bmlt_handlebar', 'init_crouton'];

    /**
     * Crouton starts the first scanned tag whose script is not empty (TablePublic.php:176-215). Each of these
     * always yields a script. bmlt_handlebar yields none without ?meeting-id= (TablePublic.php:351-355), so it
     * only counts on the details view, where crouton turns every match into bmlt_handlebar (TablePublic.php:177-179).
     */
    public const STARTING_TAGS = ['bmlt_tabs', 'bmlt_map', 'crouton_map', 'crouton_tabs', 'init_crouton'];

    /** Runs after other crouton_configuration filters at the default priority, so this page's reset wins. */
    public const CONFIG_PRIORITY = 20;

    /**
     * The swap made for this request, or null.
     *
     * @var array{post: int, mode: string, tag: string, atts: string, ids: int[], root: string, crouton_root: string, empty_text: string, unknown: int[], query_root: string}|null
     */
    private ?array $swap = null;

    /** Whether the current the_content pass has already printed the swapped tag. */
    private bool $given = false;

    /** Whether crouton has scanned the content in this request (it calls Crouton_post_content once). */
    private bool $scanned = false;

    public function register(): void
    {
        add_filter('Crouton_post_content', [$this, 'swapTag']);
        add_filter('crouton_configuration', [$this, 'filterConfig'], self::CONFIG_PRIORITY);
        // Before do_blocks (9) and do_shortcode (11): each the_content pass may print the tag once.
        add_filter('the_content', [$this, 'startContentPass'], 1);
    }

    /**
     * Forget this request's swap (tests start each case as a new request).
     */
    public function reset(): void
    {
        $this->swap = null;
        $this->given = false;
        $this->scanned = false;
    }

    /**
     * The swap made for this request (mode, tag, ids, ...), or null.
     *
     * @return array<string, mixed>|null
     */
    public function swap(): ?array
    {
        return $this->swap;
    }

    /**
     * Crouton_post_content: one string argument, the raw saved content of get_post(get_the_ID()); the return
     * value is only scanned (TablePublic.php:167-171).
     *
     * @param mixed $content
     *
     * @return mixed
     */
    public function swapTag($content)
    {
        $this->reset();
        $this->scanned = true;

        return $this->computeSwap($content);
    }

    /**
     * The swap for $content (the raw saved content crouton scans), remembered in $this->swap.
     *
     * @param mixed $content
     *
     * @return mixed $content with the first eligible [new_meetings display="full"] replaced by its [bmlt_tabs] tag.
     */
    private function computeSwap($content)
    {
        if (!is_string($content) || $content === '' || !Crouton::active() || isset($_GET['croutonjs-emitter'])) {
            return $content;
        }
        $details = isset($_GET['meeting-id']);

        $regex = '/' . get_shortcode_regex(array_merge(self::SCANNED_TAGS, [Shortcode::TAG])) . '/';
        if (preg_match_all($regex, $content, $matches, PREG_SET_ORDER | PREG_OFFSET_CAPTURE) === false) {
            return $content;
        }

        // WordPress doesn't render shortcodes inside HTML comments (do_shortcodes_in_html_tags), so ours is
        // skipped there; crouton scans the raw text, so its own tags still count.
        $comments = [];
        if (preg_match_all('/<!--.*?(?:-->|$)/s', $content, $c, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($c[0] as [$text, $at]) {
                $comments[] = [(int) $at, (int) $at + strlen($text)];
            }
        }

        foreach ($matches as $m) {
            $tag = $m[2][0];
            if ($tag !== Shortcode::TAG) {
                // Crouton doesn't skip an escaped [[bmlt_tabs]] either (TablePublic.php:176-215).
                if (in_array($tag, self::STARTING_TAGS, true) || $details) {
                    return $content;
                }
                continue;
            }
            if ($m[1][0] === '[' && $m[6][0] === ']') {
                continue; // [[new_meetings]] is printed as text, not rendered.
            }
            if (self::inside((int) $m[0][1], $comments)) {
                continue;
            }
            // A tag split over lines: wpautop puts <br /> into it before do_shortcode, so the handler would get
            // other attributes than the ones scanned here. Don't swap it (no crouton assets); it renders built-in.
            if (preg_match('/[\r\n\x{00A0}]/u', $m[3][0]) !== 0) {
                continue;
            }
            $atts = shortcode_parse_atts($m[3][0]);
            $atts = is_array($atts) ? $atts : [];
            $a = Atts::parse($atts, Options::get());
            if (!$a->isFull()) {
                continue;
            }

            $swap = $details ? $this->detailsSwap() : $this->listSwap($a);
            if ($swap === null) {
                return $content;
            }
            $this->swap = $swap + [
                'post' => (int) get_the_ID(),
                'atts' => self::attsKey($atts),
                'empty_text' => Shortcode::emptyTextFor($a),
            ];

            return substr_replace($content, $swap['tag'], (int) $m[0][1], strlen($m[0][0]));
        }

        return $content;
    }

    /**
     * crouton_configuration: the full config array, after crouton applied the shortcode attributes, the URL
     * (TablePublic.php:410-412), custom_query (519), extra_meetings (527-535) and
     * force_rootserver_in_querystring (547). Changes only the page this request swapped.
     *
     * @param mixed $params
     *
     * @return mixed
     */
    public function filterConfig($params)
    {
        // The ?croutonjs-emitter= path builds a config on plugins_loaded with no post (TablePublic.php:64-67,
        // 98-117): never ours.
        if (!is_array($params) || $this->swap === null || isset($_GET['croutonjs-emitter']) || !$this->onSwappedPost()) {
            return $params;
        }

        switch ($this->swap['mode']) {
            case self::MODE_DETAILS:
                // Crouton builds custom_query=&meeting_ids[]=<id> (TablePublic.php:356-358), but a ?custom_query=
                // in the URL replaces it (TableOptions.php:99-100). Pin it to the clicked meeting (Q7/N11). The
                // root stays as crouton set it, from the link's &root_server= or its saved root (410-412): resetting
                // it would show the right ID on the wrong server (Delta C2).
                $id = isset($_GET['meeting-id']) && is_scalar($_GET['meeting-id'])
                    ? (int) wp_unslash((string) $_GET['meeting-id'])
                    : 0;
                if ($id > 0) {
                    $params['custom_query'] = BmltTabsTag::configQuery([$id]);
                }

                return $params;
            case self::MODE_LIST:
                $params['custom_query'] = BmltTabsTag::configQuery($this->swap['ids']);
                $params['extra_meetings'] = [];
                break;
            default:
                // The finder: no custom_query, so crouton queries the service_body_parent bodies. null, not "",
                // which crouton's JS would send as a whole-server query (Delta C4).
                $params['custom_query'] = null;
                break;
        }

        $params['root_server'] = $this->swap['root'];
        // Crouton computes this before the filter (TablePublic.php:547), from the value the URL may have set.
        $params['force_rootserver_in_querystring'] = $this->swap['root'] !== $this->swap['crouton_root'];

        return $params;
    }

    /**
     * the_content at priority 1: a new pass may print the swapped tag again (a theme that runs the_content
     * twice still gets crouton's markup where the content is shown).
     *
     * @param mixed $content
     *
     * @return mixed
     */
    public function startContentPass($content)
    {
        $this->given = false;

        return $content;
    }

    /**
     * For the shortcode handler: the swap, if these attributes are the swapped shortcode's and this call is
     * the first of the current the_content pass on the swapped post. Otherwise null (built-in list): a
     * second [new_meetings display="full"], or the same shortcode in a widget area or template part, which
     * crouton never scanned.
     *
     * @param array<int|string, mixed> $atts
     *
     * @return array{mode: string, tag: string, empty_text: string, unknown: int[], root: string}|null
     */
    public function consume(array $atts): ?array
    {
        if ($this->given || !doing_filter('the_content')) {
            return null;
        }
        if ($this->swap === null) {
            $this->swapBeforeScan();
        }
        // Strictly the swapped post: a query loop on that page renders other posts' content too.
        if ($this->swap === null) {
            return null;
        }
        if ($this->swap['post'] < 1 || (int) get_the_ID() !== $this->swap['post']) {
            return null;
        }
        if (self::attsKey($atts) !== $this->swap['atts']) {
            return null;
        }
        $this->given = true;

        return [
            'mode' => $this->swap['mode'],
            'tag' => $this->swap['tag'],
            'empty_text' => $this->swap['empty_text'],
            'unknown' => $this->swap['unknown'],
            'root' => $this->swap['query_root'],
        ];
    }

    /**
     * Block themes (template-canvas.php) render the whole template, the_content included, before wp_head, so
     * before crouton's scan on wp_enqueue_scripts. With no scan yet, compute the swap crouton's scan will make,
     * from the same text: the saved content of the queried post. Crouton's scan later calls swapTag(), which
     * computes the same swap again (the list is cached) and builds the config for the markup printed here.
     */
    private function swapBeforeScan(): void
    {
        if ($this->scanned || did_action('wp_enqueue_scripts') || !is_singular()) {
            return;
        }
        $post = get_post();
        if (!$post instanceof \WP_Post || $post->ID !== get_queried_object_id()) {
            return;
        }
        $this->computeSwap($post->post_content);
    }

    /**
     * ?meeting-id=: crouton shows that meeting whatever the tag says, so compute nothing (no API call).
     *
     * @return array<string, mixed>
     */
    private function detailsSwap(): array
    {
        return [
            'mode' => self::MODE_DETAILS,
            'tag' => BmltTabsTag::forDetails(),
            'ids' => [],
            'root' => '',
            'crouton_root' => '',
            'unknown' => [],
            'query_root' => '',
        ];
    }

    /**
     * The list (or, when it is empty, the finder) for the shortcode's query. Null when the query has no root
     * server or no service body: the shortcode then shows its setup hint.
     *
     * @return array<string, mixed>|null
     */
    private function listSwap(Atts $a): ?array
    {
        $query = $a->query();
        if ($query->root() === '' || $query->services() === []) {
            return null;
        }
        $croutonRoot = Crouton::options()['root_server'];
        $withRoot = $query->root() !== $croutonRoot;
        $result = Services::listService()->get($query);
        $ids = $result->ids();
        $unknown = $result->unknownServices();
        $common = ['unknown' => $unknown, 'query_root' => $query->root(), 'crouton_root' => $croutonRoot];

        if ($ids !== []) {
            return [
                'mode' => self::MODE_LIST,
                'tag' => BmltTabsTag::forList($query->root(), $ids, $a->passthrough(), $withRoot),
                'ids' => $ids,
                'root' => $query->root(),
            ] + $common;
        }

        // The finder covers only the bodies the server has, so visitors can always find a meeting.
        $known = array_values(array_diff($query->services(), $unknown));
        if ($known !== []) {
            return [
                'mode' => self::MODE_FINDER,
                'tag' => BmltTabsTag::forFinder($query->root(), $known, $a->passthrough(), $withRoot),
                'ids' => [],
                'root' => $query->root(),
            ] + $common;
        }

        // None is on the server: crouton's own finder, its saved bodies on its saved root.
        return [
            'mode' => self::MODE_FINDER,
            'tag' => BmltTabsTag::forSavedFinder($a->passthrough()),
            'ids' => [],
            'root' => $croutonRoot !== '' ? $croutonRoot : $query->root(),
        ] + $common;
    }

    /**
     * Whether the post being rendered (or the queried page) is the one crouton scanned.
     */
    private function onSwappedPost(): bool
    {
        $post = $this->swap['post'] ?? 0;
        if ($post < 1) {
            return false;
        }

        return (int) get_the_ID() === $post || (int) get_queried_object_id() === $post;
    }

    /**
     * @param array<int, array{0: int, 1: int}> $ranges [start, end) byte ranges
     */
    private static function inside(int $offset, array $ranges): bool
    {
        foreach ($ranges as [$start, $end]) {
            if ($offset >= $start && $offset < $end) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param array<int|string, mixed> $atts
     */
    private static function attsKey(array $atts): string
    {
        return md5(serialize($atts));
    }
}
