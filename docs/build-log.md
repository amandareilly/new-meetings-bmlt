# Build log

Append-only record of what each milestone actually did, where it departed from `docs/build-plan.md`, and what the owner has to do. Newest milestone at the bottom. Each milestone adds its own section; don't rewrite other sections.

---

## M0 Scaffold from upcoming-meetings-bmlt

Branch `m0-scaffold`. Built in the cloud sandbox from `/home/claude/ref/upcoming-meetings-bmlt` @555c7e8, following build plan §4 M0 and §7.3.

### What was built

- Copied and renamed UM's tooling (`upcoming-meetings` to `new-meetings-bmlt`, `UpcomingMeetings\` to `NewMeetings\`, Slack channel, `PLUGIN`, `MAINFILE`, `GITHUB_RELEASE_FILENAME`): `.editorconfig .gitattributes .gitignore .dockerignore .phpcs.xml Dockerfile Dockerfile.test docker-compose.yml docker-compose.test.yml Makefile composer.json phpunit.xml index.php license.txt CONTRIBUTING.md bin/install-wp-tests.sh tests/bootstrap.php tests/wp-tests-config.php` and the three workflows.
- `new-meetings-bmlt.php`: header (Version 0.1.0, Requires at least 6.5, Requires PHP 8.0, GPL-2.0-or-later, Text Domain), `defined('ABSPATH') || exit;`, `NEW_MEETINGS_VERSION`, `require src/autoload.php`, global singleton `NewMeetingsBmlt::getInstance()`, `init` hook, `[new_meetings]` registered outside `is_admin()` (returns `''` until M6).
- `src/autoload.php` (no WordPress calls, maps `NewMeetings\` to `src/`), `uninstall.php` (guard + require only).
- `composer.json`: `bmlt/new-meetings-bmlt`, GPL-2.0-or-later, UM's require-dev, `config.platform.php = 8.0.30`.
- `.gitignore`: removed `docs/` (it would hide the spec); added `/tests/plugins/`, `/.sandbox/`. `.gitattributes`: added `export-ignore` for `/tests /bin /docs phpunit.xml phpunit-unit.xml Dockerfile.test docker-compose.test.yml .dockerignore CONTRIBUTING.md`.
- `Makefile`: `docker compose`; dropped `docs`; added `test-unit`, `test` (three runs: default groups excluded, `NM_WITH_CROUTON=1 --group crouton`, `WP_TESTS_MULTISITE=1 --group ms-required`), `fixtures`, `fixtures-derived`, `lint` (phpcs + `bin/check-core-purity.sh`).
- `phpunit.xml` (suites `unit` and `integration`, WP bootstrap), `phpunit-unit.xml` (`tests/Unit/bootstrap.php`, no WordPress). `tests/bootstrap.php` loads `tests/plugins/crouton/crouton.php` before the plugin when `NM_WITH_CROUTON=1`.
- `bin/check-core-purity.sh` (WordPress calls, superglobals, local-time functions, and `new DateTime*()` without `new \DateTimeZone('UTC')` in `src/Core`; comment lines ignored; passes trivially until `src/Core` exists), `bin/install-test-plugins.sh` (crouton 4.3.6 zip from wordpress.org into `tests/plugins/`; the `Dockerfile.test` entrypoint runs it when `NM_WITH_CROUTON=1`).
- Workflows: `pull-requests.yml` (composer validate + `make lint`; derived-fixtures check; matrix 8.3/8.4/8.5; **min** job PHP 8.0 + WP 6.5 with `composer require --dev wp-phpunit/wp-phpunit:"6.5.*" -W` and `install-wp-tests.sh ... 6.5`), `latest.yml`, `release.yml`. Every test job runs the unit suite (`phpunit-unit.xml`) first, then the three PHPUnit runs from `make test`. `static.yml` dropped.
- Deploy gating: `latest.yml` `deploy` job runs only when `vars.DEPLOY_ENABLED == 'true'`. In `release.yml` the zip is always built, and release-notes, GitHub release and wordpress.org steps need `env.DEPLOY_ENABLED == 'true'`. Slack steps need `failure() && env.SLACK_WEBHOOK_URL != ''`. A repo with no secrets or variables stays green.
- Tests: `tests/Unit/SmokeTest.php` (autoloader maps `NewMeetings\Core\*` to `src/Core/*`, ignores other namespaces, makes no WordPress calls), `tests/Integration/PluginLoadsTest.php` (`test_singleton`, `test_shortcode_registered_on_frontend`, plus an autoloader/init-hook check).
- Sandbox-only harness: `bin/sandbox-test.sh` (see "Sandbox harness" below).

### Deviations from the plan

- **`first-session.sh` lives at `docs/first-session.sh`, not `bin/`.** It contains the rename commands, so it matches the done-when check `grep -rniI upcoming --exclude-dir={.git,vendor,docs} .`, which must be empty. `docs/` is excluded from that grep and from the zip.
- **`readme.txt` is a short placeholder** (valid header, `= 0.1.0 =` changelog). M8 writes the real one. `Contributors` is `bmltenabled` only: the owner's wordpress.org username (Q9) isn't known. Add it to the main file header and `readme.txt`.
- **`bin/build-fixtures.php` is a stub that exits 0**, so `make fixtures-derived` and the PR workflow's `git diff --exit-code tests/fixtures/derived` pass before M1. M1 replaces it.
- **No `composer.lock`.** Packagist is unreachable here, so `composer update` couldn't run. The workflows and `Dockerfile.test` fall back to resolving without a lock. See owner checks.
- Makefile: `ZIP_FILENAME` uses `basename "$PWD"` (UM's `${PWD##*/}` fails under dash, which is `sh` on Debian). `CONTRIBUTING.md` said `make fmt`, which doesn't exist; it now says `make lint-fix`.
- `.phpcs.xml` also excludes `.sandbox/*` and `build/*`.
- `tests/wp-tests-config.php` defines `WP_TESTS_MULTISITE` when the environment variable `WP_TESTS_MULTISITE=1` is set (the plan names that variable; wp-phpunit doesn't read it by itself).
- `.dockerignore` also lists `.sandbox/` and `tests/plugins/`.
- The `latest.yml` deploy job also needs the `min` job.
- Inherited from UM, unchanged and worth watching: `wp-phpunit ^6.8` is paired with `Dockerfile.test`/CI `latest` WordPress (7.x). If CI shows drift between test library and core, bump to `^7.1`.
- M8 says a `0.1.0-beta1` tag should produce a GitHub prerelease zip "(deploy gated off)". With the gate off, the release workflow only builds the zip; the GitHub release step needs `DEPLOY_ENABLED=true`. M8 should decide.

### Owner checks (need a local machine or CI; not run here)

1. `composer update --no-interaction` locally, then **commit `composer.lock`**.
2. `make lint`, `make test-unit`, `make test` (Docker) locally. `make test` was not run: no Docker here.
3. Push the branch and confirm the PR workflow is green, including the PHP 8.0 / WP 6.5 `min` job and the `fixtures` job.
4. `make build && unzip -l build/*.zip`: expect no `tests/`, `bin/`, `docs/`, Docker files, `phpunit*.xml`.
5. `grep -rniI upcoming --exclude-dir={.git,vendor,docs} .` is empty (checked here with `.sandbox` also excluded).
6. Repo settings: leave `DEPLOY_ENABLED` unset until S3/wordpress.org secrets exist. Add your wordpress.org username to `Contributors` (Q9).
7. PHP 8.0 itself was not available here (PHP 8.3.6 only), so the 8.0 compatibility rules were not machine-checked beyond `php -l`; the CI 8.0 job covers that.

---

## Sandbox harness

Purpose: run PHPUnit, phpcs and the WordPress integration suite in the cloud sandbox, where packagist, wordpress.org, Docker Hub, `bmlt.wszf.org` and a MySQL server are all unavailable. GitHub **git clones** work; GitHub's API, `codeload` and release archives do not (403). Not shipped: `.sandbox/` and `vendor/` are gitignored; only `bin/sandbox-test.sh` is committed (and `bin/` is export-ignored).

### Use

```bash
bin/sandbox-test.sh unit [phpunit args...]          # pure unit suite, phpunit-unit.xml
bin/sandbox-test.sh integration [phpunit args...]   # WordPress suite on SQLite, phpunit.xml --testsuite integration
bin/sandbox-test.sh all [phpunit args...]           # both
bin/sandbox-test.sh lint                            # make lint: phpcs with .phpcs.xml + core purity
NM_WITH_CROUTON=1 bin/sandbox-test.sh integration --group crouton
WP_TESTS_MULTISITE=1 bin/sandbox-test.sh integration --group ms-required
bin/sandbox-test.sh setup | reset
```

Examples: `bin/sandbox-test.sh unit --filter Truncation`, `bin/sandbox-test.sh integration --testdox`. Missing pieces are installed on first use; the first run takes about five minutes (Composer clones about 30 GitHub repos), later runs start instantly. `make test-unit` and `make lint` also work as written in the sandbox once `vendor/` exists, because the harness installs into the normal `vendor/`.

### What it installs

| Piece | How | Where |
|---|---|---|
| PHPUnit 9.6.39, PHP_CodeSniffer 3.13.6, yoast/phpunit-polyfills 4.0.0, wp-phpunit 6.9.11 and PHPUnit's dependencies | Composer with a generated `.sandbox/composer.json`: `"packagist.org": false`, one `{"type":"git","url":"https://github.com/<owner>/<repo>.git"}` per package (31 repos), `config.platform.php = 8.0.30` like the real `composer.json`, `preferred-install: source`. Afterwards the `.git` folders in `vendor/` are stripped (6 GB to about 370 MB) | `vendor/` |
| WordPress 6.9.11 | `git clone --depth 1 --branch 6.9.11 WordPress/WordPress` | `.sandbox/wordpress` (`WP_CORE_DIR`) |
| SQLite instead of MySQL | `WordPress/sqlite-database-integration` v3.1.3: plugin copied to `wp-content/plugins/`, its `db.copy` installed as `wp-content/db.php` (the `wp-includes/database` symlink is replaced by a copy) | `.sandbox/wordpress/wp-content` |
| Throwaway DB file | `.sandbox/prepend.php` defines `DB_PATH`; `.sandbox/php.d/sandbox.ini` sets `auto_prepend_file` and `memory_limit`; the runner exports `PHP_INI_SCAN_DIR` so both PHPUnit and the `install.php` child that the WP test bootstrap spawns pick it up. The DB file is deleted before every integration run | `.sandbox/db/test.sqlite` |
| crouton 4.3.6 (only when `NM_WITH_CROUTON=1`) | `git clone --depth 1 --branch 4.3.6 bmlt-enabled/crouton` (CI uses the wp.org zip because a git clone lacks the built JS; the PHP hooks are the same) | `tests/plugins/crouton` (gitignored) |

The repository's `composer.json`, `phpunit.xml`, `phpunit-unit.xml`, `tests/bootstrap.php` and `tests/wp-tests-config.php` are used unchanged: the shipped config reads `WP_CORE_DIR`, and the sandbox points it at `.sandbox/wordpress`.

### Verified here (M0)

- `unit`: 3 tests pass. `integration`: 3 tests pass (WP 6.9.11 on SQLite). `lint`: phpcs 0 errors, 0 warnings.
- Checked with a throwaway test (not committed): `update_option` plus a direct `SELECT option_value`, `esc_like` prefix `DELETE`, transients, per-test rollback, `wp_safe_remote_get` with `pre_http_request` mocked and the unmocked loopback refusal, multisite (`WP_TESTS_MULTISITE=1`: `is_multisite()`, `factory()->blog->create()`, `switch_to_blog`).
- Empty groups (`--group crouton` with no tests) exit 0, so `make test` doesn't fail before M7.
- crouton 4.3.6 loads together with the plugin under `NM_WITH_CROUTON=1`.

### Limits to keep in mind

- SQLite, not MariaDB. Plain `$wpdb` queries, options, transients and transactions behave; MySQL-specific SQL, collation and `LIKE` case rules can differ. Treat CI/Docker (MariaDB) as the source of truth, and note any test that only passes under one engine.
- The sandbox runs PHP 8.3.6, not 8.0. `composer.lock` was resolved here for platform 8.0.30, but runtime is 8.3.
- WordPress is 6.9.11 here; CI's `min` job uses 6.5 and the Docker image uses 7.x.
- No `wp.org`: `bin/install-wp-tests.sh` and `bin/install-test-plugins.sh` are not used in the sandbox.
- Bump versions with `NM_SANDBOX_WP_TAG`, `NM_SANDBOX_SQLITE_TAG`, `NM_SANDBOX_CROUTON_TAG`, then `bin/sandbox-test.sh reset`. Keep the WordPress and wp-phpunit tags equal (the script derives wp-phpunit's constraint from `NM_SANDBOX_WP_TAG`).

---

## M1 Fixtures + ApiClient

Branch `m1-api-client`, cut from `main` at 5c0bbc0 (live fixtures already committed). Built in the cloud sandbox with `bin/sandbox-test.sh`.

### What was built

- Ports and clock: `Contracts\ApiClient`, `Contracts\Clock`, `Wp\SystemClock`, `tests/Unit/Fakes/FixedClock` (moved here from M4 per the review; `FixedClock::atCapture()` freezes it at `_meta.json` `captured_at`).
- Core: `Core\Url` (`normaliseRoot` with crouton's regex and `untrailingslashit`, `isHttpUrl`, `api`), `Core\ApiException`, `Core\InvalidResponse` (extends `ApiException`), `Core\BmltApi` (`serverInfo`, `serviceBodies`, `changes`, `searchByIds` in chunks of 100, `idsInBodies`).
- WordPress: `Wp\WpApiClient` (`wp_safe_remote_get`, timeout 5, UA `Mozilla/5.0 (compatible) +NewMeetingsBMLT`, `limit_response_size` 4194304).
- Test support: `Fakes\Fixtures` (loads live and derived files, skips on a missing live fixture, reads capture ranges from `_calls.tsv`), `Fakes\FixtureApiClient`.
- `bin/build-fixtures.php` (replaces the M0 stub) writes 19 files to `tests/fixtures/derived/`. Running it twice leaves `git diff` clean, and `DerivedFixturesTest::test_committed_derived_files_are_current` re-runs it into a temp dir and compares bytes. `make fixtures-derived` is unchanged.
- `bin/fixture-checks.php` (+ `make fixture-checks`) prints the capture script's "checks" block from the committed fixtures. See "Checks block" below.
- Tests: Unit `UrlTest`, `ClockTest`, `BmltApiTest`, `FixtureApiClientTest`, `FixturesTest`, `DerivedFixturesTest`, `FixtureChecksTest`; Integration `WpApiClientTest`.

### Derived fixtures

Every file is `{"_derived": {"built_by", "source", "edit", ...extras}, "response": <API body>}`; `Fixtures::load('derived/x.json')` returns `response`. Dates are relative to `_meta.json` (`window_start`, `day_d`); synthetic records use IDs 19999, 20500 and 21490-21498, and change IDs from 49000.

| File | Used by (plan) |
|---|---|
| `server-info-aggregator`, `-string`, `aggregator-changes` | BmltApi, M4 aggregator short-circuit |
| `server-info-unlimited`, `window-empty` | M3 truncation, M4 no-search-call |
| `utc-boundary` | M2 exact window start (records at start-1, start, start+1, D-1 23:59:59) |
| `bootstrap-boundary` | M3 `test_max_id_in_records_respects_until` (live bootstrap + 3 synthetic records: one at D-1 23:59:59, two on day D) |
| `restore-published`, `same-second-pair`, `dormancy-expired`, `several-publish-events` | M2 republish checks |
| `truncated-high-id`, `truncated-low-id`, `over-cap` | M3 rules (edited from live meeting 21028's edit records) |
| `legacy-missing-published`, `rollback` | M2 `ChangeRecord` |
| `bodies-two-regions`, `bodies-root-empty-parent` | M2 `ServiceBodyTree`, M4 multiple query bodies |
| `hostile-row` | M6 escaping |

### Deviations from the plan

- **`BmltApi::changes()` returns the raw record rows**, not `ChangeRecord[]`: `ChangeRecord` is an M2 class. It checks that the response is a bare list and that each row has `change_id`, `meeting_id`, `date_int`, `change_type`. M2 maps rows with `ChangeRecord::fromArray`.
- **`BmltApi::idsInBodies()` returns rows** (`[['id_bigint' => '21480'], ...]`), the shape `Watermark::maxIdInSearch(array $rows)` takes (M3 passes the `ids-1155-*.json` files straight in).
- **List parameters are keys ending in `[]` with an array value** (`'meeting_ids[]' => [1, 2]`, `'services[]' => [1155]`), in `ApiClient::get()`, `FixtureApiClient` and `Url::api`.
- **URL building is `Core\Url::api()`**, not inside `WpApiClient`, so the `%5B%5D` encoding is unit-tested without WordPress. `WpApiClient` only sends it.
- **`BmltApi::serverInfo()` throws `InvalidResponse` when `changesPerMeeting` is missing or not a non-negative integer.** Guessing 0 (unlimited) would silently disable the truncation rules. Both captured servers send it.
- **`searchByIds` and `idsInBodies` reject IDs that are not positive integers** (`InvalidArgumentException`; a negative ID would make the server exclude it) and drop duplicates.
- **`FixtureApiClient` does not filter `GetChanges` by `service_body_id`**: the body picks the file, and a body's file already holds its children's records. It refuses (`LogicException`) a call a live file cannot answer: a `start_date` before the file's capture range (read from `_calls.tsv`), a body or meeting with no file, `services[]` other than the captured region. A whole-server call with no `end_date` gives HTTP 500, like the real server. `route()` overrides any of this to serve a derived file.
- **Two derived files the plan doesn't list**, because the capture had no live equivalent: `several-publish-events` (no meeting had two publish events in the window, `meetings with >= 2 events: []`) and `bodies-root-empty-parent` (wszf sends `"0"`, see findings).
- **Derived `server-info-*` files set `google_api_key` to null** (see findings).
- **The "paste the checks block" owner task is replaced by `bin/fixture-checks.php`** (PHP, not shell: no jq needed). It repeats the capture script's lines with its labels, then an "also noted" section.
- Commit trailer is `Co-Authored-By: Claude Sonnet 5.5`, from the session's attribution instruction (it names the model that wrote the code); the agent brief still says Opus 5.5.

### Findings from the committed fixtures

- **Captured 2026-11-14 20:55:30 UTC** (`captured_at` 1794689730). The 30-day window starts 2026-10-15 20:55:30 UTC, so D = 2026-10-15 and D-1 = 2026-10-14. Any test with `FixedClock::atCapture()` sees those days, not today's.
- **Delta S1 does not hold on the fixture server:** the root body (id 1, ZF) has `parent_id` `"0"`, not `""`. Treat both as no parent (the plan already does); `derived/bodies-root-empty-parent.json` covers the `""` form.
- **D-1 (2026-10-14) has no change records on the whole server**, so `end-date-day.json` is `[]` and the newest bootstrap record is 2026-10-13 17:01:20 UTC. Nothing in the live capture sits on the end_date boundary day; `derived/bootstrap-boundary.json` supplies the records.
- Earliest new ID from the bootstrap is 21418 (max id 21417 + 1). All five candidate events (meetings 21429, 21430, 21431, 21479, 21480) are above it. 21429 and 21431 were created and then deleted inside the window, so only 21430, 21479 and 21480 survive in `search-candidates.json`.
- No restore (`restores.json` is `[]`, six extra 30-day chunks scanned), no truncated history in the window, no meeting with two publish events. The only histories at the cap with no creation record are the captured `named-19116` and `named-21028`, both outside the window.
- The aggregator capture worked: `https://aggregator.bmltenabled.org/main_server` reports `aggregator_mode_enabled: true` and GetChanges returns `[]`, as the spec says.
- Counts match the spec: 575 region IDs with `advanced_published=0`, 379 without; `changesPerMeeting` 5; 5 candidate events.
- **`live/server-info.json` contains `google_api_key`** (a Google Maps key, 39 chars). The server publishes it, but it is not in `bin/capture-fixtures.sh`'s `SCRUB`, and GitHub secret scanning flags such keys. I left the live file as committed. See owner checks.
- Scrub check: every `user_name` is `"redacted"`, no `contact_*` value or email address is left (`FixturesTest`).

### Checks block (`php bin/fixture-checks.php`, from the committed fixtures)

```
== checks: fixtures committed in tests/fixtures/live (nothing fetched)
captured_at (_meta.json):                 2026-11-14 20:55:30 UTC (1794689730) from https://bmlt.wszf.org/main_server
window:                                   30 days from 2026-10-15 20:55:30 UTC (D=2026-10-15, start_date=2026-10-14)
GetChanges envelope (expect array):       array
changesPerMeeting:                        5
aggregator_mode_enabled type (wszf):      boolean
bodies with no parent:                    [{"id":"1","parent_id":"0","type":"ZF"}]
scalar types in change records:           ["string"]
scalar types in search results:           ["string"]
end_date day covers (UTC):                empty
bootstrap max id / records:               21417 / 219
region ids all / published:               575 / 379
candidate events / meetings:              5 / 5
meetings with >= 2 events:                []
truncated in window:                      (none)
restore found:                            none (hand-build restore fixture)
records missing a published flag:         0
UTC hour histogram (bootstrap):           00:6 01:17 02:24 03:23 04:13 05:5 06:2 11:4 12:3 13:4 14:10 15:5 16:15 17:14 18:20 19:11 20:21 21:14 22:4 23:4
sizes/timings:                            live/_calls.tsv
aggregator root / flag / changes:         https://aggregator.bmltenabled.org/main_server / true / 0

== also noted
bootstrap newest record:                  2026-10-13 17:01:20 UTC (D-1 = 2026-10-14 has 0 records)
earliest new ID from bootstrap:           21418 (max id 21417 + 1)
candidate event IDs vs earliest new ID:   min 21429, max 21480; all above the boundary: yes
matches _candidates.json:                 yes
window records by type:                   23 (change:15 delete:3 new:5)
bootstrap records missing a flag:         0
search-candidates (published only):       21430 21479 21480
captured histories at the cap:            named-19116: 5 records, creation record absent (truncated); named-21028: 5 records, creation record absent (truncated)
user_name values not "redacted":          0 in 25 files
google_api_key in live/server-info.json:  PRESENT (AIzaSy..., 39 chars): the server publishes it, but it is not in the capture script's scrub list
```

### Test results (sandbox: PHP 8.3.6, WordPress 6.9.11 on SQLite)

- `bin/sandbox-test.sh unit`: 123 tests, 16852 assertions, 0 skipped, 0 failed.
- `bin/sandbox-test.sh integration`: 24 tests (3 from M0, 21 `WpApiClientTest`), 0 skipped, 0 failed.
- `bin/sandbox-test.sh lint`: phpcs 0 errors, 0 warnings; core purity passes.
- `php bin/build-fixtures.php` twice: `git diff` clean.

### Owner checks

1. Decide on `google_api_key` in `tests/fixtures/live/server-info.json`: either leave it (it is public data), or add `google_api_key` to the scrub in `bin/capture-fixtures.sh` and blank it in the committed file before the repo goes public.
2. Locally: `make test-unit`, `make test` (MariaDB, PHP 8.0 in CI). The sandbox ran SQLite and PHP 8.3 only; the 8.0 rules were not machine-checked.
3. Run `make fixture-checks` if you want the block above from your checkout.
4. Push and confirm the `fixtures` CI job (`make fixtures-derived && git diff --exit-code tests/fixtures/derived`) is green.

---

## M2 ChangeLog core algorithm

Branch `m2-changelog`, cut from `main` at b007609. Built in the cloud sandbox with `bin/sandbox-test.sh`.

### What was built

- Core: `ChangeRecord`, `CandidateEvent`, `ChangeLog` (parse, candidateEvents, byMeeting), `HistoryVerdict`, `RepublishCheck` (needsLookup, lookupParams, evaluate, passes), `Window`, `ServiceBodyTree`, `NewMeetingFinder`, `NewMeeting`, `Confirmer`, `Query`.
- Derived fixtures (via `bin/build-fixtures.php`, still byte-reproducible): `moved-meeting.json` (synthetic 21495, created published in 1163, moved to 1158 by a clone of live 19116's move record 46930) and `search-synthetic.json` (search rows for the synthetic IDs, cloned from live 21430's row). Live 19116 is unpublished now, so the search has no row for it.
- Tests: `ChangeRecordTest`, `ChangeLogTest`, `WindowTest`, `RepublishCheckTest`, `NewMeetingFinderTest`, `ConfirmerTest`, `ServiceBodyTreeTest`, `QueryTest`, and `PipelineTest`, which chains steps 1, 2, 3 and 5 over the live capture and pins the golden list. Test helper `Fakes\Records`.

### Golden list, region 1155 (captured window, FixedClock at capture)

Earliest new ID 21418 (bootstrap max 21417 + 1). 5 events, 0 lookups (all five were created published above the boundary). 21429 and 21431 were deleted inside the window, so the search drops them.

| ID | First publish (UTC) | Name | Body | Weekday, time |
|---|---|---|---|---|
| 21480 | 2026-11-10 00:12:25 | Hang in There | 1157 | 4, 09:00 |
| 21479 | 2026-11-10 00:09:21 | Hang in There | 1157 | 4, 09:00 |
| 21430 | 2026-10-24 22:04:48 | The Chatterbox | 1162 | 3, 18:00 |

### Deviations from the plan

- **Exact dormancy cut-off.** `RepublishCheck::evaluate($history, $e, $dormancyMonths)` takes the dormancy period and ignores prior records older than `Window::dormancyStart()` (same UTC time of day, N calendar months earlier, day clamped to month end). The lookup's `start_date` is a whole UTC day, so the server can return up to a day of records from before the period; without the cut a meeting unpublished for 12 months and a few hours would count as a republish. Closest to the spec's "unpublished longer than the dormancy period". The plan's signature had `$cap` instead; M3 adds it.
- **Earliest event is by change_id.** `NewMeetingFinder` picks a meeting's passing event with the lowest change_id and uses its date_int (the plan says "earliest"; change_id is the ordering rule within a meeting).
- `NewMeetingFinder::firstPublishDates()` takes `($events, $verdicts, $eni)` in M2; M3 adds the truncation inputs. It throws `LogicException` when an event that needs a lookup has no verdict, rather than passing it.
- `ChangeRecord::fromArray()` throws `InvalidResponse` (an `ApiException`) on a malformed row, so a refresh treats it as a failed call. `ChangeLog::parse()` dedupes by change_id and sorts ascending, so several query bodies' responses can be concatenated (Delta N4).
- `Confirmer::confirm()` takes an optional fourth argument, the IDs whose date is a truncation estimate (`NewMeeting::viaTruncation()`), and lists a duplicated search row once.
- `Window` adds `boundaryEnd()` (D-1 23:59:59), `dayOf()`, `dayStart()`, `addDays()`, `dormancyStart()`. `ServiceBodyTree` adds `has()` and `parentOf()`. `Query` normalises the root and rejects days or dormancy below 1 and non-positive service IDs.

### Test results (sandbox: PHP 8.3.6, WordPress 6.9.11 on SQLite)

- `bin/sandbox-test.sh unit`: 200 tests, 0 skipped, 0 failed. `integration`: 24 tests, 0 skipped, 0 failed. phpcs 0 errors; core purity passes.
- Mutation spot checks (each reverted): comparing date_int instead of change_id, an exclusive window start, `>` at the dormancy boundary, no exact dormancy cut, earliest-by-date, and no month-end clamp each fail at least one test.

### Owner checks

1. Compare the golden list above (and `tests/fixtures/live/_candidates.json`) with the BMLT admin.

---

## M3 Watermark, truncated history, bootstrap

Branch `m3-watermark`, cut from `m2-changelog`. Built in the cloud sandbox with `bin/sandbox-test.sh`.

### What was built

- Core: `Watermark` (earliestNewId, firstDayReaching, maxIdInRecords, maxIdInSearch, normalise, merge, prune, keepDays) and `Truncation` (isTruncated, truncatedMeetingIds).
- `RepublishCheck::evaluate($history, $e, $dormancyMonths, $cap)` now sets `truncated`; `passes()` requires `id >= earliest new ID` when the history is truncated.
- `NewMeetingFinder::firstPublishDates($events, $verdicts, $truncatedIds, $byMeeting, $eni, $watermark, $windowStart)` and `find()` (same, plus `via_truncation`), `viaTruncation()` for `Confirmer`. Estimate: `max(window start, min(oldest surviving record by change_id, 00:00 UTC of the first watermark day reaching the ID))`; the earlier of event and estimate wins; truncated IDs below the boundary are dropped.
- Derived fixtures: `truncated-zero-to-one.json` (19998 and 21492: four 0 to 0 edits, then 0 to 1, no creation record); `search-synthetic.json` gains rows for 21490, 19999, 21491, 19998, 21492. Builder still byte-reproducible.
- Tests: `WatermarkTest`, `TruncationTest`, `RulesTest`; `PipelineTest` now runs steps 1 to 5 with the bootstrap watermark, today's ID-only search observation and the cap rules.

### Findings

- Captured window, cap 5: **no truncated histories** (`RulesTest::test_region_fixture_truncation_hits`). With a cap of 4, only 21320 would qualify.
- Bootstrap: 219 records, max ID 21417 through 2026-10-14 23:59:59, so the earliest new ID is 21418. Watermark after the refresh: `{2026-10-14: 21417, 2026-11-14: 21480}`.
- Golden list unchanged from M2: 21480, 21479, 21430.

### Deviations from the plan

- **Truncation uses `>=` (Delta N17), as plan §2.4 says, but §6.3 records N17 as "proposed", not approved.** The spec says "exactly". `Truncation::AT_OR_ABOVE_CAP` switches to the spec's rule; `TruncationTest::test_above_cap_after_cap_lowered` pins `>=` and would need updating too. The rules only differ for a meeting above the cap after an admin lowers it.
- `Watermark::earliestNewId()` and `firstDayReaching()` normalise internally, so a caller can't read a dip. Added `merge()` (commutative per-day max, for M4's StateMerger) and `keepDays()` (max days + 1 + 7).
- `NewMeetingFinder` takes `$windowStart` for the clamp (the plan's signature omits it).

### Test results (sandbox: PHP 8.3.6, WordPress 6.9.11 on SQLite)

- `unit`: 224 tests, 0 skipped, 0 failed. `integration`: 24 tests, 0 skipped, 0 failed. phpcs 0 errors; core purity passes.
- Mutation spot checks (each reverted): `==` cap, strict `>` at the boundary (passes and finder), no clamp, event beating the estimate, eni without +1, exclusive `until`, strict watermark reach, no normalise, prune boundary, verdict never truncated: each fails at least one test.

### Owner checks

1. Approve or reject Delta N17 (`>=` vs exactly `changesPerMeeting`).

### Review fixes (on `m3-watermark`, after the independent review of M2..M3)

- **Empty bootstrap.** `Watermark::maxIdInRecords()` returns `null` when no record counts; `normalise()` drops entries below 1, so a stored 0 can never become earliest new ID 1. **For M4:** when the bootstrap yields `null`, save no D-1 entry and skip the truncated-new rule for that refresh. A simple way is to use `Watermark::MAX_ID + 1` as the earliest new ID: then no truncated meeting passes the ID rule, and every created event gets the defensive restore lookup (`PipelineTest::test_empty_bootstrap_sets_no_boundary`: 5 lookups, same three meetings).
- **Oversized IDs.** `maxIdInSearch`, `maxIdInRecords` and `normalise` accept only IDs from 1 to `Watermark::MAX_ID` (an int, or a string of up to 18 digits). A 20-digit ID cast to `PHP_INT_MAX` no longer reaches `+ 1`. **For M4:** catch `\Throwable` (not only `ApiException`) in the refresh failure path.
- **N17 approved by the owner on 2026-11-14.** `Truncation` hard-codes `>=`; the `AT_OR_ABOVE_CAP` toggle is gone. Plan §6 N17 is marked approved, and §6.3 now notes two blind spots: records split across bodies by a move, and a meeting pruned under an older, lower cap.
- New tests: change_id vs date_int ordering with a new derived `clock-skew.json` (21493; the outcome flips from not new to new on day 3), ascending finder keys, the oldest surviving record picked by change_id, truncation counting only the meeting's own records, and the estimate tie keeping the event (`via_truncation` false).
- `ServiceBodyTree::fromApi()` unsets its by-reference loop variable.
- Held, not changed (pending the owner's rule): finding P1, where a truncated meeting's estimate can come from an unpublished edit (`RulesTest` pins 21492 at its oldest record).
- Results: unit 232 tests, integration 24, 0 skipped, 0 failed; phpcs 0 errors; core purity passes.

### Delta P1 (approved by owner 2026-11-14): truncated meetings dated by publish

- `NewMeetingFinder` dates a truncated meeting at or above the earliest new ID from its surviving (window) records. (a) The earliest publish record by change_id, checked for republish and dormancy against the surviving history before it, gives the exact date, if it is inside the window (one on the padding day D-1 makes the meeting not new). (b) The estimate is used only when there is no surviving publish record or that one is a republish, and some surviving record shows the meeting published. (c) Never shown published: not new. The result replaces any event-path result for that meeting. The dead "event beats estimate" branch is gone.
- Interpretation: the owner's (b) names "before.published is 1 on the oldest record, or a 1 to 1 edit". The code uses "the earliest publish is a republish, or there is none, and any surviving record shows published". This covers those cases and a stray record with a missing flag.
- `find()` / `firstPublishDates()` take `$dormancyMonths` as a last argument. `via_truncation` is true only for case (b).
- `RulesTest`: 21492 is now dated by its publish (window day 5), not by its oldest edit (day 1). New tests cover (a), earliest by change_id, (a) before the window, P1 overriding a passing event verdict, (b) after a republish, (b) for 1 to 1 edits, (c), and created unpublished, four 0 to 0 edits, then 0 to 1 (same date with and without the pruned creation record). Plan §2.4 and §6.3 (P1, with proposed spec wording) updated.
- Results: unit 240 tests, integration 24, 0 skipped, 0 failed; phpcs 0 errors; core purity passes.

---

## M4 Refresh orchestration, storage, uninstall

Branch `m4-refresh`, cut from `main` at 478f3ee. An earlier builder was interrupted; its work is the WIP commit 38b0ca6 (Refresher, ListService, StateMerger, StateDelta, ListResult, RefreshResult, RefreshFailed, the Cache/Lock/Logger/StateStore ports, unit fakes, ListServiceTest, RefresherTest, StateMergerTest, `expected/new-1155.json`). This session reviewed it against plan §2–§4 and the M2/M3 "For M4" notes, fixed two points, and built the rest. Built in the cloud sandbox with `bin/sandbox-test.sh`.

### Review of the WIP commit

- Checked against §2.4 (L1–L8, R0–R7), §3.2–§3.4 and the keys table: memo, list transient with generation, per-server failure flag (600 s, not for the budget), lock, last good list, lookup cache key and TTL, bootstrap params (D−30..D−1, no `service_body_id`), window call on each query body merged by change_id, ID-only search, N1 skip, chunks of 100, merge rules, caps and byte budget. These match.
- "For M4" items are in: an empty bootstrap saves no D−1 entry and uses `Watermark::MAX_ID + 1` as the boundary (`test_empty_bootstrap_saves_no_entry`); `Refresher` wraps any `\Throwable` in `RefreshFailed`, and `ListService` catches `\Throwable` around the refresh and the state write.
- **Fixed:** the lock name. `ListService` passed the bare query key; it now passes `lock_{key}` (plan L4, `ListService::lockKey()`), so the transient is `new_meetings_lock_{key}`.
- **Fixed:** a refresh that reused the cached bootstrap result reported its own time in `bootstrapped`; it now keeps the time the GetChanges call ran (found by `OverlapTest`).
- Renamed two tests to the plan's names: `test_cache_hit_no_calls`, `test_force_bypasses_flag`.
- P1 behaviour untouched.

### What was built

- `Wp\TransientCache` (`new_meetings_` prefix, miss = null), `Wp\TransientLock` (60 s, get-then-set, not atomic: Q10/N2), `Wp\OptionStateStore` (non-autoloaded; `mutate()` = direct `SELECT` re-read → fn → normalise + caps + 256 KB budget → `wp_cache_delete` → `update_option(…, false)` → `wp_cache_delete`), `Wp\ErrorLogLogger`.
- `Options`: defaults (`show_area` = `auto`), sanitizer, typed `get()`, `query()` (default list query) and `bumpGeneration()` (Refresh now, N14). `register_setting` itself is M5.
- `Wp\Uninstaller` and `uninstall.php` (guard, `require_once` of the autoloader, `Uninstaller::run()`).
- `Wp\Services` (memoised parts, `reset()`, test seams `useClock()` / `useApiClient()`).
- Integration tests: `OptionStateStoreTest`, `TransientLockTest`, `OverlapTest`, `UninstallTest` (incl. `@group ms-required`), `OptionsTest`, `ServicesTest`. Every integration class calls `Services::reset()` in `set_up()`. `tests/bootstrap.php` now autoloads `tests/Unit/Fakes`, so integration tests drive the real adapters with `FixtureApiClient` and `FixedClock`.

### Deviations from the plan

- **Extra transient `new_meetings_boot_{rootKey}_{Ymd}` (1 day)**, not in §3.3: the bootstrap's max ID per server and D−1, so a refresh that fails or runs out of budget after the bootstrap (or overlaps one) doesn't repeat the 0.8 MB call. An empty result is cached too. Uninstall covers it by prefix.
- **`TransientLock::acquire()` returns true after a miss whatever `set_transient()` returns.** `set_transient()` also returns false when an overlapping request stored the same value in the same second; the lock is advisory, and a double refresh merges.
- **The byte budget is also applied in `OptionStateStore::mutate()`** (`StateMerger::enforceCaps(normalise(...))`), as §2.3 says, on top of `StateMerger::apply()`. The store also drops a cached `notoptions` entry before writing.
- `ListResult::UNCONFIGURED` (no root or services: no call, no log) is an extra status. `StateMerger::recordFailure()` also takes the root. Status keeps `last_error`/`last_error_at` after a later success (each part keeps its newest value), so the panel can show the last error with its time. No `ms` in diagnostics: the Clock has seconds only.
- Options sanitizer choices the plan leaves open: a key missing from the input keeps the stored value (the M5 form must post a hidden `0` before each checkbox); an invalid root keeps the old value and adds a settings error; `services` keeps positive integers only (`absint` would turn `-4` into body 4); `cache_generation` is `max(stored, input)`, so a form post can't lower it and `bumpGeneration()` passes the sanitizer.
- **`Core\Atts` is left for M6.** The plan lists it in both M4's and M6's files; its tests (`AttsTest`) are all in M6, and nothing in M4 needs it (`Options::query()` builds the default query).
- `test_uninstall_php_exits_without_constant` runs `uninstall.php` in a child `php -r` process (no WordPress, no constant) instead of `@runInSeparateProcess`, which would need WordPress bootstrapped again. A mutation without the guard fails it.
- `OverlapTest` stages the race in one process: the outer refresh's last API call runs the inner refresh to completion, and the inner lock check is made to miss with the `transient_{name}` filter. In one process the option cache is shared, so the stale-cache half of merge-on-write is proven by `OptionStateStoreTest::test_mutate_rereads_db`, not by `OverlapTest`.
- `bin/sandbox-test.sh` is committed without the executable bit; run it as `bash bin/sandbox-test.sh …`.

### Test results (sandbox: PHP 8.3.6, WordPress 6.9.11 on SQLite)

- `unit`: 284 tests, 0 skipped, 0 failed.
- `integration --exclude-group crouton,ms-required`: 55 tests, 0 skipped, 0 failed.
- `WP_TESTS_MULTISITE=1 integration --group ms-required`: 1 test, 0 failed (the whole integration suite under multisite: 56, 0 failed). `NM_WITH_CROUTON=1 --group crouton`: no tests yet.
- `lint`: phpcs 0 errors, 0 warnings; core purity passes.
- Mutation spot checks (each reverted): `mutate()` reading `get_option()`, no `wp_cache_delete` before the write, an unescaped LIKE prefix, and `uninstall.php` without its guard each fail a test.

### Owner checks

1. Review and approve the golden list `tests/fixtures/expected/new-1155.json` (21480, 21479, 21430, earliest new ID 21418): M4's done-when.
2. Locally: `make test` (MariaDB). Worth watching there: the `esc_like` patterns in `UninstallTest`, the `autoload` value (`off` on 6.6+, `no` before) and `OptionStateStoreTest`'s direct `$wpdb` writes.
3. P1's approval is still unconfirmed; M4 doesn't change P1 behaviour.

### M4 review fixes (after the independent review of `m4-refresh`)

Each fix has a test that fails without it (checked by reverting each one).

1. **Service bodies.** `BmltApi::serviceBodies()` throws `InvalidResponse` on an empty list or when no row has a usable ID. `Refresher` fails with `REASON_ERROR` when a configured body isn't in the tree. A cached tree that lacks one is fetched again first. Before this, an empty response gave a fresh empty list that replaced the last good one. Trade-off: a wrong body ID in a shortcode now sets the per-server failure flag for 10 minutes, as the review asked. `ServiceBodyTree` reads only scalar `type`/`name` values.
2. `OptionStateStore` also deletes the `alloptions` cache before and after the write, so a row that something else created as autoloaded can't make `update_option()` drop the write.
3. **`\Throwable` catches.** Tests now throw `\Error`/`TypeError` from the client at each call, and from the store's `read()` and `mutate()`. Narrowing any of the five catches to `\Exception` fails a test. `ChangeLog::parse()` can't raise an `\Error` from decoded JSON, so a garbage-rows test pins that it throws only `InvalidResponse`. The window call's `\Error` case covers the parse step.
4. **`root_server`.** It now needs an explicit `http://` or `https://`, rejects a query, fragment or userinfo, and lowercases the scheme and host (the path keeps its case).
5. **Byte budget.** A list dropped for the byte budget leaves `diag.evicted = {reason: byte_budget, bytes}` in its status (`StateMerger::evictedForSize()`). `ListService` logs when the list it just computed can't be kept.
6. **LRU ties.** On equal `computed_at` / `last_seen`, the list, server or failure status being written is never the one evicted. Other ties go by key. Merges still commute except for exact ties at a cap.
7. `OptionStateStore::mutate()` throws when `update_option()` wrote nothing and the DB holds a different value. `ListService` logs it and still serves the list.
8. **`TransientLock`.** It stores a random token. `release()` deletes the lock only while it still holds this request's token, and a shutdown function releases what is still held. A fatal-error test in a child process covers the shutdown release. `OverlapTest`'s simulated race now misses only the inner lock check.
9. **Smaller fixes.**
   - `UninstallTest` seeds the real `new_meetings_lock_{key}`.
   - `services` and `cache_generation` take positive integers of up to 18 digits only: `-9` no longer becomes 9, and an oversized ID is dropped rather than stored as `PHP_INT_MAX`.
   - Clamp fallback is left as is. Plan §3.1 says only "clamp", so a non-numeric value still takes the default, not the stored value.
- **Results:**
  - unit: 295 tests, 0 failed.
  - integration: 61 tests, 0 failed.
  - multisite group: 1 test, 0 failed.
  - phpcs: 0 errors; core purity passes.

---

## M5 Settings page

Branch `m5-settings`, cut at ebc47a2 (M4 build log; worktree `nm-m5-settings`). Built in the cloud sandbox with `bin/sandbox-test.sh`.

### What was built

- `src/Settings.php`: submenu "New Meetings" (slug `new-meetings-bmlt`, cap `manage_options`) on `BmltEnabled_Submenu`; fallback menu at `admin_menu@20` when nobody fired it (creates "Meeting Lists", fires the action, removes the duplicate first item); `register_setting` with `Options::sanitize`; `option_page_capability_new_meetings` pinned to `manage_options`; `enqueue` (select2 and the page script on our hook only); `notices` (missing root and aggregator on every admin screen, crouton inactive on our page only; `manage_options` only; the aggregator notice reads the cached server info, so no HTTP); `handleRefresh` (admin-post, POST, cap then nonce, `wp_unslash` + `sanitize_text_field` on the nonce, redirect with the outcome); `onOptionsUpdated` (a new root clears the old server's state and both servers' failure flags).
- `templates/settings-page.php` (all fields, hidden `0` before the checkbox, token list, separate Refresh now form) and `templates/status-panel.php` (last refresh in the site time zone, count, last error with its time, earliest new ID, query bodies, cap, aggregator, bootstrapped days, cut-off histories).
- Body picker: select2 multi-select labelled `Name (id)` from the cached `bodies_{rootKey}` (one `GetServiceBodies` call when the cache is empty); a saved ID the server no longer lists stays as "Unknown body (id)". On failure, or with no root saved, a text field for comma-separated IDs plus the error.
- select2 4.0.13 `dist/js/select2.min.js` and `dist/css/select2.min.css` from the GitHub tag, under handle `new-meetings-select2`; MIT licence in `js/select2-LICENSE.md`. `js/new-meetings-admin.js` initialises the picker.
- `Wp\Services::resetListService()` (additive, 4 lines): drops only the ListService so Refresh now re-reads the bumped generation without losing the adapters or a test double. `new-meetings-bmlt.php`: two lines at the bottom, `(new NewMeetings\Settings())->register();`.
- Tests: `tests/Integration/SettingsTest.php` (19) and `tests/Integration/Stubs/CroutonAdminStub.php`. The six sanitizer tests the plan lists under M5 already exist in `OptionsTest` (M4), so they are not repeated; `test_saving_runs_the_sanitizer` checks that the registered setting reaches them.

### Deviations from the plan

- **Settings are registered in the plugin file, not inside `is_admin()`.** The hooks (`admin_menu`, `admin_notices`, `admin_post_*`, ...) only fire in the admin anyway, and the integration suite loads the plugin before any screen exists. Cost on the frontend: one object and eight `add_action` calls.
- **The page hook is derived, not stored:** `get_plugin_page_hookname()` equals what `add_submenu_page()` returns, and a stored list leaks between tests through the long-lived plugin instance. Visiting the parent slug directly (fallback menu) renders the page without select2; the top-level link already goes to our page.
- **Refresh now also deletes the cached `info_` and `bodies_` entries**, so a changed change-log cap or a new service body shows up at once. The lookup cache (`rp_`) is kept: it doesn't go stale.
- **Refresh now is a POST form** (a state-changing link would need only a nonce and could be prefetched). It sits outside the options form (no nested forms). The outcome travels as `nm_refresh=<ListResult status>&nm_found=<n>`; the error text is read from the status panel, never from the URL.
- Crouton detection is `Settings::croutonActive()` (`class_exists('Crouton\Controller')`), because `Crouton` (M7) doesn't exist yet. M7 can make it delegate.
- The template token list in the page (`meeting_name`, `weekday`, `start_time`, `location_municipality`, `new_since`, `details_url`) is M6's contract; if M6 names a token differently, edit `Settings::TOKENS`.
- `test_no_crouton_notice_when_crouton_is_active` is in `@group crouton` and skips without crouton.

### Test results (sandbox: PHP 8.3.6, WordPress 6.9.11 on SQLite)

- `unit`: 284 tests, 0 skipped, 0 failed.
- `integration`: 75 tests, 2 skipped (one from earlier milestones, and the crouton-only test), 0 failed. `WP_TESTS_MULTISITE=1 integration`: 75, 1 skipped, 0 failed. `NM_WITH_CROUTON=1 --group crouton`: 1 test, 0 failed.
- `lint`: phpcs 0 errors, 0 warnings; core purity passes.
- Mutation spot checks (each reverted): no nonce check, no `did_action` guard in the fallback, no hook guard in `enqueue`, no `clearServer`, no generation bump, no `remove_submenu_page`, and the crouton notice on every screen each fail a test.

### Owner checks

1. Screenshot of the page with and without crouton (done-when; becomes `assets/screenshot-1.png`): not possible here (no browser). Run `make dev`.
2. M8: credit Select2 (MIT) in `readme.txt`.
3. Locally: `make test` (MariaDB).

---

## M6 Shortcode: compact, full built-in, templates, details links

Branch `m6-shortcode`, cut from `m4-refresh` (M4 head ebc47a2; `main` has no M4 yet). Built in a git worktree with its own sandbox copy, in parallel with M5. Shared files touched: only `new-meetings-bmlt.php` (the body of `showMeetings()`; nothing in `pluginSetup()` or the constructor). `Options` and `Services` are unchanged.

### What was built

- `Core\Atts` (pure): every attribute in the spec plus `dormancy` (N5) and `badge_text`, over the options, with `service_body` as the alias of `services`. `Core\DetailsLink::build()`.
- `Crouton` (`active()`, `options()`): the plan lists it under M7; M6 needs the two reads, so it is here in its smallest form. `active()` goes through the `new_meetings_crouton_active` filter (tests use it; the crouton group needs no stub class).
- `Render\Template`, `Render\CompactList`, `templates/compact-item.php`, `css/new-meetings.css`, `Shortcode`. `new-meetings-bmlt.php::showMeetings()` now calls `Shortcode::render()`.
- Tests: Unit `AttsTest` (15), `DetailsLinkTest` (8; the rows are live `search-candidates.json` rows); Integration `ShortcodeTest` (24: every M6 test named in the plan, plus badge length, template `href`, relative `href`, hostile built-in item, admin hint). `PluginLoadsTest::test_shortcode_registered_on_frontend` now expects the empty text instead of the M0 stub's empty string.

### Behaviour worth knowing

- **Template placeholders.** One pass over the template. A placeholder inside `href`/`src` builds the whole value from raw values, then `esc_url` (a `javascript:` URL becomes empty). Elsewhere `*_link`/`*_url` use `esc_url` and every other field uses `esc_html`; unknown fields are empty; a value is never substituted twice. Then `wp_kses_post`. Fields: every BMLT row key, plus `weekday`, `start_time` (site `time_format`, no zone conversion), `new_since` (the date, "Nov 9", site time zone), `new_since_text` ("New since Nov 9"), `badge_text`, `place` (municipality, or "Virtual"), `area` (empty when `show_area` resolves false), `details_url`. Computed fields win over row keys.
- **show_area auto** looks at the whole list, not the part cut by `limit`, so the label doesn't change with the limit.
- **Full without crouton** is the compact layout with no limit and no "See all". M7 adds the crouton branch in `Shortcode::render()`.
- **Details link:** a blank virtual href falls back to the normal href (as crouton does); a `#fragment` in the href stays at the end; the `&root_server=` value is `rawurlencode`d, and the link is then `esc_url`'d at output (`&#038;` in the HTML).
- Errors: users with `manage_options` see a hint when the root or services are missing, and when the server is an aggregator; everyone else sees `empty_text` only. Refresh errors are never shown on the page.
- `empty_text` default: "No new meetings in the last %d days" ("day" for 1).

### Deviations from the plan

- `Atts::showArea()` takes the meeting list (`showArea(array $meetings): bool`) because `auto` depends on it; `showAreaMode()` returns the setting. `CompactList::render($meetings, $ctx)` has no `Atts` argument (the shortcode puts what it needs in `$ctx`); `Template::render($tpl, $tokens, $row)` as planned.
- `Atts::RANGES` repeats `Options::RANGES` for days, dormancy and limit, because Core can't use the WordPress-side `Options`; `AttsTest::test_ranges_match_options` fails if they drift. `limit="-3"` clamps to 0 (all), like the option; text that isn't a number falls back to the option.
- `Options::get()` already runs `compact_template` through kses on every read, so the kses step in `Template` is defence in depth. `test_kses_after_substitution` calls `Template::render()` directly so it is tested on its own (removing the step fails it).
- Tests that need a changed search row (virtual venue, hostile row) wrap `FixtureApiClient` in a small decorator in `ShortcodeTest` instead of adding a fixture.

### Test results (sandbox: PHP 8.3.6, WordPress 6.9.11 on SQLite)

- `unit`: 307 tests, 0 skipped, 0 failed. `integration --exclude-group crouton,ms-required`: 79 tests, 0 skipped, 0 failed. The whole integration suite under `WP_TESTS_MULTISITE=1`: 80, 0 failed. `lint`: phpcs 0 errors; core purity passes.
- Mutation spot checks (each reverted): no `esc_html`, no `esc_url` on attribute values, no kses after substitution, `auto` ignoring `recursive`, separator always `?`, hybrid treated as virtual, comparing the effective root with the wrong value, `gmdate` instead of `wp_date` each fail at least one test.

### Owner checks

1. `make dev` on Twenty Twenty-Five, with and without crouton (the M6 done-when): not possible here. Put `[new_meetings services="1155"]` in a Shortcode block and check the markup, the "See all" link and a name link.
2. `make test` locally (MariaDB, PHP 8.0 in CI).
3. Decide whether `{{new_since}}` should stay the bare date ("Nov 9"), with `{{new_since_text}}` for "New since Nov 9".

### Unknown service bodies (owner split of M4 review fix 1; branch `fix-unknown-body`)

- **Stays a failure:** an empty or garbled GetServiceBodies response (an empty list, or no row with a usable ID). It still sets the failure transient and keeps the last good list.
- **No longer a failure:** a valid tree that lacks a configured ID. This matches crouton and the sibling plugins.
  - The refresh succeeds. Unknown IDs add no meetings, and known IDs in the same query work as before.
  - The list is cached and kept as last good as usual. There is no failure transient and no 10-minute block.
  - The unknown IDs are recorded as `unknown_services` in the status diag, the last good list entry and the list transient, and are exposed as `ListResult::unknownServices()`.
  - A query with only unknown IDs makes no change-log or search call and saves an empty list with no watermark observation.
- **Who sees it:** for `manage_options` users the shortcode appends `<!-- New Meetings BMLT: service body 9999 is not on https://… -->`. The text is escaped and no `--` can end the comment early. The status panel shows the same text as a "Warning" row. Other users see nothing extra.
- **Cost:** a cached tree that lacks a configured ID is still fetched again on each list refresh, because the body may be new. A permanently unknown ID therefore costs one GetServiceBodies call per list refresh.
- **Tests:**
  - `RefresherTest`: `test_garbled_bodies_fail_the_refresh` now covers the empty and garbled cases. New: `test_unknown_service_is_reported_not_a_failure` and `test_only_unknown_services_give_an_empty_success`.
  - `ListServiceTest`: `test_unknown_service_is_cached_without_failure_flag`.
  - `ShortcodeTest`: the admin comment, escaping, hidden from editors and visitors.
  - `SettingsTest`: `test_status_panel_warns_about_unknown_services`.
- **Results:**
  - unit: 321 tests, 0 failed.
  - integration: 107 tests, 0 failed.
  - multisite group: 1 test, 0 failed.
  - crouton group: 1 test, 0 failed.
  - phpcs: 0 errors; core purity passes.

---

## M7 Crouton page

Branch `m7-crouton-page`, cut from `main` at 4798b34. Built in the cloud sandbox with `bin/sandbox-test.sh`, against real crouton 4.3.6 (`/home/claude/ref/crouton` @8721f73, copied, never modified).

### What was built

- `Core\BmltTabsTag` (pure): `customQuery()` (`&meeting_ids%5B%5D=…`, throws on no IDs), `configQuery()` (the decoded `&meeting_ids[]=…` crouton holds after TableOptions.php:102), `forList()`, `forFinder()` (`service_body_parent="…"`), `forDetails()` (`[bmlt_tabs]`), `cleanValue()`. Passthrough names must match `/^[a-z_]+$/` and can't be `root_server`, `custom_query`, `service_body`, `service_body_parent`; values lose `[`, `]`, `"` and control characters and are double-quoted.
- `CroutonBridge`, built and registered in the plugin constructor and shared with the shortcode through `NewMeetingsBmlt::getInstance()->bridge()`:
  - `swapTag()` on `Crouton_post_content`: scans the text crouton scans with crouton's own tag list plus ours, in source order. It swaps the first non-escaped `[new_meetings … display="full"]` unless a crouton tag that starts crouton comes first. With `?meeting-id=` it swaps in `[bmlt_tabs]` and reads nothing. Otherwise it reads the list and writes the list tag, or the finder tag when the list is empty. No swap when the shortcode has no root or no services, or when crouton is inactive.
  - `filterConfig()` on `crouton_configuration` (priority 20) acts only when this request swapped, on the swapped post (`get_the_ID()` or the queried object), and never with `?croutonjs-emitter=`. In list mode it sets `custom_query` to the IDs and `extra_meetings` to `[]`. In finder mode it sets `custom_query` to `null`. Both modes set `root_server` and recompute `force_rootserver_in_querystring`. Details mode changes nothing.
  - `consume()`: the shortcode gets the swapped tag only inside `the_content`, on the swapped post, with the same attributes, once per `the_content` pass (reset at `the_content` priority 1).
- `Shortcode`: a full shortcode with crouton active asks the bridge first, before reading the list, so the details view makes no API call. It prints `<div class="new-meetings new-meetings-crouton">`, then the notice `<div class="new-meetings-notice">{empty_text}</div>` in the empty state, then `do_shortcode()` of the tag. `Shortcode::emptyTextFor()` is shared with the bridge.
- Harness: `setup_crouton` copies `NM_SANDBOX_CROUTON_SRC` (default `/home/claude/ref/crouton`, no `.git`) into the gitignored `tests/plugins/crouton`, falling back to a GitHub clone, and warns when the version isn't `NM_SANDBOX_CROUTON_TAG`. It adds empty placeholders for the five `croutonjs/dist` files crouton passes to `filemtime()` (TablePublic.php:225-226, MapPublic.php:20-23), because PHPUnit turns the missing-file warning into an exception. CI's wp.org zip has the real files.
- Tests: Unit `BmltTabsTagTest` (6). Integration `tests/Integration/Crouton/CroutonPageTest.php` (22, `@group crouton`): every M7 test named in the plan, plus C1 (trailing slash doesn't force the root), a shortcode root that differs from crouton's, passthrough reaching crouton's config, the spec's end-to-end check (a widget link for the second meeting leads to a details config for that meeting), crouton inactive, first full shortcode only, an escaped shortcode, an unconfigured shortcode, and the filter scoped to the swapped post.

### Crouton behaviour checked in the source (and exercised by the tests)

- The scan runs on `wp_enqueue_scripts`, over `get_post(get_the_ID())->post_content` passed through `Crouton_post_content`. It is never written back (TablePublic.php:165-171, 221-229).
- Crouton starts the first match whose script isn't empty (176-215). With `?meeting-id=`, every match becomes `bmlt_handlebar` with no attributes (177-179). Without it, `bmlt_handlebar` yields no script (351-355). Crouton doesn't skip an escaped `[[bmlt_tabs]]`, so the bridge treats an escaped crouton tag as a starter too.
- The config is built in this order: `shortcode_atts` (407), then the URL overrides any key (410-412), then `getCustomQuery` (519), where the URL beats the attribute, which beats the saved option (TableOptions.php:99-104), then `extra_meetings` (527-535, skipped with `?meeting-id=`), then `force_rootserver_in_querystring` (547), then the filter (554). The details config is `custom_query=&meeting_ids[]=<id>` (356-358).
- Crouton reads `bmlt_tabs_options` once, when it loads (TableOptions.php:113-176). It also writes `meeting_details_href` back to its in-memory copy (TablePublic.php:545). So the tests reach the TablePublic through `$shortcode_tags['bmlt_tabs']`, give it a fresh `TableOptions` after saving crouton's settings, and restore the loaded one afterwards.
- The emitter path (64-67, 98-117) exits, so `test_emitter_untouched` calls the same private `renderTable()` with the emitter's `$_GET`, by reflection.

### Deviations from the plan

- `consume()` returns `{mode, tag, empty_text}` or null, not a string, because the shortcode needs the mode for the notice. `BmltTabsTag` adds `configQuery()`, `forDetails()` and `cleanValue()`.
- **`extra_meetings` is cleared in list mode only**, as plan §2.5 says. The finder in the empty state keeps the site's extra meetings, like the regular finder. The spec says "clear extra_meetings" on this page, but its reason is the list. To clear them in the finder too, move one line in `filterConfig()`.
- N11 (pin `custom_query` on the details view) is not applied: it is still open question Q7. Crouton's own value is kept, so a visitor's `?custom_query=` can still change the details view.
- On `?meeting-id=`, any crouton tag before ours, `bmlt_handlebar` included, blocks the swap, because crouton turns it into the details view (177-179). Our shortcode then prints the built-in list under crouton's details.
- A full shortcode with no root or no services isn't swapped. It shows M6's setup hint or empty text.
- Only inside `the_content`: a builder that renders post content without that filter gets the built-in list.

### Test results (sandbox: PHP 8.3.6, WordPress 6.9.11 on SQLite)

- `unit`: 324 tests, 0 skipped, 0 failed.
- `integration --exclude-group crouton,ms-required`: 103 tests, 0 skipped, 0 failed.
- `NM_WITH_CROUTON=1 integration --group crouton`: 23 tests, 0 failed (22 new, plus M5's notice test). The whole integration suite with crouton loaded: 127 tests, 2 skipped, 0 failed. The crouton group under multisite: 23, 0 failed.
- `WP_TESTS_MULTISITE=1 --group ms-required`: 1, 0 failed. The whole suite under multisite: 127 tests, 23 skipped (the crouton group without crouton), 0 failed.
- `lint`: phpcs 0 errors; core purity passes.
- Mutation spot checks (each reverted). Each of these fails at least one crouton-group test:
  - no list `custom_query`
  - no `extra_meetings` reset
  - no root reset
  - no `force_rootserver_in_querystring` recompute
  - the details view falling through to list mode, or computing the list
  - no emitter bail
  - the filter not scoped to the post
  - no `the_content` check
  - no once-per-pass flag
  - `""` instead of `null` in the finder
  - `bmlt_handlebar` counted as a starter
  - escaped `[[new_meetings]]` swapped

### Owner checks (manual, `make dev`, crouton installed from the wp.org zip so `croutonjs/dist` is built)

1. Page with `[new_meetings services="1155" display="full"]`: crouton's table lists exactly the new meetings (21480, 21479, 21430 at capture time). In the network tab, GetSearchResults carries `meeting_ids[]=` and no `services[]=`.
2. In that table, open a meeting that isn't first: the details view shows the clicked meeting. Go back.
3. Widget `[new_meetings services="1155" limit="3"]` on another page: click an in-person and a virtual meeting; each opens its own details.
4. Add `?custom_query=%26services%5B%5D%3D1`, then `?root_server=https%3A%2F%2Fexample.org` to the page URL: the table doesn't change, and the console shows no errors.
5. Empty state (`days="1"` on a day with no new meeting): the notice sits above the regular finder, which lists the region's meetings including its areas.
6. A widget with a different `root_server` attribute than crouton's: its link carries `&root_server=` and the details load from that server.
7. Fallbacks: put `[bmlt_tabs]` before the shortcode, then the shortcode in a sidebar Shortcode block, then deactivate crouton. Each time our shortcode shows the built-in list and the page has no JS errors.
8. Passthrough: `view_by="city" has_areas="1"` changes crouton's view; the map and filters work.
9. Locally: `make test`. The crouton run uses the wp.org zip, with its built dist files.

---

## M8 Release prep

Branch `m8-release`, cut from `main`. Built in the cloud sandbox.

### What was built

- `readme.txt` in UM's sections: Description, Usage (every attribute with its default, from `Core\Atts` and `Options::defaults()`), Crouton, Compact template (tokens, CSS hooks), FAQ, Installation, Screenshots captions, Credits (Select2 4.0.13, MIT), Changelog `= 1.0.0 =`. `Contributors` stays `bmltenabled` (the maintainer adds their wordpress.org username).
- Version 1.0.0 in the header, `NEW_MEETINGS_VERSION` and `Stable tag`; Requires at least 6.5, Requires PHP 8.0. `PluginLoadsTest::test_versions_agree` keeps the three in step.
- `.gitattributes` export-ignore for every dev file. `make build` zip holds only the main file, `index.php`, `uninstall.php`, `license.txt`, `readme.txt`, `src/`, `css/`, `js/`, `templates/`.
- `docs/release-checklist.md`: the owner's commands, browser checks from M5 to M7, screenshots, GitHub repo and secrets, beta tag, M9 staging.

### Deviations

- **Tested up to: 6.9**, the sandbox WordPress (6.9.11). CI and Docker use 7.x; the owner confirms.
- The settings page is under Meeting Lists, New Meetings (not the Settings menu); the readme says so.
- The beta tag is `v1.0.0-beta1` (the plan said `0.1.0-beta1`). The checklist sets `DEPLOY_ENABLED=true` for it: beta tags make a GitHub prerelease and skip wordpress.org.
- `bin/acceptance.sh` is M9's and does not exist yet; the checklist names it.
- Not run here: the wp.org readme validator and `gh-release-notes.sh` (no network).
- The `crouton_integration` option exists in `Options` but has no settings field or use in the code; the readme doesn't mention it.

### Owner checks

See `docs/release-checklist.md`, section 0 for decisions.

### M7 review fixes (branch `m7-fixes`, after the independent review; approved by the owner)

Each fix has a crouton-group test that fails when the fix is reverted (checked one by one).

1. **Multi-line shortcode.** `swapTag()` skips a `[new_meetings]` whose attribute text holds `\r`, `\n` or a no-break space, because wpautop puts `<br />` into it before the handler runs. The page gets the built-in list and loads no crouton assets (`test_multiline_shortcode_not_swapped`). The readme now says to keep the shortcode on one line. Review nit 4 is also fixed: ours is skipped inside an HTML comment, which WordPress doesn't render. Crouton's own tags still count there, because crouton scans the raw text (`test_shortcode_in_html_comment_not_swapped`).
2. **Unknown services on the crouton page.**
   - The swap carries `ListResult::unknownServices()`, and admins get the same HTML comment in list and finder modes (`test_unknown_services_comment_on_crouton_page`).
   - The empty-state finder uses only the known IDs (`test_finder_uses_known_services_only`).
   - When none is known, the finder is `[bmlt_tabs …passthrough]` with no `service_body_parent`, so crouton uses its saved bodies (TablePublic.php:418-437), on crouton's saved root (`BmltTabsTag::forSavedFinder()`, `test_finder_all_unknown_uses_crouton_settings`). An empty or unknown parent is never written.
3. **Q7/N11, decided.** On `?meeting-id=` the filter sets `custom_query` to `&meeting_ids[]=<id>` when the ID is a positive integer. A visitor's `?custom_query=` can no longer change the details view. `root_server` is still left alone (Delta C2). This replaces the M7 deviation that left N11 unapplied (`test_details_ignores_url_custom_query`). Plan §2.5, §6 N11 and §7 Q7 are updated.
- Test note: crouton migrates saved settings that have no `crouton_version`, and that migration empties `service_bodies` (TableOptions.php:152-160). A test that saves crouton's settings must set `crouton_version` to `4.2`.
- Results:
  - unit: 328 tests, 0 failed.
  - integration: 108 tests, 0 failed.
  - crouton group: 29, 0 failed.
  - whole suite with crouton: 138, 2 skipped.
  - multisite: ms-required 1, 0 failed; whole suite 138, 29 skipped (the crouton group without crouton); crouton group 29, 0 failed.
  - phpcs and core purity: clean.
