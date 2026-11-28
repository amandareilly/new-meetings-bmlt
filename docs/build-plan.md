# New Meetings BMLT: Build Plan

Nov 14, 2026 · plan for v1 of `new-meetings-bmlt`, written before any code.

**Sources of truth.** Behavior comes from `docs/spec.md` (cited as *spec §Section*). Conventions come from `docs/research/scaffold.md`, crouton behavior from `docs/research/crouton.md`, API shapes from `docs/research/server-api.md`. Facts this plan depends on were re-checked in the cloned repos and are cited as `repo:path:line`. **UM** is `upcoming-meetings-bmlt` @555c7e8, **crouton** is @8721f73 (v4.3.6), **server** is `bmlt-server` @a5d91be, **WP** is wordpress-develop trunk.

---

## 1. Summary and scope

New Meetings BMLT lists meetings whose **first publish date** (from the root server's change log) falls within the last N days. It ships a compact widget (`[new_meetings]` in a Shortcode block), a full page that renders crouton limited to those meetings, and a built-in list for sites without crouton. It uses only the public Semantic API, with no credentials and no WP-Cron.

| In v1 | Post-v1 (explicitly out) |
|---|---|
| `[new_meetings]` compact and full layouts, custom compact template, custom CSS | Crouton "New" badge (Handlebars helper and template prepend) |
| Change-log algorithm: steps 1–5, republish check, change-log cap rules, ID watermark, bootstrap | "New meetings" filter dropdown in crouton (needs a crouton PR) |
| Caching, failure transient, last good list, single-refresh lock, merge-on-write state | Hide/exclude list |
| Settings page under **Meeting Lists**: select2 body picker, Refresh now, status panel | Permissions beyond `manage_options` |
| Crouton page: `Crouton_post_content` swap, `crouton_configuration` resets, empty state, fallback | bmlt-server changes (no PR) |
| Admin notices: root server missing, aggregator server, crouton inactive | bread badge; "moved/retimed counts as new" |
| `uninstall.php`, readme.txt, screenshots, CI, release workflow (secrets as placeholders) | Background refresh (serve stale, refresh after response) |

Decided (not reopened): no hide list; only site admins (`manage_options`) change settings; no bmlt-server PR; crouton optional (widget and built-in list work without it, the crouton page needs it, the badge is post-v1); one stored option `new_meetings_state` holds the watermark and last good lists; no WP-Cron.

---

## 2. Architecture

### 2.1 Layering rules

1. **`src/Core/` is pure PHP 8.0.** No WordPress functions, no globals, no local-time calls. All algorithm code (parsing, events, republish logic, window math, watermark, truncation, merge, orchestration) lives here and runs under plain PHPUnit. `bin/check-core-purity.sh`, run by `make lint`, fails on any of these in `src/Core`: WordPress calls (`wp_*`, `get_option`, `*_transient`, `add_action`/`add_filter`/`apply_filters`/`do_action`, `esc_*`, `__(`, `is_admin`, `$wpdb`, `$_GET`/`$_POST`/`$_SERVER`), `time(`, `date(`, `mktime(`, `strtotime(`, `date_default_timezone_*`, and `new DateTime*(` without an explicit `new \DateTimeZone('UTC')`. Use `Clock::now()`, `gmdate()` and UTC-explicit `DateTimeImmutable`.
2. **`src/Contracts/`** holds small interfaces (ports) that Core depends on: `ApiClient`, `Cache`, `Lock`, `StateStore`, `Clock`, `Logger`.
3. **`src/Wp/`** holds thin adapters that implement those ports with WordPress: `wp_safe_remote_get`, transients, `$wpdb`, options.
4. **`src/` top level** holds the WordPress-facing UI: settings, shortcode, rendering, crouton bridge.
5. **PHP 8.0 compatibility:** no enums, `readonly`, `never`, first-class callables, `new` in initializers, or `array_is_list`. Constructor promotion, union types, `mixed`, `match` and nullsafe are fine. Use class constants instead of enums.

### 2.2 File tree

```
new-meetings-bmlt/
├─ new-meetings-bmlt.php          # header, ABSPATH guard, require src/autoload.php, global singleton NewMeetingsBmlt
├─ uninstall.php                  # WP_UNINSTALL_PLUGIN guard, require src/autoload.php, Uninstaller::run()
├─ index.php  readme.txt  license.txt  CONTRIBUTING.md
├─ composer.json  composer.lock  .phpcs.xml  phpunit.xml  phpunit-unit.xml
├─ Makefile  Dockerfile  Dockerfile.test  docker-compose.yml  docker-compose.test.yml
├─ .editorconfig .gitattributes .gitignore .dockerignore
├─ .github/workflows/{pull-requests,latest,release}.yml
├─ assets/                        # wp.org banner/icon/screenshots (export-ignored)
├─ bin/
│  ├─ install-wp-tests.sh         # from UM
│  ├─ install-test-plugins.sh     # downloads crouton 4.3.6 zip for the crouton test group
│  ├─ capture-fixtures.sh         # §5.3, run on your machine
│  ├─ build-fixtures.php          # derives hand-built fixtures from captured ones (§5.2)
│  ├─ acceptance.sh               # M9 staging checks (curl + grep)
│  ├─ first-session.sh            # §7.3, run once with bash
│  └─ check-core-purity.sh
├─ css/new-meetings.css   css/select2.min.css
├─ js/new-meetings-admin.js   js/select2.min.js   # select2 4.0.13, own handle
├─ templates/compact-item.php  templates/settings-page.php  templates/status-panel.php
├─ src/
│  ├─ autoload.php                # spl_autoload_register for NewMeetings\ → src/ (no WP calls)
│  ├─ Contracts/{ApiClient,Cache,Lock,StateStore,Clock,Logger}.php
│  ├─ Core/{ApiException,InvalidResponse,RefreshFailed}.php
│  ├─ Core/{Url,Query,Atts,Window,ChangeRecord,CandidateEvent,ChangeLog,HistoryVerdict,
│  │        RepublishCheck,Truncation,Watermark,ServiceBodyTree,NewMeetingFinder,
│  │        NewMeeting,Confirmer,BmltApi,Refresher,RefreshResult,StateDelta,StateMerger,
│  │        ListService,ListResult,DetailsLink,BmltTabsTag}.php
│  ├─ Wp/{WpApiClient,TransientCache,TransientLock,OptionStateStore,SystemClock,ErrorLogLogger,
│  │      Services,Uninstaller}.php
│  ├─ Options.php  Settings.php  Shortcode.php  CroutonBridge.php  Crouton.php
│  └─ Render/{CompactList,Template}.php
└─ tests/
   ├─ Unit/bootstrap.php  Unit/*Test.php  Unit/Fakes/{FixtureApiClient,ArrayCache,MemoryLock,MemoryStateStore,FixedClock,NullLogger}.php
   ├─ Integration/*Test.php  Integration/Crouton/*Test.php   # WP_UnitTestCase
   ├─ Integration/Stubs/CroutonAdminStub.php                # fires BmltEnabled_Submenu like crouton's TableAdmin
   ├─ bootstrap.php  wp-tests-config.php                      # from UM
   └─ fixtures/{live/,derived/,expected/}
```

The spec's Conventions row names `src/ChangeLog.php` and `src/Helpers.php`. This plan puts ChangeLog at `src/Core/ChangeLog.php` and replaces Helpers with `Core\Url` plus the `Wp\` adapters. The namespace is still `NewMeetings\`. UM's autoloader closure moves from the main file to `src/autoload.php`, because the main file exits without `ABSPATH` and calls `add_action`, so the unit bootstrap and `uninstall.php` can't include it.

### 2.3 Classes (namespace `NewMeetings\`)

Value objects use constructor promotion with private properties and getters, because PHP 8.0 has no `readonly`. Arrays of objects are documented with `@return ChangeRecord[]`.

**Contracts**

| Interface | Methods |
|---|---|
| `Contracts\ApiClient` | `get(string $root, string $switcher, array $params): array` (throws `Core\ApiException`) |
| `Contracts\Cache` | `get(string $key): mixed` (null on miss), `set(string $key, mixed $value, int $ttl): void`, `delete(string $key): void` |
| `Contracts\Lock` | `acquire(string $key, int $ttl): bool`, `release(string $key): void` |
| `Contracts\StateStore` | `read(): array`, `mutate(callable $fn): array` (fn receives a fresh copy and returns the new state) |
| `Contracts\Clock` | `now(): int` |
| `Contracts\Logger` | `error(string $message, array $context = []): void` |

**Core (pure)**

| Class | Responsibility | Public API | Spec |
|---|---|---|---|
| `Core\Url` | Normalise roots exactly as crouton does, validate http(s) | `static normaliseRoot(string $u): string`, `static isHttpUrl(string $u): bool` | Delta C1 |
| `Core\Query` | One list request; cache keys | `__construct(string $root, array $services, bool $recursive, int $days, int $dormancyMonths)`, `key(): string` (16 hex of md5 of canonical JSON; services sorted and deduped first), `rootKey(): string` (12 hex), getters | §Caching |
| `Core\Atts` | Parse and clamp shortcode attributes against options | `static parse(array $atts, array $options): self`; getters `query(): Query`, `display(): string`, `limit(): int`, `showArea(): bool`, `emptyText(): string`, `moreLink(): string`, `passthrough(): array` | §Shortcode attributes |
| `Core\Window` | UTC window math | `__construct(int $now, int $days)`, `start(): int`, `startDay(): string` (D), `changesStartDate(): string` (D−1), `boundaryDay(): string` (D−1), `bootstrapRange(): array` ([D−30, D−1]), `today(): string`, `static dormancyStartDate(int $publishTs, int $months): string` | §What counts as new, §Bootstrap |
| `Core\ChangeRecord` | One GetChanges record; casts strings at the boundary | `static fromArray(array $row): self`, `changeId(): int`, `meetingId(): int`, `dateInt(): int`, `type(): string`, `serviceBodyId(): int`, `beforePublished(): ?bool`, `afterPublished(): ?bool`, `isCreation(): bool` | §What counts as new, Delta S2, S5 |
| Value objects | `Core\CandidateEvent` (meetingId, changeId, dateInt, kind `KIND_CREATED`/`KIND_PUBLISHED_LATER`); `Core\HistoryVerdict` (publishedBefore, truncated); `Core\NewMeeting` (id, firstPublishTs, row, viaTruncation); `Core\RefreshResult` (meetings, delta, aggregator, diagnostics); `Core\StateDelta` (watermark observations, maxDays, last good, status); `Core\ListResult` (meetings, status `FRESH`/`CACHED`/`STALE`/`EMPTY_AFTER_FAILURE`/`LOCKED`/`AGGREGATOR`) | getters; `toArray()`/`fromArray()` where cached or stored | |
| `Core\ChangeLog` | Parse a response, find the two events, group by meeting | `static parse(array $json): array`, `static candidateEvents(array $records, int $windowStart): array`, `static byMeeting(array $records): array` | Algorithm 1; rollback = change |
| `Core\RepublishCheck` | Which events need a lookup; evaluate a history | `static needsLookup(CandidateEvent $e, int $earliestNewId): bool`, `static evaluate(array $history, CandidateEvent $e, int $cap): HistoryVerdict`, `static passes(HistoryVerdict $v, CandidateEvent $e, int $earliestNewId): bool` | Algorithm 2, §Restores |
| `Core\Truncation` | Flag meetings that may have lost earlier records | `static isTruncated(array $recordsForMeeting, int $cap): bool`, `static truncatedMeetingIds(array $byMeeting, int $cap): array` | §Change-log cap |
| `Core\Watermark` | Pure functions over `array<string day, int id>` | `static earliestNewId(array $e, string $boundaryDay): ?int`, `static firstDayReaching(array $e, int $id): ?string`, `static maxIdInRecords(array $records, ?int $untilTs = null): int`, `static maxIdInSearch(array $rows): int`, `static normalise(array $e): array` (never decreasing), `static prune(array $e, string $today, int $keepDays): array` | §ID watermark, §Earliest new ID |
| `Core\ServiceBodyTree` | Body hierarchy from GetServiceBodies | `static fromApi(array $rows): self`, `queryBodyFor(int $id): int`, `queryBodiesFor(array $ids): array`, `expand(array $ids, bool $recursive): array`, `name(int $id): string` | §What counts as new (query body), Algorithm 3 |
| `Core\NewMeetingFinder` | Combine events, verdicts, truncation and watermark into first-publish dates | `static firstPublishDates(array $events, array $verdicts, array $truncatedIds, array $byMeeting, int $earliestNewId, array $watermark): array` (meetingId to ts) | Algorithm 2 + 4, §Rules |
| `Core\Confirmer` | Step 3 filter and step 5 sort | `static confirm(array $rows, array $allowedBodyIds, array $firstPublish): array` | Algorithm 3, 5 |
| `Core\BmltApi` | Typed facade over `ApiClient`: builds params, validates shapes | `serverInfo(string $root): array` (`changesPerMeeting` int, `aggregator` bool, `version`), `serviceBodies(string $root): array`, `changes(string $root, array $params): array` (ChangeRecord[]), `searchByIds(string $root, array $ids): array` (throws `LogicException` on empty; chunks of 100 IDs per call, merged), `idsInBodies(string $root, array $bodyIds): array` (throws `LogicException` on empty: no services would dump every ID on the server) | §API calls |
| `Core\Refresher` | One refresh (§2.4). Reads state, returns a result and a delta, never writes. Rejects an empty root or empty services. Stops with `RefreshFailed('budget')` when the deadline passes; cached lookups make the next refresh resume | `__construct(BmltApi $api, Cache $cache, Clock $clock, int $budgetSeconds = 20)`, `refresh(Query $q, array $state): RefreshResult` (throws `RefreshFailed`) | Algorithm 1–5, §Bootstrap, §Failure handling |
| `Core\StateMerger` | Apply a delta to a freshly read state; prune; enforce caps | `static apply(array $fresh, StateDelta $d, string $today): array`, `static recordFailure(array $s, string $key, string $msg, int $ts): array`, `static clearServer(array $s, string $root): array` | §One refresh at a time |
| `Core\ListService` | Read path: memo → cache → failure gate → lock → refresh → last good | `__construct(Refresher $r, Cache $c, Lock $l, StateStore $s, Clock $clock, Logger $log, int $ttl, int $generation)`, `get(Query $q, bool $force = false): ListResult`; request memo is an instance property, not static | §Caching, §Failure handling |
| `Core\DetailsLink` | Details href rule | `static build(array $row, array $croutonOpts, ?string $pageUrl, string $effectiveRoot, bool $croutonActive): ?string` | §Compact layout, Deltas C1–C3 |
| `Core\BmltTabsTag` | Build the `[bmlt_tabs …]` text | `static customQuery(array $ids): string` (throws on empty), `static forList(string $root, array $ids, array $pass, bool $withRoot): string`, `static forFinder(string $root, array $services, array $pass, bool $withRoot): string` | §New meetings page, Delta C4 |

**WordPress side**

| Class | Responsibility | Public API |
|---|---|---|
| `Wp\WpApiClient` | `wp_safe_remote_get($url, ['timeout'=>5, 'user-agent'=>'Mozilla/5.0 (compatible) +NewMeetingsBMLT', 'limit_response_size'=>4 MB])`. Non-200, `WP_Error` or bad JSON throws `ApiException` | implements `ApiClient` |
| `Wp\TransientCache` | Prefixes `new_meetings_`; `get_transient` / `set_transient` | implements `Cache` |
| `Wp\TransientLock` | Lock transient `new_meetings_lock_{key}`, TTL 60 s: `acquire` = `get_transient` miss → `set_transient`; `release` = `delete_transient`. Not atomic, by owner decision (Delta N2) | implements `Lock` |
| `Wp\OptionStateStore` | `new_meetings_state`, non-autoloaded; `mutate()` = direct DB re-read → fn → byte budget → `wp_cache_delete` → `update_option(…, false)` | implements `StateStore` |
| `Wp\SystemClock`, `Wp\ErrorLogLogger` | `time()`; `error_log('[new-meetings-bmlt] …')` | |
| `Wp\Services` | Composition root: builds and memoises `ListService`, `BmltApi` | `static listService(): ListService`, `static api(): BmltApi`, `static reset(): void` (tests call it in `setUp`) |
| `Wp\Uninstaller` | Prefix delete with `esc_like`, multisite loop | `static run(): void` |
| `Options` | Defaults, sanitizers, typed read | `static defaults(): array`, `static get(): array`, `static sanitize(mixed $in): array` |
| `Settings` | Menu, `register_setting`, page, Refresh now, status, notices, select2 enqueue | `register(): void`, `addSubmenu(string $parent): void`, `fallbackMenu(): void`, `render(): void`, `handleRefresh(): void`, `notices(): void`, `enqueue(string $hook): void`, `onOptionsUpdated(array $old, array $new): void` |
| `Shortcode` | `[new_meetings]` handler | `render(array\|string $atts): string` |
| `Render\CompactList` | Built-in compact markup | `render(array $meetings, Atts $a, array $ctx): string` |
| `Render\Template` | `{{token}}` substitution, escape, then `wp_kses_post` | `render(string $tpl, array $tokens, array $row): string` |
| `Crouton` | Detection and crouton option reads | `static active(): bool` (`class_exists('Crouton\Controller')`), `static options(): array` (`bmlt_tabs_options`, root normalised) |
| `CroutonBridge` | Hooks crouton's two filters; remembers the swap for this request | `register(): void`, `swapTag(string $content): string`, `filterConfig(array $p): array`, `consume(array $atts): ?string` |

Main file: global `NewMeetingsBmlt::getInstance()` (UM pattern) with `add_action('init', 'pluginSetup')`. It registers the shortcode outside `is_admin()` and admin hooks inside. `add_action('BmltEnabled_Submenu', …)` and `CroutonBridge::register()` are hooked in the constructor, so they are in place before `admin_menu` and `wp_enqueue_scripts`.

### 2.4 Data flow of one refresh

`ListService::get(Query $q, bool $force)`:

| # | Step | Calls | Spec |
|---|---|---|---|
| L1 | Instance memo `$this->memo[$q->key()]` (not static, so tests get a fresh one via `Services::reset()`), so the Crouton_post_content swap and the shortcode in one request see the same list | none | §New meetings page |
| L2 | Unless `$force`: `list_{gen}_{key}` transient hit → return `CACHED` | none | §Caching |
| L3 | Unless `$force`: `fail_{rootKey}` exists → return last good list (`STALE`) or empty (`EMPTY_AFTER_FAILURE`); no HTTP | none | §Failure handling |
| L4 | `Lock::acquire("lock_{key}", 60)` (60 s > 20 s budget + one 5 s timeout) fails → return last good list (`LOCKED`) | none | §One refresh at a time |
| L5 | `Refresher::refresh($q, $store->read())`, steps R0–R7 below | see below | |
| L6 | Success: `StateStore::mutate(fn => StateMerger::apply(fresh, delta, today))`, set the list transient (TTL = cache duration), delete `fail_{rootKey}` | none | merge-on-write |
| L7 | Failure (`ApiException` / `RefreshFailed`): set `fail_{rootKey}` for 600 s (not for `RefreshFailed('budget')`: the server is fine, so the next view resumes from the lookup cache), `mutate(recordFailure)` (status only: watermark and last good list untouched), log, return the last good list or empty | none | §Failure handling |
| L8 | `finally Lock::release` | | |

`Refresher::refresh` stops at the first exception. Nothing is cached as a list, and no delta is returned, unless every step succeeds. A deadline (`now + budget`, default 20 s, below PHP's usual 30 s limit) is checked before every call; lookups already done stay cached, so a long first run (e.g. `days=365`) completes over a few views.

| # | Step | API call (all `{root}/client_interface/json/?switcher=…`) | Spec |
|---|---|---|---|
| R0 | `info_{rootKey}` (1 day) or `GetServerInfo` → `cap = (int) changesPerMeeting`, `aggregator = in_array($v, [true,'1',1,'true'], true)`. If aggregator: return empty result with `aggregator=true` (cached for the TTL, no last good write) | GetServerInfo (daily) | §Aggregator, Delta S3 |
| R1 | `bodies_{rootKey}` (1 day) or `GetServiceBodies` → `ServiceBodyTree`. `queryBodies = queryBodiesFor(services)` (deduped). `allowed = expand(services, recursive)` | GetServiceBodies (daily) | Algorithm 3, Delta N4 |
| R2 | `Window(now, days)`. `eni = Watermark::earliestNewId(Watermark::normalise(state.watermarks), D−1)`. If null (**bootstrap**): `GetChanges&start_date=D−30&end_date=D−1` (no `service_body_id`), `bmax = maxIdInRecords(records, untilTs = D−1 23:59:59 UTC)` (defensive), `delta.watermark[D−1] = bmax`, `eni = bmax + 1` | bootstrap ≤ 1/day/server | §Bootstrap |
| R3 | For each query body: `GetChanges&start_date=D−1&service_body_id=B`. Merge by `change_id`. `events = candidateEvents(records, window.start())` (exact `date_int >= start`). `byMeeting`. `truncated = truncatedMeetingIds(byMeeting, cap)` | 1 per query body | Algorithm 1, §Truncated history |
| R4 | `GetSearchResults&services[]=B…&recursive=1&advanced_published=0&data_field_key=id_bigint` → `obs = max(maxIdInSearch, maxIdInRecords(records))`, `delta.watermark[today] = obs`. Watermark view for R5 = state + bootstrap + today, normalised | 1 | §ID watermark |
| R5 | For each event where `needsLookup(e, eni)` (every 0→1 event, and created-published events with `id < eni`): cached `rp_{hash(root,dormancy,cap)}_{changeId}`, or else `GetChanges&meeting_id=M&start_date=dormancyStartDate(e.date, months)` → `evaluate()` → cache with TTL = `e.date + maxDays·86400 + 86400 − now` (min 3600) | 0..n, cached | Algorithm 2, §Restores |
| R6 | `firstPublish = NewMeetingFinder::firstPublishDates(...)` (rules below). If empty: **skip** the next call (Delta N1). Else `GetSearchResults&meeting_ids[]=…` in chunks of 100 IDs (never `advanced_published`) → `Confirmer::confirm(rows, allowed, firstPublish)` | 0..⌈n/100⌉ | Algorithm 3, 4, 5 |
| R7 | Build delta: watermarks, `maxDays = max(old, days)`, `lastGood[key] = {meetings, computed_at, query}`, `status[key] = {last_refresh, found, diagnostics}` | none | |

**Rules inside the pure classes** (each is a unit test, §4):

- `candidateEvents`: `new` with `after.published === true`. Or `change`/`rollback` with `before.published === false` and `after.published === true`. A missing `published` key is `null` and matches neither (Delta S5). `delete` is never a candidate.
- `evaluate`: `prior` = history records with `changeId < e.changeId` (compare change_id, not date_int). `publishedBefore = any(prior: before === true or after === true)`. `truncated = cap > 0 and count(history) >= cap and no creation record in history`.
- `passes`: `!publishedBefore && (!truncated || e.meetingId >= eni)`. An event that needs no lookup passes.
- `firstPublishDates`: for each meeting, the earliest passing event's `dateInt`. A truncated meeting with `id >= eni` is instead dated by publish (Delta P1): its earliest surviving publish record, if that passes the republish check and is inside the window; else, if a surviving record shows it published, the estimate `max(window.start, min(oldest surviving record dateInt, 00:00 UTC of firstDayReaching(watermark, id)))`; else not new. The clamp keeps a day-granular estimate inside the window. Truncated meetings with `id < eni` are dropped (accepted limitation).
- `Truncation::isTruncated`: `cap > 0 && count >= cap && no creation record`, counted over the raw R3 response for that meeting. Use `>=` where the spec says "exactly" (Delta N17): after an admin lowers the cap, older meetings keep extra rows until their next save.
- `Confirmer`: keep rows whose `id_bigint` is in `firstPublish` and whose `(int) service_body_bigint` is in `allowed`. Sort by `firstPublishTs` desc, then id desc.
- `ServiceBodyTree::queryBodyFor`: walk parents. Return the nearest ancestor-or-self of type `RS`, else the body itself. Root = `parent_id` in `["", "0"]` (Delta S1). Guard against cycles.

### 2.5 Render flows

- **Compact** (`display="compact"`, default): `Atts::parse` → `ListService::get` → slice to `limit` (0 = all) → `Render\Template` if a template is set, else `Render\CompactList`. Then a "See all" link (`more_link`, else the New meetings page permalink) when set and the list is non-empty. Empty → `empty_text`.
- **Full, crouton active, tag swapped:** notice (if empty) + `do_shortcode(CroutonBridge::consume($atts))`.
- **Full otherwise:** the compact layout with no limit (built-in list).
- **Crouton page** (`wp_enqueue_scripts`, before `the_content`; crouton:public/TablePublic.php:166-171):
  - `swapTag($content)` finds the first `[new_meetings … display="full"]`. If a crouton tag that starts crouton (`bmlt_tabs`, `bmlt_map`, `crouton_map`, `crouton_tabs`, `init_crouton`) comes earlier, it leaves the content alone, because crouton starts only the first match that yields a script (TablePublic.php:174-212); our shortcode then falls back to the built-in list. A preceding `bmlt_handlebar` doesn't block: without `?meeting-id=` its script is empty and crouton moves on (TablePublic.php:351-355).
  - With `?meeting-id=` it swaps in `[bmlt_tabs]` and computes nothing.
  - Otherwise it computes the list and swaps in `BmltTabsTag::forList` (ids non-empty) or `forFinder` (empty), then records `{mode, ids, effectiveRoot, croutonRoot, attsHash}`.
- **`filterConfig($p)`:** no recorded swap → return `$p` unchanged (this covers `?croutonjs-emitter=` and every other page).
  - list mode: `custom_query = '&meeting_ids[]=…'`, `extra_meetings = []`.
  - finder mode: `custom_query = null`.
  - list and finder modes: `root_server = effectiveRoot`, `force_rootserver_in_querystring = (effectiveRoot !== croutonRoot)`, because crouton computes that flag before the filter (TablePublic.php:547, 554).
  - details mode: pin `custom_query` to `&meeting_ids[]=<meeting-id>` when the ID is positive (Delta N11, decided by the owner after the M7 review), and leave `root_server`. Crouton has already applied the link's `&root_server=` or its saved root (TablePublic.php:409-411), so a widget whose `root_server` differs from the page's still opens the meeting on the right server.

---

## 3. Data model

### 3.1 `new_meetings_options` (autoloaded, `register_setting('new_meetings', …)`)

| Key | Type | Default | Sanitizer (idempotent: WP runs it twice on first save) |
|---|---|---|---|
| `root_server` | string | `''` | trim → `esc_url_raw` → must be http/https → `Url::normaliseRoot` |
| `services` | int[] | `[]` | `absint` each, drop 0, unique, keep order |
| `recursive` | 0/1 | `1` | `!empty()` |
| `days` | int | `30` | clamp 1–365 (Delta N8) |
| `dormancy_months` | int | `12` | clamp 1–60 |
| `limit` | int | `5` | clamp 0–100 (0 = all) |
| `page_id` | int | `0` | `absint`; 0 unless `get_post_status() === 'publish'` and type `page` |
| `cache_minutes` | int | `60` | clamp 5–1440 |
| `badge_text` | string | `'New'` | `sanitize_text_field`, max 30 chars |
| `empty_text` | string | `''` (= "No new meetings in the last %d days") | `sanitize_text_field` |
| `show_area` | auto/0/1 | `auto` | `in_array(['auto','0','1'])`, else `auto`. **auto** (owner decision Q3): show the area name only when the query covers child bodies, i.e. `recursive` is on and at least one listed meeting's `service_body_bigint` is not one of the configured `services` |
| `compact_template` | string | `''` | `wp_kses_post` (kses again after substitution at render) |
| `custom_css` | string | `''` | contains `<` → keep the old value and `add_settings_error`; else `wp_strip_all_tags` |
| `crouton_integration` | 0/1 | `0` | reserved for the post-v1 badge, not shown in v1 |
| `cache_generation` | int | `1` | hidden; preserved from the old value; bumped by Refresh now (Delta N14) |

Shortcode attributes override everything except `page_id`, `cache_minutes`, `custom_css`, `compact_template`, `cache_generation`. `dormancy` is added as an attribute (Delta N5). `services` accepts `service_body` as an alias.

### 3.2 `new_meetings_state` (not autoloaded, `update_option(..., false)`)

```php
[
  'version' => 1,
  'servers' => [                                   // key: normalised root URL
    'https://example.org/main_server' => [
      'watermarks' => ['2026-10-14' => 21410, '2026-11-13' => 21478, '2026-11-14' => 21480], // UTC day => max id, never decreasing
      'max_days'   => 30,                          // longest days any shortcode used (cap 365)
      'last_seen'  => 1794686838,                  // for LRU (max 5 servers)
      'bootstrapped' => ['2026-10-14' => 1794686838], // diagnostics: which days came from bootstrap
    ],
  ],
  'lists' => [                                     // key: Query::key(); max 20, LRU by computed_at
    '3f9c0a1b2c3d4e5f' => [
      'query' => ['root' => '…', 'services' => [12], 'recursive' => true, 'days' => 30, 'dormancy' => 12],
      'computed_at' => 1794686838,
      'meetings' => [['id' => 21480, 'first_publish' => 1794600000, 'via_truncation' => false, 'row' => [/* GetSearchResults fields */]]],
    ],
  ],
  'status' => [                                    // same keys as lists
    '3f9c0a1b2c3d4e5f' => ['last_refresh' => 1794686838, 'found' => 5, 'last_error' => '', 'last_error_at' => 0,
                           'diag' => ['query_bodies' => [12], 'earliest_new_id' => 21411, 'records' => 140,
                                      'events' => 7, 'lookups' => 3, 'ms' => 612]],
  ],
]
```

Retention: `Watermark::prune(entries, today, max_days + 1 + 7)`. The `row` keeps the full search row, because templates may use any BMLT field key. Size is bounded by bytes as well as count: `StateMerger::apply` evicts the oldest lists until `strlen(serialize($state)) <= 256 KB` (constant `STATE_BYTE_BUDGET`), and the watermark and servers are never evicted for size.

### 3.3 Keys

| Store | Name | TTL / lifetime | Notes |
|---|---|---|---|
| transient | `new_meetings_list_{gen}_{key}` | `cache_minutes` | `key` = 16 hex of md5(root, services, recursive, days, dormancy) |
| transient | `new_meetings_fail_{rootKey}` | 600 s | per root server: an outage is per server (Delta N15) |
| transient | `new_meetings_info_{rootKey}` | 86400 | GetServerInfo subset |
| transient | `new_meetings_bodies_{rootKey}` | 86400 | GetServiceBodies rows |
| transient | `new_meetings_rp_{h12}_{changeId}` | until the meeting leaves the window | `h12` = md5(root, dormancy, cap) |
| transient | `new_meetings_lock_{key}` | 60 s (> 20 s budget + one 5 s timeout) | single-refresh lock; deleted on release, else expires |
| option | `new_meetings_options`, `new_meetings_state` | permanent until uninstall | |

All names are well under 172 characters. Uninstall deletes `option_name LIKE esc_like('new_meetings_').'%'`, `esc_like('_transient_new_meetings_').'%'` and `esc_like('_transient_timeout_new_meetings_').'%'` on each site (multisite: `get_sites()` + `switch_to_blog`). Object-cache transients just expire.

### 3.4 Merge-on-write

`OptionStateStore::mutate($fn)`:

1. Fresh read straight from the DB (`SELECT option_value … WHERE option_name='new_meetings_state'` + `maybe_unserialize`). A cached `get_option` would return this request's stale copy (Delta N3).
2. `wp_cache_delete('new_meetings_state', 'options')` **before** writing: `update_option` compares the new value with the cached `get_option` value and returns early when they match (WP:src/wp-includes/option.php:887, 923-924), which would drop a write the DB doesn't have. Then `update_option('new_meetings_state', $fn($fresh), false)`, and delete the cache again. No lock: two writers can still interleave between the re-read and the write (a few milliseconds), so a lost watermark observation is re-made by the next refresh.

`StateMerger::apply($fresh, $delta, $today)` is pure and commutative for concurrent refreshes:

- watermark: `entry[day] = max(fresh, delta)`, then `Watermark::normalise` (each day ≥ the previous day), then prune.
- `max_days = min(365, max(fresh, delta))`. `last_seen = max`.
- `lists[key]`: the newer `computed_at` wins. `status[key]`: per field, the newer timestamp wins.
- caps: drop the oldest lists beyond 20 and the least recently seen servers beyond 5, along with their status and lists; then the byte budget above.
- `clearServer(root)` removes `servers[root]` and every list and status whose `query.root === root`. Settings calls it from the `update_option_new_meetings_options` action when `root_server` changes (Q4).

---

## 4. Milestones

**Order rationale.** The suggested order mostly stands, with two changes:

1. **Uninstall moves into M4.** Its prefix test belongs with the code that creates the keys, and the `esc_like` bug class is easiest to catch while that code is fresh.
2. **`Options` (defaults and sanitizers) moves into M4 as well.** The refresh path needs typed defaults before the settings UI exists.

M2–M4 are pure and reviewable against fixtures before any UI exists. One PR per milestone, branch `mN-short-name`.

### M0 Scaffold from upcoming-meetings-bmlt

**Goal:** an empty plugin that activates, lints and runs both test suites locally and in CI.

**Files:** everything in the tree except `src/Core/*`, `src/Render/*` and the templates. Stubs: main file, `src/autoload.php`, `uninstall.php` (guard + require only), `tests/Unit/SmokeTest.php`, `tests/Integration/PluginLoadsTest.php`.

**Tasks**

- [ ] Copy from UM (§7.3 has the commands) and rename: `upcoming-meetings` → `new-meetings-bmlt`, `UpcomingMeetingsBMLT` → `NewMeetingsBMLT`, `UpcomingMeetings\` → `NewMeetings\`, Slack channel, `PLUGIN`, `MAINFILE=new-meetings-bmlt.php`, `GITHUB_RELEASE_FILENAME`.
- [ ] Main file header:
  - Plugin Name, Plugin URI, Contributors `<wporg-username>, bmltenabled` (Q9), Author bmlt-enabled, Description
  - `Version: 0.1.0`, `Requires at least: 6.5`, `Requires PHP: 8.0`
  - `License: GPL-2.0-or-later`, `Text Domain: new-meetings-bmlt`
  - Then `defined('ABSPATH') || exit;`, `const NEW_MEETINGS_VERSION`, `require __DIR__ . '/src/autoload.php';`. UM's autoloader closure lives in `src/autoload.php`, which `tests/Unit/bootstrap.php` and `uninstall.php` also require.
- [ ] `composer.json`: name `bmlt/new-meetings-bmlt`, license `GPL-2.0-or-later`, UM's require-dev, `config.platform.php = "8.0.30"` so one lock installs on 8.0–8.5 (risk R6). Run `composer update` to make a new lock; don't copy UM's.
- [ ] `.gitignore`: **remove `docs/`**. UM ignores it for phpdoc output, and it would hide our spec. Drop the `make docs` target.
- [ ] `.gitattributes`: add `export-ignore` for `/tests /bin /docs phpunit.xml phpunit-unit.xml Dockerfile.test docker-compose.test.yml .dockerignore CONTRIBUTING.md`. UM leaves tests, bin and phpunit.xml in the zip (scaffold.md).
- [ ] Makefile: switch `docker-compose` to `docker compose`, and add these targets:
  - `test-unit`: `vendor/bin/phpunit -c phpunit-unit.xml`, or Docker `php:8.0-cli` when local PHP is missing
  - `test`: UM's run with `--exclude-group crouton,ms-required`, then a second run with `NM_WITH_CROUTON=1 … --group crouton`, then a third with `WP_TESTS_MULTISITE=1 … --group ms-required`
  - `fixtures` (`bash bin/capture-fixtures.sh`), `fixtures-derived` (`php bin/build-fixtures.php`)
  - `lint` (phpcs + `bin/check-core-purity.sh`)
- [ ] `phpunit.xml`: suites `unit` (`tests/Unit`, suffix `Test.php`) and `integration` (`tests/Integration`), with the WP bootstrap. `phpunit-unit.xml`: `tests/Unit` only, bootstrap `tests/Unit/bootstrap.php` (requires the plugin autoloader, no WP).
- [ ] `tests/bootstrap.php`: when `NM_WITH_CROUTON=1`, load `tests/plugins/crouton/crouton.php` on `muplugins_loaded` before our plugin. `bin/install-test-plugins.sh` (run by the `Dockerfile.test` entrypoint and CI in that mode) fetches the wp.org zip `crouton.4.3.6.zip`; a git clone lacks the built JS (`crouton/.gitignore: croutonjs/dist/crouton*`).
- [ ] Workflows:
  - `pull-requests.yml`: composer validate, lint, `make fixtures-derived && git diff --exit-code tests/fixtures/derived`, test matrix 8.3/8.4/8.5 with the same three PHPUnit runs as `make test` (crouton step runs `bin/install-test-plugins.sh` first)
  - a **min** job: PHP 8.0 + WP 6.5: `composer require --dev wp-phpunit/wp-phpunit:"6.5.*" -W`, `bash bin/install-wp-tests.sh wordpress_test root root 127.0.0.1 6.5` (not `latest`), then the runs
  - `latest.yml`, `release.yml` from UM
  - Gate S3, GitHub-release and wp.org steps on `vars.DEPLOY_ENABLED == 'true'` and Slack on `env.SLACK_WEBHOOK_URL != ''`, so a repo without secrets stays green. Drop `static.yml`.
- [ ] `docker-compose.yml`: keep the `../` plugins mount. Put crouton's wp.org zip in the parent folder (§7.3) to get crouton in `make dev`.

**Tests:** `SmokeTest::test_autoloader_maps_core_namespace` (loads `src/autoload.php` with no WordPress); `PluginLoadsTest::test_singleton`, `test_shortcode_registered_on_frontend`.

**Done when**

- [ ] `make lint`, `make test-unit`, `make test` pass locally
- [ ] PR CI is green, including the PHP 8.0/WP 6.5 job
- [ ] `make build && unzip -l build/*.zip` shows no tests/, bin/, docs/ or Docker files
- [ ] `grep -rniI upcoming --exclude-dir={.git,vendor,docs} .` is empty

### M1 Fixtures + ApiClient

**Goal:** real, scrubbed fixtures in the repo; a tested HTTP adapter and typed API facade.

**Files:** `bin/capture-fixtures.sh`, `bin/build-fixtures.php`, `tests/fixtures/live/**`, `tests/fixtures/derived/**`, `src/Contracts/{ApiClient,Clock}.php`, `src/Wp/SystemClock.php`, `tests/Unit/Fakes/FixedClock.php`, `src/Core/{BmltApi,Url,ApiException,InvalidResponse}.php`, `src/Wp/WpApiClient.php`, `tests/Unit/Fakes/FixtureApiClient.php`.

**Tasks**

- [ ] Owner runs `make fixtures` locally and pastes the **checks** block into the PR. It verifies Deltas S1–S5 and the spec's numbers.
- [ ] `FixtureApiClient`: maps (switcher, params) to fixture files and applies `start_date` / `end_date` / `meeting_id` / `service_body_id` filters on `date_int`, as the server does (server:src/app/Repositories/ChangeRepository.php:51-70). For GetSearchResults it applies `meeting_ids[]`, `services[]` + `recursive`, `advanced_published` (default published only) and `data_field_key` to the search fixtures. Records every call, and can fail on the Nth call.
- [ ] `WpApiClient`: URL = `{root}/client_interface/json/?switcher={sw}&` + params, with `[]` written as `%5B%5D`. Args: `timeout 5`, the UA, `limit_response_size 4194304`. Non-2xx, `WP_Error`, empty body or invalid JSON throws `ApiException` (code, url without query noise).
- [ ] `BmltApi::changes()` requires a JSON array (no `data` wrapper, Delta S4). `searchByIds([])` throws.

**Tests**

| Test | Fixture |
|---|---|
| Unit `BmltApiTest::test_server_info_casts_types` | live/server-info.json |
| `test_aggregator_flag_bool_or_string` | derived/server-info-aggregator{,-string}.json (+ live/aggregator-server-info.json when captured) |
| `test_changes_rejects_wrapped_envelope` | inline `{"data":[]}` |
| `test_search_by_ids_refuses_empty`, `test_ids_in_bodies_refuses_empty` | none (asserts zero calls) |
| `test_search_by_ids_chunks_of_100` (250 IDs → 3 calls) | live/search-candidates.json |
| `test_ids_in_bodies_params` | live/ids-1155-all.json |
| `UrlTest::test_normalise_matches_crouton` (`/main_server/`, `/main_server/index.php`, `/main_server`) | none |
| `FixturesTest::test_scrubbed_and_meta_present` (every `user_name` is "redacted") | all live |
| Integration `WpApiClientTest::test_request_args` (capture `$args` in `pre_http_request`: `reject_unsafe_urls`, timeout 5, UA, size limit) | live/server-info.json |
| `test_loopback_and_private_refused_unmocked` (`http://127.0.0.1/main_server`, `http://10.0.0.1/main_server`, port 8443) | none: refusal happens before any socket |
| `test_timeout_wp_error_raises` (`WP_Error('http_request_failed','cURL error 28')`) | none |
| `test_http_500_raises`, `test_invalid_json_raises` | inline |

The refusal test runs unmocked because mocks bypass the URL check (Delta N9).

**Done when:** the fixtures are committed with `_meta.json`; the checks block is in the PR; both suites are green.

### M2 ChangeLog core algorithm

**Goal:** Algorithm steps 1, 2 (without the cap rules), 3 and 5, pure.

**Files:** `src/Core/{ChangeRecord,CandidateEvent,ChangeLog,HistoryVerdict,RepublishCheck,Window,ServiceBodyTree,NewMeetingFinder,NewMeeting,Confirmer,Query}.php`.

**Tasks:** implement the §2.4 rules. All time comes from `FixedClock(meta.captured_at)`.

**Tests** (all Unit)

| Test | Fixture |
|---|---|
| `ChangeRecordTest::test_casts_strings`, `test_json_data_empty_array`, `test_missing_published_is_null`, `test_rollback_is_change` | live/changes-window-1155.json; derived/legacy-missing-published.json; derived/rollback.json |
| `ChangeLogTest::test_created_published_is_candidate`, `test_created_unpublished_ignored_until_zero_to_one`, `test_zero_to_one_candidate`, `test_one_to_one_not_candidate`, `test_delete_never_candidate` | live/changes-window-1155.json |
| `test_exact_window_start` (start−1 out, start in), `test_padding_day_excluded` | derived/utc-boundary.json |
| `test_duplicate_entries_both_listed` (21479, 21480) | live/history/named-2147{9,0}.json, live/search-candidates.json |
| `WindowTest::test_days_are_utc` (now 2026-11-10T07:30Z, which is still Nov 9 Pacific), `test_changes_start_is_d_minus_1`, `test_bootstrap_range`, `test_dormancy_start_clamps_month_end` (2027-03-31 −1 month → 2027-02-28) | none |
| `RepublishCheckTest::test_lookup_rules` (0→1 yes; created ≥ eni no; created < eni yes) | none |
| `test_prior_publish_is_republish` | live/history/{id with ≥2 events}.json |
| `test_compares_change_id_not_date_int` | derived/same-second-pair.json |
| `test_dormancy_expired_counts_new` | derived/dormancy-expired.json |
| `test_restore_below_eni_with_prior_publish_rejected` | derived/restore-published.json |
| `NewMeetingFinderTest::test_earliest_passing_event_wins`, `test_republish_discards_event_not_meeting` | live window + histories of multi-event meetings |
| `ConfirmerTest::test_only_returned_meetings`, `test_current_service_body_filter`, `test_recursive_off_exact_bodies`, `test_sort_desc_tiebreak_id`, `test_fields_from_search_not_snapshot` (`********` never shown) | live/search-candidates.json |
| `test_moved_meeting_shows_in_new_body` | live/history/moved-19116-in-{1163,1158}.json |
| `ServiceBodyTreeTest::test_area_maps_to_region_1155` (1163→1155), `test_rs_itself`, `test_no_rs_ancestor_self`, `test_root_parent_empty_string`, `test_multiple_services_multiple_query_bodies`, `test_expand_recursive`, `test_cycle_guard` | live/service-bodies.json; derived/bodies-two-regions.json |

**Done when:** the M2 tests pass; `check-core-purity` passes; the owner has matched the candidate events for 1155 (`tests/fixtures/live/_candidates.json`) against the BMLT admin.

### M3 Watermark, truncated history, bootstrap

**Goal:** the Change-log cap rules and Algorithm step 4.

**Files:** `src/Core/{Watermark,Truncation}.php`; extends `NewMeetingFinder`, `RepublishCheck`.

**Tests** (Unit)

| Test | Fixture |
|---|---|
| `WatermarkTest::test_eni_is_d_minus_1_plus_1`, `test_missing_entry_null`, `test_normalise_never_decreasing`, `test_prune_max_days_plus_week`, `test_first_day_reaching` | inline arrays |
| `test_max_id_in_records_respects_until` (records after D−1 23:59:59 ignored) | derived/bootstrap-boundary.json |
| `test_max_id_in_search_includes_unpublished` (count all > count published) | live/ids-1155-all.json, ids-1155-published.json |
| `TruncationTest::test_at_cap_no_creation_truncated`, `test_creation_present_not_truncated`, `test_cap_zero_never` | live window + server-info; derived/server-info-unlimited.json |
| `test_above_cap_after_cap_lowered` | derived/over-cap.json |
| `RulesTest::test_truncated_high_id_new_with_estimated_date`, `test_truncated_low_id_not_new`, `test_truncated_history_no_publish_low_id_not_new` | derived/truncated-high-id.json, derived/truncated-low-id.json (both edited from a live truncated history) |
| `test_pruned_deleted_meeting_21028_absent` | live/history/named-21028.json |

**Done when:** the M3 tests pass, and `RulesTest::test_region_fixture_truncation_hits` prints the truncated meetings in the captured window for the owner. That checks today's window only. The spec's "only 21028 since 2024" replay needs every daily window since 2024, which a current-window fixture can't reproduce, so it stays a spec claim unless the owner wants an optional replay script (Q11).

### M4 Refresh orchestration, storage, uninstall

**Goal:** `Refresher` and `ListService` with caching, the failure transient, the lock, last good lists and merge-on-write, plus the WP adapters and `uninstall.php`.

**Files:** `src/Core/{Refresher,RefreshResult,StateDelta,StateMerger,ListService,ListResult,Atts}.php`, `src/Contracts/{Cache,Lock,StateStore,Logger}.php`, `src/Wp/*`, `src/Options.php`, `uninstall.php`, `tests/Unit/Fakes/*`.

**Tests**

| Test | Fixture |
|---|---|
| Unit `RefresherTest::test_golden_region_1155` (output = `expected/new-1155.json`, reviewed by the owner in this PR) | all live, FixedClock |
| `test_area_1163_uses_query_body_1155` (asserts the GetChanges param) | live |
| `test_bootstrap_once_when_entry_missing`, `test_bootstrap_has_end_date_no_service_body`, `test_bootstrap_saved_as_d_minus_1`, `test_no_bootstrap_when_entry_present` | live/bootstrap.json.gz |
| `test_aggregator_short_circuit` (only GetServerInfo called) | derived/server-info-aggregator.json, derived/aggregator-changes.json |
| `test_stops_at_first_failed_call` (fail call 1…n in turn; no delta) | live |
| `test_no_search_call_without_candidates` | derived/window-empty.json |
| `test_lookup_cache_by_change_id` (second refresh: 0 lookups) | live |
| `test_multiple_query_bodies_merged_by_change_id` | derived/bodies-two-regions.json |
| `test_watermark_today_from_search_and_records`, `test_eni_reads_normalised_view` (state with a dip at D−1 uses the earlier, higher entry) | live; inline state |
| `test_rejects_empty_root_or_services` (no calls made) | none |
| `test_budget_stops_then_resumes` (FixedClock advanced per call; second refresh finishes using cached lookups; no `fail_` flag set) | live |
| `ListServiceTest::test_cache_hit_no_calls`, `test_failure_sets_flag_serves_last_good`, `test_flag_blocks_calls_until_expiry`, `test_no_last_good_returns_empty`, `test_failure_leaves_watermark_and_last_good`, `test_lock_held_serves_last_good`, `test_force_bypasses_flag`, `test_memo_one_refresh_per_request` | fakes + live |
| `StateMergerTest::test_concurrent_deltas_commute`, `test_newer_last_good_wins`, `test_lru_caps`, `test_byte_budget_evicts_oldest_lists`, `test_clear_server`, `test_max_days_capped` | inline |
| Integration `OptionStateStoreTest::test_mutate_rereads_db` (write via `$wpdb` between read and mutate; both survive), `test_write_lands_when_cache_matches_new_value`, `test_not_autoloaded` | none |
| `TransientLockTest::test_second_acquire_fails_while_held`, `test_expired_lock_reacquired`; `OverlapTest::test_two_overlapping_refreshes_both_merge` (refresh A and B both pass the lock check, run, and `mutate()` in either order: both watermarks, the newer last good list and both status entries survive) | none |
| `UninstallTest::test_deletes_prefixed_only`: rows `new_meetings_state`, `_transient_new_meetings_list_x`, plus decoys `newXmeetingsXstate` and `other_new_meetings_x` that an unescaped `_` pattern would hit | none |
| `test_uninstall_php_runs` (defines `WP_UNINSTALL_PLUGIN`, `include`s `uninstall.php`, rows gone) and `test_uninstall_php_exits_without_constant` (separate process) | none |
| `test_multisite_each_site` (`@group ms-required`, run by the third `make test` pass) | none |

Every integration test class calls `Services::reset()` in `setUp()`.

**Done when:** the golden list is approved by the owner, and the failure and lock tests are green.

### M5 Settings page

**Goal:** the admin UI under Meeting Lists.

**Files:** `src/Settings.php`, `src/Options.php`, `templates/settings-page.php`, `templates/status-panel.php`, `js/new-meetings-admin.js`, `js/select2.min.js`, `css/select2.min.css` (copied from `crouton/js/select2.min.js` = Select2 4.0.13, MIT).

**Tasks**

- [ ] **Menu:** `add_action('BmltEnabled_Submenu', [$settings, 'addSubmenu'])` adds a submenu "New Meetings" with cap `manage_options` and slug `new-meetings-bmlt`, storing the returned hook suffix.
- [ ] **Fallback menu:** `admin_menu` priority 20: if `!did_action('BmltEnabled_Submenu')`, call `add_menu_page('Meeting Lists', …, 'manage_options', 'bmlt-enabled-crouton', [$this,'render'], 'dashicons-location-alt')`, then `do_action('BmltEnabled_Submenu', 'bmlt-enabled-crouton')`, then `remove_submenu_page('bmlt-enabled-crouton', 'bmlt-enabled-crouton')`. This cooperates with crouton in either order (Delta C6).
- [ ] **Saving:** `register_setting` with the sanitizer from §3.1. The form posts to `options.php`.
- [ ] **Body picker:** a select2 multi-select fed from the cached `bodies_{rootKey}`, labelled `Name (id)`. It is refreshed after saving a new root. If GetServiceBodies fails, show a plain text field for comma-separated IDs plus the error.
- [ ] **Other fields:** root server (URL), include child bodies, days, dormancy, widget limit, New meetings page (`wp_dropdown_pages`), cache minutes, badge text, empty text, show area, compact template (textarea, token list beside it), custom CSS (textarea).
- [ ] **Refresh now:** `admin-post.php?action=new_meetings_refresh` with a nonce and `current_user_can('manage_options')`. It bumps `cache_generation`, runs `ListService::get($defaultQuery, true)`, and redirects back with a notice.
- [ ] **Status panel:** reads `status[defaultKey]`. It shows the last refresh (site time zone), the count, the last error, the earliest new ID, the query bodies, the cap, aggregator yes/no, and the bootstrapped days.
- [ ] **Notices:** missing root (all admin screens, `manage_options` only); aggregator (from the cached info); crouton inactive (our page only, says what crouton adds).
- [ ] **Assets:** enqueue select2 as `new-meetings-select2` on our hook suffix only.

**Tests** (Integration)

- Menu: `test_submenu_under_crouton_parent`, `test_fallback_menu_without_crouton`, `test_no_duplicate_top_level`. Real crouton can't serve these: it builds `TableAdmin` only when `is_admin()` is true at plugin load (crouton:crouton.php:27-35). `Stubs/CroutonAdminStub` registers `admin_menu@10` and fires `BmltEnabled_Submenu` as TableAdmin.php:110-131 does.
- Sanitizer: `test_root_normalised`, `test_css_with_lt_rejected_keeps_old`, `test_sanitize_idempotent`, `test_clamps`, `test_page_id_must_be_published_page`, `test_badge_text_max_30`
- Fields: `test_manual_ids_field_when_bodies_fail`
- Access: `test_editor_cannot_save`, `test_refresh_requires_nonce_and_cap`
- Behavior: `test_refresh_now_forces` (mocked HTTP, live fixtures), `test_root_change_clears_server_state`, `test_select2_only_on_our_page`, `test_missing_root_notice`, `test_aggregator_notice`, `test_crouton_inactive_notice_only_on_our_page`

**Done when**

- [ ] The tests pass.
- [ ] A screenshot of the page, with and without crouton, is in the PR (becomes `assets/screenshot-1.png`).

### M6 Shortcode: compact, full built-in, templates, details links

**Files:** `src/Shortcode.php`, `src/Render/{CompactList,Template}.php`, `src/Core/{Atts,DetailsLink}.php`, `templates/compact-item.php`, `css/new-meetings.css`.

**Tasks**

- [ ] **Compact item:** linked name; weekday (`$wp_locale->get_weekday(weekday_tinyint − 1)`); start time (site `time_format`, no time zone conversion); `location_municipality`, or "Virtual" when `(int) venue_type === 2`; area (`service_body_name`) when `show_area` resolves true (`1`, or `auto` with the rule in §3.1); and "{badge_text} since {wp_date('M j', first_publish)}".
- [ ] **Template tokens:**
  - Inside an `href`/`src` attribute: substitute, then `esc_url` the whole value.
  - URL keys elsewhere (`*_link`, `*_url`, `details_url`): `esc_url`.
  - Everything else: `esc_html`.
  - Unknown tokens: empty.
  - Then `wp_kses_post`.
- [ ] **Custom CSS:** `wp_add_inline_style('new-meetings', $css)`.
- [ ] **Errors:** for `manage_options` users, show a visible hint when root or services are missing; everyone else gets `empty_text`.

**Tests**

| Test | Fixture |
|---|---|
| Unit `AttsTest::test_defaults_from_options`, `test_service_body_alias`, `test_limit_zero_all`, `test_display_values`, `test_dormancy_attr`, `test_root_server_attr_normalised`, `test_empty_text_attr`, `test_more_link_attr`, `test_show_area_attr`, `test_passthrough_excludes_controlled_keys` (`root_server`, `custom_query`, `service_body*`, ours) | none |
| `DetailsLinkTest::test_crouton_href_plus_meeting_id`, `test_amp_when_href_has_query`, `test_virtual_href_only_venue_type_2` (hybrid 3 uses normal), `test_separator_from_virtual_href_used`, `test_root_param_only_when_normalised_roots_differ`, `test_blank_hrefs_use_page`, `test_no_crouton_no_link` | live/search-candidates.json rows |
| Integration `ShortcodeTest::test_compact_fields`, `test_virtual_label`, `test_limit_and_see_all`, `test_more_link_overrides_page`, `test_show_area_prints_service_body_name`, `test_show_area_auto_regional_shows`, `test_show_area_auto_area_hides`, `test_show_area_explicit_overrides_auto` | live (mocked HTTP) |
| `test_template_tokens_weekday_start_time_new_since` | live/search-candidates.json |
| `test_aggregator_server_renders_empty_text` | derived/server-info-aggregator.json |
| `test_new_since_site_timezone` (America/Los_Angeles; 21480's Nov 10 UTC record shows "Nov 9") | live/history/named-21480.json |
| `test_empty_text_default_uses_days`, `test_full_without_crouton_no_limit` | derived/window-empty.json |
| `test_template_escapes` (`<a href="{{comments}}">` with `javascript:alert(1)`; a `<script>` name) and `test_kses_after_substitution` | derived/hostile-row.json |
| `test_css_inline`, `test_failure_shows_last_good` (WP_Error after one success) | live |
| `test_contributor_root_server_private_refused` (unmocked) | none |

**Done when:** the tests pass; the widget renders in `make dev` on Twenty Twenty-Five, with and without crouton.

### M7 Crouton page

**Files:** `src/CroutonBridge.php`, `src/Crouton.php`, `src/Core/BmltTabsTag.php`.

**Tasks:** as in §2.5. Passthrough values have `[`, `]` and `"` stripped and are wrapped in double quotes. Attribute names must match `/^[a-z_]+$/`. The empty state renders `<div class="new-meetings-notice">{empty_text}</div>` before the finder tag.

**Tests**

| Test | Notes |
|---|---|
| Unit `BmltTabsTagTest::test_brackets_encoded` (no `[`/`]` inside values), `test_never_empty_custom_query`, `test_finder_uses_service_body_parent`, `test_passthrough_sanitised`, `test_root_attr_when_differs` | pure |
| Integration (`@group crouton`, crouton 4.3.6 loaded) `CroutonPageTest::test_swap_enqueues_crouton` (`wp_scripts()` has `croutonjs`; inline data on `crouton-delegate` has our ids) | `go_to()` a page containing `[new_meetings services="1155" display="full"]` |
| `test_url_custom_query_overridden` (`$_GET['custom_query']='&services[]=1'`), `test_extra_meetings_cleared`, `test_url_root_server_overridden` | asserts the JSON passed to `new Crouton(` |
| `test_details_view_keeps_crouton_query` (`$_GET['meeting-id']=21480` → `"custom_query":"&meeting_ids[]=21480"`), `test_details_root_follows_link_param` (`$_GET['root_server']` = a widget's server ≠ the page's → config keeps it), `test_details_no_api_calls`, `test_details_content_has_bmlt_handlebar` | spec's e2e, server half |
| `test_empty_state_notice_and_finder` (config `custom_query` null; tag `service_body_parent="1155"`) | derived/window-empty.json |
| `test_fallback_when_not_in_post_content` (`do_shortcode` from a widget area), `test_preceding_crouton_tag_falls_back`, `test_preceding_bmlt_handlebar_does_not_block`, `test_emitter_untouched` (filter called without a swap) | |

**Done when:** the crouton group is green in CI (the second `make test` run, `NM_WITH_CROUTON=1 --group crouton`), and a manual click-through in `make dev` shows the clicked meeting.

### M8 Release prep

**Tasks**

- [ ] **readme.txt** in UM's sections, with:
  - Requires at least 6.5, Requires PHP 8.0, Tested up to 7.1
  - a Description sentence: "Reads GetServerInfo, GetServiceBodies, GetChanges and GetSearchResults from the root server you enter; sends no personal data"
  - a Usage section listing the attributes
- [ ] Screenshots: settings, widget, crouton page, empty state.
- [ ] `CHANGELOG` lines in `= 0.1.0 =` format.
- [ ] Run `gh-release-notes.sh readme.txt wp` locally to confirm it parses.
- [ ] Tag `0.1.0-beta1` on the personal repo; the release workflow produces a GitHub prerelease zip (deploy gated off).

**Done when**

- [ ] The wp.org readme validator is clean.
- [ ] The zip installs on a clean WP 6.5 / PHP 8.0 Docker site.

### M9 Staging on a WordPress site + acceptance

**Tasks**

- [ ] Make a staging copy of a WordPress site (your host's staging feature, or locally in `make dev` from a `wp db export` plus `wp search-replace`).
- [ ] Install the beta zip and crouton.
- [ ] Configure root `https://example.org/main_server/` (your root server), body 12. Create a "New Meetings" page with `[new_meetings services="12" display="full"]`. Add a widget with `[new_meetings services="34" limit="3"]`.
- [ ] Press **Refresh now** in the admin (curl can't), then run `bash bin/acceptance.sh <staging-url> <page-path> <widget-page-path>` (curl + grep; written in M9). It checks that:
  - the widget HTML lists ≤ limit items
  - the page's inline crouton config has `meeting_ids[]=` for every ID in the widget's full list
  - `?meeting-id=<first>` returns HTML whose config holds `&meeting_ids[]=<first>`
  - `?custom_query=%26services%5B%5D%3D1` and `?root_server=https%3A%2F%2Fexample.org` leave the config's `custom_query` and `root_server` unchanged
  - two cached page loads in a row are each under 1 s (`curl -w %{time_total}`)
- [ ] Compare the list with a fresh `make fixtures` run (`_candidates.json`) and the BMLT admin by hand.
- [ ] Outage drill: set the root to `https://bmlt.invalid/main_server` on a test page. The first view shows the last good list or empty text and logs; the second view makes no request (the status panel shows the error).
- [ ] Browser check: click two widget links (one in-person, one virtual) and confirm each opens the clicked meeting.
- [ ] Deactivate, then reactivate the plugin: the status panel, list and settings are unchanged.

**Done when:** the owner signs off on the list, the outage drill, both clicks and the reactivation check.

---

## 5. Test strategy

### 5.1 Layers

| Layer | Runner | Where it runs | What it covers |
|---|---|---|---|
| Unit | plain PHPUnit 9.6 (`make test-unit`) | Local, macOS or Linux (local PHP or `php:8.0-cli` Docker), CI on 8.0 and 8.3–8.5 | All `src/Core`, using fakes and frozen fixtures. Fast. |
| Integration | `WP_UnitTestCase` + wp-phpunit in Docker (`make test`) | Local Docker, CI | WP adapters, options, sanitizers, menu, shortcode rendering, uninstall, SSRF guard (unmocked). HTTP mocked via a `mock_http()` helper like UM's (UM:tests/test-upcoming-meetings.php:38-51) |
| Crouton integration | same, `--group crouton`, crouton 4.3.6 loaded | Local Docker, CI | Hook contract with crouton: swap, config resets, details view |
| Acceptance / e2e | `bin/acceptance.sh` + two browser clicks | staging (M9) | Live data, real crouton JS |

The cloud sandbox can't reach packagist, wordpress.org, Docker Hub or bmlt.wszf.org (checked 2026-11-14), so agents there can run only `php -l` and the purity check (R8).

### 5.2 Fixture catalogue

Captured files live in `tests/fixtures/live/`. Derived files are generated deterministically by `bin/build-fixtures.php` from live files (edit in code, never by hand, so a re-capture regenerates them) into `tests/fixtures/derived/`. Every derived file records its source and the edit in a `_derived` key at the top.

| Spec-named fixture (Conventions/Tests) | File(s) | How obtained |
|---|---|---|
| Restores | live/restores.json + live/history/restore-{id}.json; derived/restore-published.json | Captured by scanning bounded 30-day whole-server chunks for a `new` record with an ID below one already seen. A *published* restore has never been seen on the fixture server, so that one is derived (lower ID, prior published history prepended); it is the only restore fixture if the scan finds none. |
| Moved meetings | live/history/moved-19116-in-1163.json, …-in-1158.json, named-19116.json | Captured (GetChanges with both `meeting_id` and `service_body_id`, bounded) |
| Truncated histories | live/history/{truncated ids}.json; derived/truncated-high-id.json, truncated-low-id.json, over-cap.json | Captured, then IDs edited around the boundary for both branches |
| Duplicate entries | live/history/named-21479.json, named-21480.json, search-candidates.json | Captured |
| UTC day boundaries | derived/utc-boundary.json | Derived from live window records: `date_int` set to start−1, start, start+1 and D−1 23:59:59 relative to `_meta.window_start` |
| Aggregator server | live/aggregator-server-info.json, aggregator-changes.json; derived/server-info-aggregator{,-string}.json, derived/aggregator-changes.json | Captured from `https://aggregator.bmltenabled.org/main_server` (crouton:js/bmlt_tabs_admin.js:11; other refs give only the host). The script probes it and continues without it on failure. Derived files (the fixture server server-info with the flag set to `true` / `"1"`, and `[]` for GetChanges) are always built, so tests never depend on the live capture |
| Several publish events | live/history/{ids with ≥2 events}.json | Captured (script lists them) |
| Bootstrap end_date boundary | live/bootstrap.json.gz, live/end-date-day.json; derived/bootstrap-boundary.json | Captured whole-server D−30..D−1 (bounded), plus the last D−1 records and the first D records spliced together to look like an unbounded response |
| e2e ?meeting-id= | live/search-candidates.json (meeting 21480) | Captured |
| *Supporting* | live/server-info.json, service-bodies.json, changes-window-{1155,1163}.json, ids-1155-{all,published}.json, _meta.json; derived/{legacy-missing-published, rollback, same-second-pair, dormancy-expired, server-info-unlimited, window-empty, bodies-two-regions, hostile-row}.json | Captured / derived as named |

Expected outputs (`tests/fixtures/expected/new-1155.json`) are generated once by `RefresherTest` with `UPDATE_GOLDEN=1`, then reviewed and committed.

### 5.3 `bin/capture-fixtures.sh`

Dry-run against a local mock root server, with the aggregator both reachable and unreachable. On macOS it uses the BSD `date -r` branch. All GetChanges calls are bounded. `_meta.json` and `bootstrap.json.gz` are written early, and the aggregator probe runs last and can only warn.

```bash
#!/usr/bin/env bash
# bin/capture-fixtures.sh: capture live BMLT fixtures for New Meetings BMLT tests.
# Run from the repo root on a machine that can reach the root server (e.g. your own machine):
#   bash bin/capture-fixtures.sh
#   DAYS=45 RESTORE_MONTHS=0 bash bin/capture-fixtures.sh      # overrides
# Needs bash 3.2+, curl, jq 1.6+ (brew install jq). Every GetChanges call is bounded by
# service_body_id, meeting_id or end_date: an unbounded whole-server GetChanges returns HTTP 500.
set -euo pipefail

ROOT="${ROOT:-https://bmlt.wszf.org/main_server}"
# Aggregator path is unverified: crouton js/bmlt_tabs_admin.js:11 uses /main_server; other refs give only the host.
AGG_ROOTS="${AGG_ROOTS:-https://aggregator.bmltenabled.org/main_server https://aggregator.bmltenabled.org}"
REGION="${REGION:-1155}"
AREA="${AREA:-1163}"
DAYS="${DAYS:-30}"
HISTORY_DAYS="${HISTORY_DAYS:-400}"        # per-candidate history depth (>= 12-month dormancy + window)
NAMED_IDS="${NAMED_IDS:-21479 21480 19116 21028}"   # duplicates, moved, pruned (see spec)
NAMED_START="${NAMED_START:-2024-01-01}"
MOVED_ID="${MOVED_ID:-19116}"; MOVED_TO="${MOVED_TO:-1158}"
RESTORE_MONTHS="${RESTORE_MONTHS:-6}"      # extra 30-day whole-server chunks to scan for a restore
OUT="${OUT:-tests/fixtures/live}"
UA="NewMeetingsBMLT-fixtures/1.0 (+NewMeetingsBMLT)"

command -v jq >/dev/null || { echo "jq is required: brew install jq" >&2; exit 1; }
mkdir -p "$OUT/history"
: > "$OUT/_calls.tsv"

ymd() { date -u -r "$1" +%F 2>/dev/null || date -u -d "@$1" +%F; }   # macOS (BSD) || GNU

# Fixtures go into a public repo: drop editor names and contact addresses before writing.
SCRUB='walk(if type == "object" then
    (if has("user_name") then .user_name = "redacted" else . end)
  | (if has("email_contact") and .email_contact != "" then .email_contact = "redacted@example.org" else . end)
  | (if has("contact_email") then .contact_email = "" else . end)
  else . end)'

# api <root> <outfile> <switcher> [key=value ...]   (values already URL-encoded)
api() {
  local root="$1" out="$2" sw="$3"; shift 3
  local url="$root/client_interface/json/?switcher=$sw" p meta
  for p in "$@"; do url="$url&$p"; done
  meta=$(curl -sS --fail --max-time 90 -A "$UA" -o "$out.raw" \
    -w '%{http_code}\t%{size_download}B\t%{time_total}s' "$url")
  jq -e . "$out.raw" >/dev/null || { echo "Not JSON: $url" >&2; exit 1; }
  jq "$SCRUB" "$out.raw" > "$out"; rm -f "$out.raw"
  printf '%s\t%s\t%s\n' "${out#"$OUT"/}" "$meta" "$url" >> "$OUT/_calls.tsv"
  printf '  %-34s %s\n' "${out#"$OUT"/}" "$meta"
}
# Same, but a failure only warns (set -e is off inside a tested subshell).
api_soft() { ( api "$@" ) || { echo "  WARN: $3 failed on $1" >&2; rm -f "$2" "$2.raw"; return 1; }; }

NOW=$(date -u +%s)
WS=$((NOW - DAYS * 86400))            # exact window start (unix time)
D=$(ymd "$WS")                        # UTC day the window starts on
DM1=$(ymd $((WS - 86400)))            # D - 1: GetChanges start_date and the watermark day
BOOT_START=$(ymd $((WS - 30 * 86400)))  # D - 30
HIST_START=$(ymd $((WS - HISTORY_DAYS * 86400)))
echo "window: $DAYS days from $(ymd "$WS") (D=$D, start_date=$DM1), bootstrap $BOOT_START..$DM1"

echo "== $ROOT"
api "$ROOT" "$OUT/server-info.json"    GetServerInfo
api "$ROOT" "$OUT/service-bodies.json" GetServiceBodies
CAP=$(jq -r '.[0].changesPerMeeting' "$OUT/server-info.json")
jq -n --argjson now "$NOW" --argjson ws "$WS" --arg d "$D" --arg dm1 "$DM1" --arg root "$ROOT" \
  --argjson region "$REGION" --argjson area "$AREA" --argjson days "$DAYS" --arg cap "$CAP" \
  '{captured_at: $now, window_start: $ws, day_d: $d, start_date: $dm1, root: $root,
    region: $region, area: $area, days: $days, changes_per_meeting: $cap, aggregator_root: null}' > "$OUT/_meta.json"
api "$ROOT" "$OUT/changes-window-$REGION.json" GetChanges "start_date=$DM1" "service_body_id=$REGION"
api "$ROOT" "$OUT/changes-window-$AREA.json"   GetChanges "start_date=$DM1" "service_body_id=$AREA"
api "$ROOT" "$OUT/bootstrap.json"     GetChanges "start_date=$BOOT_START" "end_date=$DM1"
gzip -9f "$OUT/bootstrap.json"        # ~0.8 MB raw; tests read bootstrap.json.gz
api "$ROOT" "$OUT/end-date-day.json"  GetChanges "start_date=$DM1" "end_date=$DM1"
api "$ROOT" "$OUT/ids-$REGION-all.json"       GetSearchResults "services%5B%5D=$REGION" recursive=1 advanced_published=0 data_field_key=id_bigint
api "$ROOT" "$OUT/ids-$REGION-published.json" GetSearchResults "services%5B%5D=$REGION" recursive=1 data_field_key=id_bigint

# Candidate first-publish events (spec "What counts as new", Algorithm step 1).
jq --argjson ws "$WS" '[.[]
  | (.json_data.before?.published? // "") as $b | (.json_data.after?.published? // "") as $a
  | select((.date_int | tonumber) >= $ws)
  | select((.change_type == "comdef_change_type_new" and $a == "1")
        or ((.change_type == "comdef_change_type_change" or .change_type == "comdef_change_type_rollback")
            and $b == "0" and $a == "1"))
  | {meeting_id, change_id, date_int, change_type}]' \
  "$OUT/changes-window-$REGION.json" > "$OUT/_candidates.json"
# Truncated histories (spec "Change-log cap"): count >= changesPerMeeting, no creation record.
TRUNC=$(jq -r --argjson cap "$CAP" 'group_by(.meeting_id)
  | map(select($cap > 0 and length >= $cap
      and ((map(.change_type) | index("comdef_change_type_new")) == null)) | .[0].meeting_id) | .[]' \
  "$OUT/changes-window-$REGION.json")
IDS=$( { jq -r '.[].meeting_id' "$OUT/_candidates.json"; echo "$TRUNC"; } | grep -E '^[0-9]+$' | sort -un || true)

echo "== per-meeting histories (bounded by meeting_id)"
for id in $IDS; do
  api "$ROOT" "$OUT/history/$id.json" GetChanges "meeting_id=$id" "start_date=$HIST_START"
done
for id in $NAMED_IDS; do
  api "$ROOT" "$OUT/history/named-$id.json" GetChanges "meeting_id=$id" "start_date=$NAMED_START"
done
api "$ROOT" "$OUT/history/moved-$MOVED_ID-in-$AREA.json"     GetChanges "meeting_id=$MOVED_ID" "service_body_id=$AREA" "start_date=$NAMED_START"
api "$ROOT" "$OUT/history/moved-$MOVED_ID-in-$MOVED_TO.json" GetChanges "meeting_id=$MOVED_ID" "service_body_id=$MOVED_TO" "start_date=$NAMED_START"

ALL=$( { echo "$IDS"; for id in $NAMED_IDS; do echo "$id"; done; } | grep -E '^[0-9]+$' | sort -un || true)
if [ -n "$ALL" ]; then   # never call GetSearchResults with no meeting_ids: that returns the whole server
  Q=$(for id in $ALL; do printf 'meeting_ids%%5B%%5D=%s&' "$id"; done)
  api "$ROOT" "$OUT/search-candidates.json" GetSearchResults "${Q%&}"
fi

echo "== restore scan (new records whose ID is below an ID already seen)"
RESTORE='sort_by(.change_id | tonumber) | [foreach .[] as $r ({max: 0, hit: null};
    .hit = (if $r.change_type == "comdef_change_type_new" and (($r.meeting_id | tonumber) < .max)
            then $r else null end)
  | .max = ([.max, ($r.meeting_id | tonumber)] | max); .hit) | select(. != null)]'
gzip -dc "$OUT/bootstrap.json.gz" | jq "$RESTORE" > "$OUT/restores.json"
m=1
while [ "$(jq length "$OUT/restores.json")" -eq 0 ] && [ "$m" -le "$RESTORE_MONTHS" ]; do
  s=$(ymd $((WS - (30 * m + 30) * 86400))); e=$(ymd $((WS - (30 * m + 1) * 86400)))
  api "$ROOT" "$OUT/_scan.json" GetChanges "start_date=$s" "end_date=$e"
  jq "$RESTORE" "$OUT/_scan.json" > "$OUT/restores.json"; rm -f "$OUT/_scan.json"
  m=$((m + 1))
done
RID=$(jq -r '.[0].meeting_id // empty' "$OUT/restores.json")
[ -n "$RID" ] && api "$ROOT" "$OUT/history/restore-$RID.json" GetChanges "meeting_id=$RID" "start_date=$NAMED_START"

W="$OUT/changes-window-$REGION.json"
echo "== checks: paste this block into the M1 PR"
echo "GetChanges envelope (expect array):   $(jq -r type "$W")"
echo "changesPerMeeting:                    $CAP"
echo "aggregator_mode_enabled type (wszf):  $(jq -r '.[0].aggregator_mode_enabled | type' "$OUT/server-info.json")"
echo "bodies with no parent:                $(jq -c '[.[] | select(.parent_id == "" or .parent_id == "0") | {id, parent_id, type}]' "$OUT/service-bodies.json")"
echo "scalar types in change records:       $(jq -c '[.[] | del(.json_data) | .[] | type] | unique' "$W")"
echo "scalar types in search results:       $(jq -c '[.[]? | .[] | type] | unique' "$OUT/search-candidates.json" 2>/dev/null || echo n/a)"
echo "end_date day covers (UTC):           $(jq -r '[.[].date_int | tonumber] | if length == 0 then "empty" else "\(min | todate) .. \(max | todate)" end' "$OUT/end-date-day.json")"
echo "bootstrap max id / records:           $(gzip -dc "$OUT/bootstrap.json.gz" | jq '[.[].meeting_id | tonumber] | max // 0') / $(gzip -dc "$OUT/bootstrap.json.gz" | jq length)"
echo "region ids all / published:           $(jq length "$OUT/ids-$REGION-all.json") / $(jq length "$OUT/ids-$REGION-published.json")"
echo "candidate events / meetings:          $(jq length "$OUT/_candidates.json") / $(jq '[.[].meeting_id] | unique | length' "$OUT/_candidates.json")"
echo "meetings with >= 2 events:            $(jq -c 'group_by(.meeting_id) | map(select(length >= 2) | .[0].meeting_id)' "$OUT/_candidates.json")"
echo "truncated in window:                  $(echo $TRUNC)"
echo "restore found:                        ${RID:-none (hand-build restore fixture)}"
echo "records missing a published flag:     $(jq '[.[] | select(.change_type == "comdef_change_type_change") | (.json_data | if type == "object" then . else {} end) as $j | select($j.before.published == null or $j.after.published == null)] | length' "$W")"
echo "UTC hour histogram (bootstrap):       $(gzip -dc "$OUT/bootstrap.json.gz" | jq -r '[.[].date_int | tonumber | strftime("%H")] | group_by(.) | map("\(.[0]):\(length)") | join(" ")')"
echo "sizes/timings: $OUT/_calls.tsv"

echo "== aggregator probe (optional; tests fall back to derived aggregator fixtures)"
AGG=""
for r in $AGG_ROOTS; do
  if api_soft "$r" "$OUT/aggregator-server-info.json" GetServerInfo \
     && jq -e '.[0] | has("aggregator_mode_enabled")' "$OUT/aggregator-server-info.json" >/dev/null; then
    AGG="$r"; break
  fi
done
if [ -n "$AGG" ]; then
  api_soft "$AGG" "$OUT/aggregator-changes.json" GetChanges "start_date=$(ymd $((NOW - 2 * 86400)))" || true
  jq --arg a "$AGG" '.aggregator_root = $a' "$OUT/_meta.json" > "$OUT/_meta.tmp" && mv "$OUT/_meta.tmp" "$OUT/_meta.json"
  echo "aggregator root / flag / changes:     $AGG / $(jq -c '.[0].aggregator_mode_enabled' "$OUT/aggregator-server-info.json") / $(jq length "$OUT/aggregator-changes.json" 2>/dev/null || echo n/a)"
else
  echo "aggregator:                           unreachable at: $AGG_ROOTS (derived fixtures will be used)"
fi
```

The checks verify Deltas S1–S5, the bootstrap `end_date` range (inside D−1 UTC), the 575-vs-379 count, "32 meetings with ≥2 events" and the UTC quiet hours (histogram). The probe settles the aggregator path and its `[]` GetChanges; `_calls.tsv` checks the 32 KB / 0.8 MB / 0.5 s numbers.

### 5.4 End-to-end checks the spec calls for

Each spec claim has an automated server-side test plus a manual staging check. `?meeting-id=` shows the clicked meeting: M7 `test_details_*`, M9 clicks. Crouton ignores a `do_shortcode`'d tag: `test_fallback_when_not_in_post_content`. URL overrides can't replace the list: M7 `test_url_*`, M9 `acceptance.sh`. An outage adds no 5 s per view: `test_flag_blocks_calls_until_expiry`, M9 outage drill. Deactivation keeps data and uninstall removes it: M4 `Uninstall*`, M9 reactivation check.

---

## 6. Spec deltas (proposed; owner to approve and verify)

Each delta has a test that must pass, and a live check where one exists, before the spec text changes. **Status: all proposed.**

### 6.1 From the crouton survey

| # | Proposed spec change | Evidence | How to test |
|---|---|---|---|
| C1 | Normalise every root (strip a trailing `/` and a trailing `/<file>.php`, exactly as crouton does) before writing `[bmlt_tabs root_server=…]`, before comparing with crouton's saved root, and before keying state | crouton:includes/TableOptions.php:94,123 normalise the saved option only; the shortcode attribute isn't | `UrlTest::test_normalise_matches_crouton`; `DetailsLinkTest::test_root_param_only_when_normalised_roots_differ`; `CroutonPageTest` asserts `force_rootserver_in_querystring` is false for `…/main_server/` vs `…/main_server` |
| C2 | On `?meeting-id=` views crouton discards shortcode attributes (config = `custom_query=&meeting_ids[]=<id>`). Leave `root_server` alone there: crouton has already applied the link's `&root_server=` or its saved root, and widget links carry `&root_server=` when their normalised root differs from crouton's. Resetting it to the page's root would break widgets with their own `root_server` | crouton:public/TablePublic.php:176-179, 351-362, 409-411 | `test_details_root_follows_link_param`; M9 click-through |
| C3 | The details link takes its separator from the href actually used (the virtual href for `venue_type` 2 when set, else the normal one). Virtual means `venue_type === 2` only; hybrid (3) uses the normal href. Crouton itself takes the separator from `meeting_details_href` even when it uses the virtual one | crouton:croutonjs/src/js/crouton-core.js:683-688, 777-788 | `DetailsLinkTest::test_separator_from_virtual_href_used`, `test_virtual_href_only_venue_type_2` |
| C4 | Never emit an empty `custom_query`. A blank attribute falls back to crouton's saved site-wide `custom_query`, and `""` in JS (not null) runs a whole-server query. In the empty state, set it to `null` in `crouton_configuration` | crouton:includes/TableOptions.php:97-108; crouton-core.js:229-231 | `BmltTabsTagTest::test_never_empty_custom_query`; `test_empty_state_notice_and_finder` asserts `custom_query === null` |
| C5 | `crouton_configuration` also fires for `?croutonjs-emitter=` with no post context. Act only when this request performed a swap | crouton.md; TablePublic.php:64-67 registers `emitJavascript` on `plugins_loaded` | `test_emitter_untouched` |
| C6 | Menu fallback: crouton creates the Meeting Lists menu only if nobody else fired `BmltEnabled_Submenu` first, so our fallback at `admin_menu:20` (create the parent, fire the action, remove the duplicate item) is safe in either order | crouton:admin/TableAdmin.php:60-67, 110-131 | `test_fallback_menu_without_crouton`, `test_no_duplicate_top_level` |

### 6.2 From the server survey

| # | Proposed spec change | Evidence | How to test |
|---|---|---|---|
| S1 | The root service body's `parent_id` is `""`, not `"0"`. Treat both as no parent | server:src/app/Http/Resources/Query/ServiceBodyResource.php:19 (`(string)$this->sb_owner ?? 0`: the cast happens first) | Capture check "bodies with no parent"; `ServiceBodyTreeTest::test_root_parent_empty_string` |
| S2 | All values in GetChanges, GetSearchResults and GetServiceBodies are strings (`date_int`, IDs, `published`, `venue_type`). Cast once at the boundary (`ChangeRecord`, `BmltApi`) and compare with `===` after casting | MeetingChangeResource.php:61-73 (`strval`), MeetingResource | Capture check "scalar types"; `ChangeRecordTest::test_casts_strings` |
| S3 | `aggregator_mode_enabled` is a real boolean (`file_config(...)`), not "1"/"0". Cast defensively | server:SwitcherController.php:631 | Capture check "aggregator_mode_enabled type"; `BmltApiTest::test_aggregator_flag_bool_or_string` |
| S4 | GetChanges is a bare JSON array (resource wrapping is globally disabled) | server:src/app/Providers/AppServiceProvider.php:31 | Capture check "envelope"; `test_changes_rejects_wrapped_envelope` |
| S5 | A snapshot may lack `published` (it's emitted only when non-null). Missing is neither 0 nor 1: such a record is never a 0→1 event and never counts as "was published" | server:MeetingChangeResource.php:177-179 | Capture check "records missing a published flag"; `test_missing_published_is_null` |

### 6.3 Found while planning (not in the research notes)

| # | Proposed spec change | Evidence | How to test |
|---|---|---|---|
| N1 | Skip `GetSearchResults&meeting_ids[]=` when there are no candidates. An empty list becomes "no filter" and returns **every meeting on the server** | server:SwitcherController.php:108-112 | `test_no_search_call_without_candidates`; `test_search_by_ids_refuses_empty` |
| N2 | Limitation (accepted by the owner): the lock transient `new_meetings_lock_{key}` (60 s) isn't atomic. `set_transient` is get-then-`add_option`, and `add_option` is `INSERT … ON DUPLICATE KEY UPDATE`, so two requests can both take it. The result is a rare double refresh: duplicate HTTP calls, but no lost data, because each write re-reads the DB and merges | WP:src/wp-includes/option.php:1144, 1550-1556 | `OverlapTest::test_two_overlapping_refreshes_both_merge` |
| N3 | "Re-read just before writing": `get_option` returns this request's cached copy. Re-read from the DB just before writing, and store the state non-autoloaded (it holds full meeting rows) | WP option cache | `OptionStateStoreTest::test_mutate_rereads_db` |
| N4 | `services` can span several RS subtrees (e.g. `1155,2001`), so there can be several query bodies. Make one GetChanges call per distinct query body and merge by `change_id` | spec §What counts as new assumes one | `test_multiple_query_bodies_merged_by_change_id` |
| N5 | Add a `dormancy` shortcode attribute (months). Dormancy is in the cache key and "every value can be overridden per shortcode", but the attribute table doesn't list it | spec §Settings vs §Shortcode attributes | `AttsTest::test_dormancy_attr` |
| N6 | Settings table gaps: add `compact_template`, `empty_text` and `show_area`. The two `empty_text` defaults disagree ("No new meetings this month" vs "…in the last 30 days"); propose one, "No new meetings in the last %d days" | spec §Widget vs §New meetings page | `test_empty_text_default_uses_days` |
| N7 | Watermark scope: the daily observation is region-scoped (query-body search) while the bootstrap is whole-server, both stored per root server, and two query bodies on one site share an entry. The never-decreasing rule keeps this safe; document it for v1 | spec §ID watermark, §Bootstrap | `test_concurrent_deltas_commute`, `test_watermark_today_from_search_and_records` |
| N8 | Bound growth from visitors and Contributors: clamp `days` 1–365 and dormancy 1–60; cap state at 20 lists, 5 servers and 256 KB (LRU); 20 s refresh budget; `meeting_ids[]` chunks of 100. Otherwise any safe `root_server` attribute creates state and a daily 0.8 MB bootstrap | spec §ID watermark | `test_clamps`, `test_lru_caps`, `test_byte_budget_evicts_oldest_lists`, `test_budget_stops_then_resumes`, `test_search_by_ids_chunks_of_100` |
| N9 | Test note: `pre_http_request` mocks bypass `wp_safe_remote_get`'s URL check, so SSRF tests must run unmocked | WP class-wp-http.php:278 vs 285 | `test_loopback_and_private_refused_unmocked` |
| N10 | Fixtures go in a public repo, and GetChanges exposes `user_name` (trusted servants' names). Scrub it, and any contact email, at capture | server:MeetingChangeResource.php:67 | `FixturesTest::test_scrubbed_and_meta_present` |
| N11 | **Decided by owner after the M7 review: applied.** On the details view set `custom_query = '&meeting_ids[]=' . intval($_GET['meeting-id'])`, the same value crouton builds, so a visitor-supplied `?custom_query=` can't change it there either (the URL value wins, TableOptions.php:99-100). This keeps the spec's "don't reset to the list" rule | crouton:TableOptions.php:99-100, TablePublic.php:356-357 | `test_details_view_keeps_crouton_query` with `$_GET['custom_query']` set |
| N12 | Truncated-meeting estimate: specify that "the first watermark entry that reaches its ID" means 00:00 UTC of that day. In Pacific time that displays as the previous date | spec §Rules | `RulesTest::test_truncated_high_id_new_with_estimated_date` |
| N13 | The ID boundary is day-granular and the window rolling. The D−1 entry is the highest ID seen *during* D−1, not at its end, so meetings created after D−1's last refresh, or on D before the window start, pass the ID rule (truncated meetings only). Accept and document | spec §Earliest new ID | none (documented limitation) |
| N14 | Refresh now should clear **all** lists, not just the default one: bump `cache_generation`, which is part of every list key and works with object caches too | spec §Settings | `test_refresh_now_forces` |
| N15 | The failure transient is per root server (spec doesn't say per what) | spec §Failure handling | `test_flag_blocks_calls_until_expiry` across two shortcodes on one server |
| N16 | If a crouton shortcode that starts crouton comes before `[new_meetings display="full"]` in the content, crouton starts that one, so don't swap; fall back to the built-in list. A preceding `bmlt_handlebar` yields no script without `?meeting-id=`, so it doesn't count | crouton:TablePublic.php:174-212, 351-355 | `test_preceding_crouton_tag_falls_back`, `test_preceding_bmlt_handlebar_does_not_block` |
| N17 | Truncated history: the spec says the window records number "exactly" `changesPerMeeting`; use `>=`, because lowering the cap prunes a meeting only on its next save | server:src/app/Repositories/MeetingRepository.php:863-880 | `TruncationTest::test_above_cap_after_cap_lowered`. **Approved by owner 2026-11-14** |

| P1 | **Approved by owner 2026-11-14: truncated meetings dated by their surviving publish record; estimate only when already published before the oldest record.** Proposed spec wording for §Change-log cap, Rules, replacing "its first-publish date is the earlier of its oldest surviving record and the first watermark entry that reaches its ID": "A truncated meeting with an ID at or above the earliest new ID is dated by its surviving records. (a) If they include a publish record (a 0 → 1 change, or a created-published record), the earliest one by change_id is its first-publish event: it is checked against the surviving history before it like any other event (republish and dormancy), and if it passes, its date is the first-publish date, and the meeting is new only if that date falls within the window. (b) If they include no publish record, or that earliest publish is a republish, the meeting was already published before its oldest surviving record: its first-publish date is the earlier of its oldest surviving record and the first watermark entry that reaches its ID (00:00 UTC of that day), and never before the window start. (c) If no surviving record shows it published, it is not new." | Review finding P1: the old rule dated a meeting created unpublished, edited 0 → 0 and then published by its oldest (unpublished) edit, days before its real publish. The plan's "earlier of event and estimate" branch could never pick the event, because the estimate is at or before every surviving record | `RulesTest::test_p1_*`, `test_truncated_history_no_publish_low_id_not_new` (21492 dated by its publish), `test_created_unpublished_edited_four_times_then_published` |

**Truncation blind spots (noted with N17).** `Truncation::isTruncated` counts one meeting's records in one response, so two cases slip past it:

- **Records split across bodies by a move.** The change log files each record under the meeting's body after that change. A meeting moved in from outside the query body's subtree has only part of its surviving records in the window response, so its count can fall below the cap while its creation record is gone. Within one region the region query sees both halves; a move between regions is not covered (spec §Edge cases).
- **Pruned under an older, lower cap.** If the cap was lowered and later raised, a meeting pruned to the old cap keeps fewer records than the current `changesPerMeeting` and no creation record, so it is not flagged. Its history may still have lost its first publish. Accepted: GetServerInfo reports only the current cap.

---

## 7. Risks, open questions, first session

### 7.1 Risks

| # | Risk | Mitigation |
|---|---|---|
| R1 | Crouton's filters are internals (capital-C `Crouton_post_content`, config keys), not a stable API | Pin 4.3.6 in tests; a weekly report-only CI job against latest-stable; the built-in list is the fallback |
| R2 | Live data drifts, so golden tests break | Frozen fixtures + `FixedClock(_meta.captured_at)`; re-capture on purpose; CI checks derived files are current |
| R3 | No WP-Cron: the first visitor after expiry waits for a refresh (≈0.2–0.7 s; plus 0.8 MB and 0.5 s for the bootstrap, once a day) | Lock + last good list; 20 s budget. Post-v1: refresh at `shutdown` |
| R4 | Memory: decoding a zone-level 30-day log (820 KB) for bodies with no RS ancestor | `limit_response_size` 4 MB; a status panel warning when the query body is above RS |
| R5 | A host's object cache or PHP version differs from Docker | M9 on a real copy; status panel shows PHP version and whether an external object cache is in use |
| R6 | `config.platform.php 8.0.30` may lock dependency versions that warn on PHP 8.5 | If the 8.5 job warns, revert to UM's 8.3 platform, and let the 8.0 job `composer update` without the lock |
| R7 | bmlt-enabled may ask for a different name or layout | Workflows already follow their format, so the repo transfers cleanly |
| R8 | Cloud agents can't run PHPUnit (no packagist, wordpress.org or Docker Hub) | Test locally or in CI, or allow those hosts in claude.ai settings |
| R9 | Two requests can refresh at once (non-atomic lock, N2) | Merge-on-write makes it harmless; cost is duplicate HTTP calls |

### 7.2 Open questions for the owner

1. Approve deltas C1–C6, S1–S5, N1–N17 (or mark which to verify first)?
2. Should a meeting whose events all fail as republishes, but which is truncated with ID ≥ earliest new ID, still count (this plan: yes, per Algorithm step 4)?
3. ~~`show_area` default~~ **Decided:** `auto` — shown on regional lists, hidden when every meeting is in the configured body (Nov 14).
4. "Changing the root server clears that server's entries": clear the **old** server's entries (this plan), or the new one's too?
5. "See all" link: always when a page is set (this plan), or only when the list is longer than `limit`?
6. A snapshot without `published` (S5): never an event (this plan), or treat `after.published = 1` with no `before` key on a change as 0→1?
7. ~~Should the details view also pin `custom_query` (N11)?~~ **Decided:** yes, when `meeting-id` is a positive integer; `root_server` stays as crouton set it (Delta C2).
8. Status panel only for the Settings default query, or also a list of other cached queries?
9. Contributors line: your wp.org username for readme/header?
10. **Decided:** use the spec's non-atomic lock transient `new_meetings_lock_{key}` (60 s) and accept a rare double refresh (N2); no lock rows.
11. Add an optional replay script (region log since 2024, bounded by `service_body_id`) to retest the spec's "cap rule hit only 21028" claim, or leave it as a spec claim?

### 7.3 First session (macOS or Linux)

zsh, the macOS default shell, doesn't treat `#` as a comment in interactive input, so the setup is a bash script rather than lines to paste. It was tested on Linux with a stubbed `gh` and a local bare remote.

1. One time: `brew install gh jq php composer`, then `gh auth login`, and start Docker Desktop.
2. Save the script below as `~/code/bmlt/first-session.sh`, then run `bash ~/code/bmlt/first-session.sh /path/to/docs`.
3. Finish the M0 task list (or have the coding agent do it on branch `m0-scaffold`), then run:

```bash
composer update --no-interaction
make lint
make test-unit
make test
git add -A && git commit -m "M0: scaffold from upcoming-meetings-bmlt" && git push -u origin m0-scaffold
gh pr create --fill
```

4. M1 starts with `make fixtures`.

```bash
#!/usr/bin/env bash
# first-session.sh: one-time setup on macOS or Linux. Run it with bash; don't paste it into zsh.
#   bash first-session.sh /path/to/docs        (folder holding spec.md, research/, build-plan.md)
# Before: brew install gh jq php composer; gh auth login; Docker Desktop running.
# M0 commits a copy as bin/first-session.sh for the record.
set -euo pipefail
DOCS="$(cd "${1:?usage: bash first-session.sh /path/to/docs}" && pwd)"
BASE="${BASE:-$HOME/code/bmlt}"    # docker-compose.yml mounts ../ as plugins, so siblings live here

mkdir -p "$BASE" && cd "$BASE"
[ -d upcoming-meetings-bmlt ] || git clone https://github.com/bmlt-enabled/upcoming-meetings-bmlt.git
if [ ! -d crouton ]; then    # wp.org zip: crouton's built JS isn't in git
  curl -fsSLO https://downloads.wordpress.org/plugin/crouton.4.3.6.zip
  unzip -q crouton.4.3.6.zip && rm crouton.4.3.6.zip
fi
[ -d new-meetings-bmlt ] || gh repo create new-meetings-bmlt --private --clone \
  --description "New Meetings BMLT WordPress plugin"
cd new-meetings-bmlt

mkdir -p docs && cp -R "$DOCS"/. docs/
git add docs && git commit -m "Add spec, research notes and build plan"
git branch -M main && git push -u origin main
git switch -c m0-scaffold

UM=../upcoming-meetings-bmlt
cp "$UM"/{.editorconfig,.gitattributes,.gitignore,.dockerignore,.phpcs.xml,Dockerfile,Dockerfile.test} .
cp "$UM"/{docker-compose.yml,docker-compose.test.yml,Makefile,composer.json,phpunit.xml,index.php,license.txt,CONTRIBUTING.md} .
mkdir -p bin tests/Unit tests/Integration .github/workflows
cp "$UM"/bin/install-wp-tests.sh bin/
cp "$UM"/tests/{bootstrap.php,wp-tests-config.php} tests/
cp "$UM"/.github/workflows/{latest,pull-requests,release}.yml .github/workflows/
grep -rlI --exclude-dir=.git --exclude-dir=docs -e upcoming -e Upcoming . | xargs perl -pi -e '
  s/upcoming-meetings-bmlt/new-meetings-bmlt/g; s/upcoming-meetings\.php/new-meetings-bmlt.php/g;
  s/UpcomingMeetingsBMLT/NewMeetingsBMLT/g;   s/Upcoming Meetings BMLT/New Meetings BMLT/g; s/Upcoming Meetings/New Meetings/g;
  s/UpcomingMeetings/NewMeetings/g;           s/upcoming_meetings/new_meetings/g; s/um_tests_dir/nm_tests_dir/g;'
perl -ni -e 'print unless /^docs\/$/' .gitignore     # UM ignores docs/; we keep it in git
perl -pi -e 's/docker-compose up/docker compose up/' Makefile
grep -rniI upcoming --exclude-dir=.git --exclude-dir=docs . || echo "rename clean"
echo "Done. Next: finish the M0 task list, then composer update, make lint, make test-unit, make test."
```

---

## Appendix: Review log

Findings from the independent review, checked against the source. All were applied, except these, which were kept or changed with reasons:

| Finding | Decision | Evidence |
|---|---|---|
| Aggregator URL with `/main_server` isn't cited anywhere | **Partly rejected.** It is in the source: `crouton/js/bmlt_tabs_admin.js:11` has `https://aggregator.bmltenabled.org/main_server`. The plan had cited the wrong files, which give only the host. Citation fixed; the script still probes both forms and is non-fatal | crouton:js/bmlt_tabs_admin.js:11 |
| Spec's "MeetingRepository skips saveChange" is unverified, since `saveChange` has no aggregator check | **Rejected.** The check is in the callers: create, update and delete call `saveChange` only when `!file_config('aggregator_mode_enabled')`. The spec wording holds; the aggregator capture still confirms `[]` live | server:src/app/Repositories/MeetingRepository.php:768, 811, 829 |
| Stale takeover must be an atomic `UPDATE`; lock rows go beyond one option | **Superseded by the owner's Q10 decision:** the `INSERT IGNORE` lock rows are removed; the lock is the spec's non-atomic transient, and `OverlapTest` shows a double refresh merges correctly | §2.3 `Wp\TransientLock`, Delta N2 |
| A preceding `bmlt_handlebar` blocks the swap (conservative but harmless) | **Changed rather than noted.** Dropped `bmlt_handlebar` from the blockers, because its script is empty without `?meeting-id=`, and added a test | crouton:public/TablePublic.php:205-207, 351-355 |
| Widget with a different `root_server` links to the wrong server on the details view | **Fixed in the design.** The details view no longer sets `root_server`, so the link's `&root_server=` (applied by crouton's URL override) wins. C2 revised | crouton:public/TablePublic.php:409-411 |
