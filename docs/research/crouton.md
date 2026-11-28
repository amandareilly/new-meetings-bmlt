# Crouton integration points (bmlt-enabled/crouton v4.3.6, HEAD 8721f73)

Surveyed 2026-11-14. TP = public/TablePublic.php, TO = includes/TableOptions.php, TA = admin/TableAdmin.php, core.js = croutonjs/src/js/crouton-core.js. Source-read; items marked (untested) need a WordPress test.

## Crouton_post_content (TP:166-171)
- Runs in `croutonInitializationScript()` ← `enqueueFrontendFiles()` on `wp_enqueue_scripts`, once per request, before `the_content`.
- `apply_filters('Crouton_post_content', string $post_content)` — one arg, no post ID; raw saved content of `get_post(get_the_ID())`. Return string. Used for scanning only; never written back, so our own shortcode handler must still emit `[bmlt_tabs]` via do_shortcode.
- Detection: `get_shortcode_regex([bmlt_tabs, bmlt_map, crouton_map, crouton_tabs, bmlt_handlebar, init_crouton])`. No match → no crouton assets.
- Only the first match (source order) starts (TP:197-212).
- `?meeting-id=` set → first match rewritten to `bmlt_handlebar` with **empty attributes**; `handlebarFooterScript()` config is only `custom_query=&meeting_ids[]=<id>` (TP:176-179, 351-362). Shortcode attrs (incl. root_server) are discarded on the details view.

## crouton_configuration (TP:554)
- Single-arg array filter; must return the full array. Fires on every `getCroutonJsConfig()` incl. the `?croutonjs-emitter=` path on plugins_loaded (no post context) — scope by `get_the_ID()` / queried object and bail otherwise.
- Order inside getCroutonJsConfig: shortcode_atts → URL override loop (`$params[$k] = $_GET[$k] ?? $v`, raw, any key) → custom_query via getCustomQuery → extra_meetings → `force_rootserver_in_querystring = $params['root_server'] !== $options['root_server']` (TP:547) → filter. Filter wins.
- Keys: root_server, service_body (array), service_body_parent, recurse_service_bodies, custom_query, extra_meetings (array), meeting_data_template, meeting_details_href (filled with current URI when blank), virtual_meeting_details_href, force_rootserver_in_querystring, language, time_format, …
- `extra_meetings = []` is safe (JS checks length).
- If the filter changes root_server, also set force_rootserver_in_querystring (computed before the filter).

## custom_query
- JS (core.js:229-231): if `custom_query != null`, URL = GetSearchResults + custom_query + sort_keys; services/recursive skipped. Must start with `&`.
- Empty string ≠ null → whole-server query. Never emit `custom_query=""`.
- `%5B%5D` → `[]` decoded only in PHP for the shortcode attribute path (TO:102). `?custom_query=` (TO:99-100, sanitize_text_field) beats the attribute.
- Blank attribute falls back to the saved site-wide custom_query option (TO:103).
- extra_meetings appended to custom_query results (core.js:168-173).

## Admin menu
- `add_menu_page('Meeting Lists', …, cap, 'bmlt-enabled-crouton', '', icon)` then `do_action('BmltEnabled_Submenu', 'bmlt-enabled-crouton')` (TA:110-131). Cap `manage_options` (fallback manage_crouton). Icon filter `BmltEnabled_IconSVG`.
- Add ours: `add_action('BmltEnabled_Submenu', fn($parent) => add_submenu_page($parent, 'New Meetings', 'New Meetings', 'manage_options', 'new-meetings-bmlt', $cb))`, registered before admin_menu.
- Without crouton nothing fires the action. Proposed (untested): admin_menu @20, if `!did_action('BmltEnabled_Submenu')` create the same parent slug and fire the action ourselves; or fall back to add_options_page. No other plugin in ref/ uses BmltEnabled_Submenu.

## Options (bmlt_tabs_options, TO:11)
- root_server normalised on save and load: `untrailingslashit(preg_replace('/^(.*)\/(.*php)$/','$1',…))` (TO:94,123). **Shortcode attribute is not normalised** — strip trailing slash/`*.php` ourselves before writing the attribute and before comparing, or JS builds `//client_interface` and force_rootserver fires falsely.
- meeting_details_href / virtual_meeting_details_href default '' (blank = current page at runtime).
- Saved service bodies key: `service_bodies` = array of "name,id,parent_id" strings. service_body / service_body_parent are shortcode-only.
- recurse_service_bodies default '0'. service_body_parent forces recursion; service_body recurses only if saved flag is 1; no attribute → saved bodies, forced recursion only if exactly one saved body with parent '0'.

## Details links (core.js:683-688, 777-788)
- Base meeting_details_href; virtual_meeting_details_href only if `venue_type === 2` and set (hybrid uses normal).
- Separator from meeting_details_href's `?` only. Suffix `meeting-id=<id>&language=…&time_format=…` + `&root_server=<enc>` when forced.
- For our widget links: pick separator from the href actually used; add root_server when our effective (normalised) server differs from crouton's saved one.

## select2
- Crouton enqueues `select2` (4.0.13) only on its own admin page. Ship our own copy under a distinct handle (e.g. `new-meetings-select2`).

## Detecting crouton
- `class_exists('Crouton\Controller')` from plugins_loaded on. (Don't use TablePublic/TableAdmin.) Hooks can be added unconditionally — inert without crouton.

## Spec corrections suggested by this survey
1. Normalise root_server (strip trailing slash / *.php) before writing `[bmlt_tabs root_server=…]` and before comparing with crouton's.
2. On `?meeting-id=` views crouton drops shortcode attrs; don't reset root_server to crouton's server there — the details link must carry `&root_server=` when ours differs.
3. Details link separator from the href actually used; virtual = venue_type 2 only.
4. Never emit an empty custom_query (blank → site-wide saved custom_query; "" in JS → whole server).
