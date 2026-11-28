# **BMLT New Meetings Plugin — Spec**

Nov 2, 2026

## **Overview**

**New Meetings BMLT** shows meetings first published in the last N days (default 30\) for any service body, as a widget, a full page, and optionally a "New" badge in crouton. It reads only the public BMLT Semantic API, so it works with any root server that keeps a change log (not one in aggregator mode) and needs no credentials.

* **Who it's for:** regional and area site maintainers who want to announce new meetings without hand-maintaining a list.  
* **Test data:** fixtures captured from a public BMLT root server, https\://bmlt.wszf.org/main\_server/ (the fixture server), service body 1155 with child area 1163.  
* **Goal:** submit to bmlt-enabled, so it follows their naming, layout, coding standard and release pipeline (see Conventions).

## **What counts as "new"**

A meeting is new if it is currently published and its **first publish date** falls within the window (default 30 days). The first publish date comes from the server's change log (GetChanges), whose records carry change\_type plus before/after snapshots that include published ("0"/"1").

**First-publish events** (from GetChanges with start\_date \= today − window − 1 day, because the server's days are UTC, and service\_body\_id \= the query body: the nearest ancestor of type RS, or the body itself if it is an RS or has no RS ancestor. On the fixture server, 1163 → 1155, not the zone (body 1), whose 30-day log is 820 KB against 32 KB for 1155\. The server accepts only one ID, always includes child bodies, and files each change under the body the meeting was in after that change, so a move is filed under the new body):

| Event | change\_type | before.published | after.published |
| :---- | :---- | :---- | :---- |
| Created published | comdef\_change\_type\_new | (none) | 1 |
| Published later | comdef\_change\_type\_change | 0 | 1 |

Created-unpublished records (new, after \= 0\) are ignored until a later 0 → 1 change.

**Algorithm**

1. Fetch change records for the window; keep only the two events above, filtering on date\_int for the exact window. The first-publish date \= that record's date\_int.  
2. Evaluate each candidate event on its own. For each 0 → 1 event, and each created-published event whose ID is below the earliest new ID (a defensive check for restores, see Change-log cap), fetch GetChanges\&meeting\_id=\<id\>\&start\_date=\<publish date − dormancy period\> (default 12 months) and ignore records at or after the publish record, comparing change\_id, not date\_int (the fixture server has 2,319 same-second pairs of records for one meeting). If any remaining record shows the meeting published (before or after published \= 1), it is a **republish** → discard that event, not the meeting. A meeting unpublished longer than the dormancy period, or never published before, counts as new. If that history is truncated and shows no publish, count it as new only if its ID is at or above the earliest new ID. A meeting's first-publish date is its earliest event that passes this step. On the fixture server, 32 meetings have two or more candidate events within 30 days, and 18 were created published, then unpublished and republished within 30 days.  
3. Confirm candidates with one GetSearchResults\&meeting\_ids\[\]=… call: keep only meetings it returns (its default is published only, so still published and not deleted; never pass advanced\_published here) whose current service\_body\_bigint is one of the configured bodies, with their children if recursive. Display fields come from this response, not from json\_data.after, where protected fields such as contact details come back as \*\*\*\*\*\*\*\* and formats are keys.  
4. Add meetings with truncated histories whose ID is at or above the earliest new ID, once step 3 confirms them (see Change-log cap).  
5. Sort by first-publish date, newest first.

**Edge cases**

* Meetings that predate the change log, or whose history was migrated incompletely from the legacy server, can't be proven "first" publishes. Accepted limitation: on a server with patchy history, such a meeting could show as new again after a republish.  
* comdef\_change\_type\_rollback exists only in legacy records (the fixture server has none); treat it like change.  
* Duplicate entries show twice. Meetings 21479 and 21480 (Hang in There, Golden Hill, weekday 4 at 9:00, created three minutes apart on Nov 9, 2026 Pacific, Nov 10 UTC) appear to be one meeting entered twice. Fix these in BMLT; v1 does nothing special.  
* Reassigned meetings: the change log files each change under the body the meeting was in after that change, so an area-level query misses a publish that happened before a move (tested: meeting 19116's records from before its move from 1163 to 1158 appear only in 1163's query). Querying the region-level query body and filtering on the current service\_body\_bigint in step 3 makes a meeting first published in area A and moved to area B show in B's widget, not A's. A meeting moved in from outside the region is not covered.  
* **Aggregator root servers:** a server whose GetServerInfo reports aggregator\_mode\_enabled writes no change records (MeetingRepository skips saveChange), so GetChanges returns \[\] (tested on aggregator.bmltenabled.org). Show an admin notice, and have shortcodes show empty\_text.  
* **Database time zone:** date\_int assumes the root server's database session is UTC. bmlt-server doesn't set it (config/database.php has no timezone); the fixture server's activity pattern fits UTC, with the quietest hours at 08:00–11:00 UTC.

**Change-log cap**

Root servers can keep only the last N changes per meeting. GetServerInfo reports N as changesPerMeeting (0 means unlimited). The fixture server (bmlt.wszf.org) keeps 5, and 171 of the 665 region meetings in its log are at the cap. Once a meeting has five newer changes, its creation or first-publish record is deleted. Meeting 21028 shows how: it was created in January 2026 and edited four times in two days, which kept its creation record (five records in all); its deletion on Jan 24 pruned it. In this region the rule rarely fires: replaying every daily 30-day window since 2024 against today's log, it applies to one meeting, 21028, which was already deleted. 33 of the 107 region meetings created since 2024 have lost their creation record, but for those that can be checked it happened after their first 30 days.

* **Truncated history:** a meeting whose records in the window response number exactly changesPerMeeting, with no comdef\_change\_type\_new record among them, may have lost earlier records.  
* **Earliest new ID:** BMLT assigns meeting IDs in increasing order, and a restored meeting keeps its old ID, so a meeting whose ID is above the highest ID that existed on the window's first day was created inside the window. Tested on the fixture server's change log since January 2024 (31 thirty-day windows, 1,248 creations): no meeting created before a window had an ID above that window's boundary.  
* **ID watermark (stored):** each refresh records the highest meeting ID it sees, from GetSearchResults\&services=…\&recursive=1\&advanced\_published=0\&data\_field\_key=id\_bigint (575 IDs for 1155, against 379 without advanced\_published=0, which is public and adds unpublished meetings) and the window's change records, in the option new\_meetings\_state, keyed by root server and UTC date. One entry per day, never decreasing, kept for the longest days value any shortcode has used plus a week (store that value in the state). Changing the root server in Settings clears that server's entries. The earliest new ID for a window starting on UTC day D is the entry for D − 1, plus 1\.  
* **Bootstrap:** when there is no entry for D − 1 (first run, or no refresh for a while), compute it from one whole-server GetChanges\&start\_date=\<D − 30\>\&end\_date=\<D − 1\> call, with no service\_body\_id (about 0.8 MB and 0.5 s on the fixture server), and save the result as the entry for D − 1, so it runs once a day rather than on every refresh. end\_date is required: without it the call runs to today, the boundary becomes today's highest ID, and the truncated-history rule silently never fires. end\_date covers its whole UTC day, through 23:59:59. A region-only call is not enough: across the same windows it gave 81 false positives, because too few region meetings change in a month. Keep the range bounded; an unbounded whole-server query since 2024 returned HTTP 500\.  
* **Rules:** a truncated meeting with an ID at or above the earliest new ID is new if step 3 confirms it, and its first-publish date is the earlier of its oldest surviving record and the first watermark entry that reaches its ID. A truncated meeting with a lower ID existed before the window and its publish date is unknown, so it is not new. Accepted limitation: a meeting whose 0 → 1 record has four or more later changes has lost the history before it, so the ID rule alone decides, and a low ID counts as not new. That covers meetings created unpublished long ago and dormant meetings republished after the dormancy period; 15 of the region's 56 surviving 0 → 1 events have no surviving history before them. With five or more later changes, the 0 → 1 record itself is gone.  
* **Restores:** The fixture server has 684 restores since 2024, all restored unpublished by Server Administrator bulk jobs that deleted them again within minutes. bmlt-server 4.x has no restore feature, and the legacy admin's restore always restored meetings unpublished. A restore writes a comdef\_change\_type\_new record with the old ID, so step 2's check of created-published records below the earliest new ID is a cheap defensive check, not a case seen on the fixture server.

## **Data source and caching**

The list is computed in PHP when a page renders and cached in a transient. The only other stored data is one option, new\_meetings\_state (see Change-log cap).

**API calls** (all {root}/client\_interface/json/?switcher=…, via wp\_safe\_remote\_get; other bmlt-enabled plugins use wp\_remote\_get):

| Call | Purpose | When |
| :---- | :---- | :---- |
| GetChanges\&start\_date=…\&service\_body\_id=… | Candidate first-publish events; one call on the query body | Each refresh |
| GetChanges\&meeting\_id=… | Republish check for 0 → 1 candidates and restores | Per candidate event, cached by change\_id until the meeting leaves the window |
| GetSearchResults\&meeting\_ids\[\]=… | Confirm candidates (still published, current service body) and get display fields. A second, ID-only call (\&services=…\&recursive=1\&advanced\_published=0\&data\_field\_key=id\_bigint) updates the ID watermark | Each refresh |
| GetServiceBodies, GetServerInfo | Service body dropdown and area names; changesPerMeeting (change-log cap); aggregator\_mode\_enabled | Settings page; daily |

**Caching**

* Each shortcode computes its list on view from (root server, services, recursive, days, dormancy) and caches it in a transient (default 1 hour, configurable).  
* Republish-check lookups (GetChanges\&meeting\_id=…) are cached per change\_id and root server until the meeting leaves the window, since the history before a publish date doesn't change. Measured on the fixture server: about 85 ms per lookup, and 154 ms and 32 KB for the region's 30-day window.  
* **Failure handling:** every call sets an explicit 5 s timeout (upcoming-meetings-bmlt uses 300 s). A refresh stops at the first failed call and succeeds only if every call succeeds; never cache or save a partial list as the last good list, and leave the watermark unchanged. After a failure, store a failure transient (10 minutes); while it exists, show the last good list, kept in new\_meetings\_state because the list transient may already have expired, and don't call the server. With no last good list, show the empty text. Log the error either way. Without this, a root-server outage adds at least 5 s to every page view that shows the widget (tested: WordPress waits 5.0 s, then cURL error 28).  
* **One refresh at a time:** take a short lock transient before refreshing; other requests serve the last good list. Re-read new\_meetings\_state just before writing it, and merge into it rather than overwriting (tested: two refreshes that each read the option and then wrote it lost one write).

**Stored state:** the settings, the transients and one option, new\_meetings\_state, and no WP-Cron. Other bmlt-enabled plugins store nothing beyond settings; this plugin needs the ID watermark because of the change-log cap. Deactivating leaves all of it in place (tested); uninstall.php deletes it, and transient names use the new\_meetings\_ prefix so they can be found. Match the prefix with \$wpdb-\>esc\_like(), because \_ is a LIKE wildcard (tested: the unescaped pattern matched another plugin's option). On multisite, loop over sites; transients held in an object cache can't be listed and simply expire.

## **Settings**

Settings set site-wide defaults; every value can be overridden per shortcode. The page lives under the **Meeting Lists** admin menu that crouton creates (see Conventions), stored in one option, new\_meetings\_options.

| Setting | Default | Notes |
| :---- | :---- | :---- |
| Root server | (blank, admin notice until set) | e.g. https\://example.org/main\_server/ |
| Service body | (none) | Searchable dropdown (select2, as crouton's admin uses) listing name \+ ID, from GetServiceBodies, e.g. 12 |
| Include child bodies | on | GetChanges always includes child bodies; when off, results are filtered to the listed bodies |
| New window (days) | 30 | Days after first publish a meeting stays new |
| Dormancy period (months) | 12 | A republish after this long unpublished counts as new |
| Max meetings in widget | 5 | 0 \= all |
| New meetings page | (none) | Page picker; the widget's "See all" link points here |
| Cache duration | 1 hour | Transient lifetime |
| Badge text | New | Used by widget, page and crouton badge |
| Crouton integration | off | Post-v1: enables badge (and filter, if available) |
| Custom CSS | (blank) | Sanitized on save: reject any \<, or use wp\_strip\_all\_tags. Not upcoming-meetings-bmlt's pattern, which saves raw \$\_POST and prints it unescaped |

A **Refresh now** button clears the transient and recomputes, and a read-only panel shows the last refresh time, meetings found and the last error, which helps when checking results against the change log.

## **Widget**

The widget is the \[new\_meetings\] shortcode in compact mode, placed in a Shortcode widget or block. That matches how upcoming-meetings-bmlt and temporary-closures-bmlt ship widgets, rather than a WP\_Widget class. Regional vs. area is just the services value.

\[new\_meetings services="12"\]                 // region, includes areas  
\[new\_meetings services="34" display="compact" limit="3"\]   // one area  
**Shortcode attributes** (any omitted attribute falls back to Settings)

| Attribute | Example | Meaning |
| :---- | :---- | :---- |
| root\_server | https\://example.org/main\_server/ | Override root server. Fetched with wp\_safe\_remote\_get, which refuses private and loopback addresses and allows only ports 80, 443 and 8080 and IPv4 hosts (filters: http\_allowed\_safe\_ports, http\_request\_host\_is\_external) |
| services | 12 or 12,34 | Service body IDs; service\_body (crouton's name) accepted as an alias. GetChanges takes one ID, so the plugin queries their query body (see What counts as "new") |
| recursive | 1 | Include child bodies |
| days | 30 | New window |
| limit | 5 | Max meetings shown |
| display | compact / full | Widget vs. page layout |
| show\_area | 1 | Show the area name on each meeting |
| empty\_text | No new meetings this month | Text when the list is empty |
| more\_link | /new-meetings/ | Override the global New meetings page link, e.g. an area-specific page on a regional site |

**Compact layout:** meeting name, weekday \+ time, city (or "Virtual"), and "New since Oct 14", in the site time zone (wp\_timezone()); window math stays in UTC. Works without crouton. Each name links to the meeting's details page: crouton's meeting\_details\_href (or virtual\_meeting\_details\_href for virtual meetings) from bmlt\_tabs\_options, plus ?meeting-id=\<id\>. If those are blank, the link is the New meetings page plus ?meeting-id=\<id\>. Use & instead of ? when meeting\_details\_href already contains ?, and add \&root\_server=… when the shortcode's server differs from crouton's, as crouton does. Without crouton, there is no link.

**Custom templates:** an optional setting holds an HTML template for the compact widget with {{field}} placeholders, crouton-style ({{meeting\_name}}, {{weekday}}, {{start\_time}}, {{location\_municipality}}, {{new\_since}}, or any BMLT field key). Blank \= built-in layout. Rendered server-side with simple, escaped token replacement, so no Handlebars library is needed. Substitute tokens with escaped values (esc\_url for links such as virtual\_meeting\_link, esc\_html elsewhere, and esc\_url for any token inside href or src), then run the result through wp\_kses\_post. Running kses on the template before substitution is not enough (tested: \<a href="{{comments}}"\> survives kses, and esc\_html leaves a javascript: URL intact). Custom CSS is sanitized on save instead of having \</style\> stripped once, which \</sty\</style\>le\> gets past (tested).

## **New meetings page**

With crouton active, the page renders **crouton** limited to the new meetings, so it looks and behaves like every other crouton page on the site (details pages, map, filters). Crouton sets itself up by scanning the saved page content for \[bmlt\_tabs\] before the page renders, so a \[bmlt\_tabs\] produced by do\_shortcode is never seen (tested: no crouton script or settings on the page). Instead, the plugin hooks the Crouton\_post\_content filter and swaps \[new\_meetings\] for \[bmlt\_tabs custom\_query="…"\] in the content crouton scans; its own shortcode returns do\_shortcode() of the same \[bmlt\_tabs\] tag, so crouton renders its own details view when ?meeting-id= is present (tested: hand-copied markup leaves no \<bmlt-handlebar\> tag, so the details page is blank).

\[new\_meetings services="12" display="full"\]  
// crouton scans: \[bmlt\_tabs root\_server="…" custom\_query="\&meeting\_ids%5B%5D=101\&meeting\_ids%5B%5D=205…"\]

* **No new meetings:** show empty\_text as a notice at the top (default "No new meetings in the last 30 days"), then the regular crouton meeting finder for the configured service body, written as service\_body\_parent="…" or with no attribute so crouton's settings apply, never service\_body="…", which leaves out child bodies under crouton's defaults (tested), so visitors always find a meeting. Never pass an empty custom\_query.  
* **Crouton options:** extra attributes on \[new\_meetings\] pass through to crouton (e.g. has\_areas, view\_by) by adding them to the \[bmlt\_tabs\] written in Crouton\_post\_content, since that is where crouton reads them.  
* **Encode the brackets:** write meeting\_ids%5B%5D, never meeting\_ids\[\]. A \] inside a shortcode attribute ends the shortcode, so crouton gets no custom\_query and lists every meeting in the service body (tested). Crouton turns %5B%5D back into \[\].  
* **Re-set the query in crouton\_configuration:** on this page only, set custom\_query again and clear extra\_meetings. Otherwise a visitor's ?custom\_query= in the URL replaces the list, and crouton's site-wide extra meetings are added to it (both tested). Skip this when ?meeting-id= is present: crouton's details view sets its own custom\_query, and resetting it shows the first new meeting instead of the one clicked (tested). Also set root\_server back to the configured server, because crouton lets ?root\_server= in the URL replace it (tested).  
* **"New since" date:** crouton sorts by weekday and time, so the date shows via the crouton badge (Crouton integration) rather than ordering.  
* **Crouton is optional:** the widget and a built-in list (display="full" without crouton shows the compact layout with no limit) work without it; the crouton page and the badge need it. No Requires Plugins header; an admin notice says what crouton adds when it isn't active. If Crouton\_post\_content didn't swap the tag (the shortcode is in a widget or template part, not the post content), fall back to the built-in list rather than crouton's placeholder. Crouton starts only the first crouton shortcode on a page.

Verified: crouton's custom\_query replaces its services query (crouton-core.js sends custom\_query instead of the service bodies when it is set), and GetSearchResults\&meeting\_ids\[\]=… returns only those meetings. A 30-day window on the fixture server had 5 candidates in November 2026, far under URL length limits.

## **Crouton integration (post-v1)**

Post-v1: not in the first release, which ships the widget and page only. The badge is doable without changing crouton; a "New meetings" filter dropdown most likely needs a small crouton PR.

**What crouton exposes today** (from the crouton source)

* PHP filter crouton\_configuration: every crouton config value passes through it just before it's sent to the page.  
* Handlebars templates, including meeting\_data\_template and metadata\_template, which admins can also edit in crouton's settings.  
* A global crouton\_Handlebars instance, so other scripts can register helpers.  
* Placeholder helpers startup and enrich that do nothing by default; they're only called on the single-meeting details view.  
* Filter dropdowns are a fixed built-in list (has\_cities, has\_formats, …); the "next 24 hours" filter works by tagging each row with a data attribute.

**Badge (no crouton change)**

1. When crouton integration is on, enqueue a small script after crouton that registers a helper, e.g. crouton\_Handlebars.registerHelper('isNewMeeting', id \=\> newIds.includes(String(id))), with newIds printed from the cached list.  
2. Through crouton\_configuration, prepend to meeting\_data\_template: {{\#if (isNewMeeting this.id\_bigint)}}\<span class="bmlt-new-badge"\>New\</span\>{{/if}}. An empty meeting\_data\_template means crouton's default template, so prepending to the empty string replaces the whole row with the badge (tested against crouton's setConfig). When it is empty, prepend to croutonDefaultTemplates.meeting\_data\_template in JS instead.  
3. If the site has a customized template, skip the automatic prepend and show the snippet in Settings for the admin to paste.

**Filter (needs crouton)**

* Option A, preferred: a PR to crouton adding a generic hook for extra row flags and dropdowns, modeled on the next-24-hours filter, which this plugin then uses. Discuss with crouton maintainers before building.  
* Option B, no PR: link to the New meetings page instead of filtering in place.

## **BMLT ecosystem conventions**

Modeled on [upcoming-meetings-bmlt](https://github.com/bmlt-enabled/upcoming-meetings-bmlt), the closest existing plugin, with [temporary-closures-bmlt](https://github.com/bmlt-enabled/temporary-closures-bmlt) and [crouton](https://github.com/bmlt-enabled/crouton) as references.

| Area | Convention | For this plugin |
| :---- | :---- | :---- |
| Name | "\<Feature\> BMLT", slug \<feature\>-bmlt | New Meetings BMLT, new-meetings-bmlt |
| Main file | \<slug\>.php header with Contributors incl. bmltenabled; direct-access guard | new-meetings-bmlt.php |
| Code | PSR-4-style autoloader for src/, namespace per plugin, singleton main class hooked on init | NewMeetings\\ → src/Settings.php, src/Shortcode.php, src/ChangeLog.php, src/Helpers.php |
| Shortcode | snake\_case, flat attributes with defaults from settings | \[new\_meetings\] |
| Settings | one array option, nonce-checked form, sanitized fields, admin notice if root server missing | new\_meetings\_options |
| Admin menu | crouton creates a **Meeting Lists** menu and fires the BmltEnabled\_Submenu action (create the menu if crouton hasn't); upcoming-meetings-bmlt and temporary-closures-bmlt use Settings (add\_options\_page) | submenu "New Meetings" |
| HTTP | wp\_remote\_get with a plugin-identifying User-Agent | wp\_safe\_remote\_get, \+NewMeetingsBMLT. With wp\_remote\_get, a Contributor's draft preview using root\_server made the server fetch an internal address (tested). |
| Lint | .phpcs.xml with PSR-12 \+ PSR-1, make lint / make lint-fix | same file |
| Tests | PHPUnit 9 \+ wp-phpunit in Docker (make test) | change-log parsing, republish check, window math; saved fixtures for restores, moved meetings, truncated histories, duplicate entries, UTC day boundaries, an aggregator server, a meeting with several publish events and the bootstrap end\_date boundary; an end-to-end test that the New meetings page with ?meeting-id= shows the meeting that was clicked |
| Dev env | Dockerfile \+ docker-compose.yml, make dev | same |
| CI | GitHub Actions: pull-requests.yml, latest.yml, release.yml (lint, tests on PHP 8.3–8.5, zip, GitHub release) | same three workflows |
| Release | tag push → bmlt-wordpress-deploy script publishes to wordpress.org SVN | needs bmlt-enabled to add the repo and secrets |
| Docs | readme.txt (WordPress.org format), CONTRIBUTING.md, GPLv2+ in readme | same, plus a sentence on what is fetched from the root server (see Open questions) |
| Requirements | Requires PHP 8.0 (CI tests 8.3–8.5) and Requires at least 4.0 (upcoming-meetings-bmlt); no Requires Plugins header | Requires PHP 8.0 and WordPress 6.5; crouton optional. Either add PHP 8.0 to CI or match the siblings knowingly |

## **Open questions and next steps**

**Open questions**

* Resolved: bmlt.wszf.org's change history goes back to June 2020, and anonymous GetChanges calls do return unpublished records (after.published \= 0). The server keeps only the last 5 changes per meeting, though, so the republish check also needs the Change-log cap rules.  
* Decided: no bmlt-server PR; the plugin builds on what root servers already provide. Background: bmlt-server stores no created or first-published date. comdef\_meetings\_main has no timestamp columns and the Meeting model sets \$timestamps \= false, so the change log is the only record. Options considered and set aside: exempt comdef\_change\_type\_new records and first 0 → 1 records from changesPerMeeting pruning (a small change in MeetingRepository::saveChange), or add a first-published column that GetSearchResults returns. Either would help only on root servers that upgrade.  
* readme disclosure: crouton, bread, upcoming-meetings-bmlt and temporary-closures-bmlt have no External services section; each says in its Description or Installation section that it reads from a root server the admin enters. The guidelines require a service to be documented in the readme but don't say how that applies when the admin enters the address. Plan: do what the other plugins do, plus one sentence on what is fetched, and add a full section if the reviewer asks.  
* Should a meeting that moves to a new time or location count as new? Current spec: no.  
* Badge on crouton only, or also on bread printed lists? Current spec: crouton only.  
* Name and slug: confirm "New Meetings BMLT" with bmlt-enabled before publishing.

**Next steps**

* ☐ Scaffold the repo from upcoming-meetings-bmlt's layout (Makefile, .phpcs.xml, Docker, workflows)  
* ☐ Build ChangeLog (algorithm above) with unit tests on saved GetChanges JSON from 1155  
* ☐ ID watermark (new\_meetings\_state) and the truncated-history fallback, with fixtures from the fixture server  
* ☐ Shortcode compact \+ full layouts, settings page under Meeting Lists  
* ☐ Page hooks (Crouton\_post\_content, crouton\_configuration) and the built-in list for sites without crouton  
* ☐ Post-v1: crouton badge prototype on a staging WordPress site  
* ☐ readme.txt, screenshots, first tagged release

## **Sources**

* [bmlt-enabled/bmlt-server](https://github.com/bmlt-enabled/bmlt-server): change types (src/app/Models/Change.php), change record format (MeetingChangeResource.php); GetChanges filtering (ChangeRepository.php), change pruning in saveChange (MeetingRepository.php), meeting table schema (database/migrations)  
* [bmlt-enabled/upcoming-meetings-bmlt](https://github.com/bmlt-enabled/upcoming-meetings-bmlt): layout, Makefile, .phpcs.xml, workflows  
* [WordPress.org Detailed Plugin Guidelines](https://developer.wordpress.org/plugins/wordpress-org/detailed-plugin-guidelines/) and [Review Checklist](https://make.wordpress.org/plugins/handbook/performing-reviews/review-checklist/): readme rules for services  
* [bmlt-enabled/temporary-closures-bmlt](https://github.com/bmlt-enabled/temporary-closures-bmlt): shortcode/widget pattern  
* [bmlt-enabled/crouton](https://github.com/bmlt-enabled/crouton): crouton\_configuration filter, BmltEnabled\_Submenu menu, Handlebars templates and dropdowns; Crouton\_post\_content and the page scan (public/TablePublic.php), setConfig (croutonjs/src/js/crouton-core.js)