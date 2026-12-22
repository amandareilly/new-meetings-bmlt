# Release checklist: New Meetings BMLT 1.0.0

Run in a terminal on macOS or Linux (bash or zsh). Replace `<github-user>` and the other `<...>` values. Work in a checkout of the `main` branch that contains M8.

## 0. Decide first

- [x] `Contributors:` in `readme.txt` and in the `new-meetings-bmlt.php` header: `talknerdy2mee` only.
- [x] `Tested up to: 7.1` in `readme.txt` (tests pass on WordPress 7.1.4).
- [x] `tests/fixtures/live/server-info.json`: `google_api_key` is blank in the committed file, and `bin/capture-fixtures.sh` blanks it on capture.
- [ ] `{{new_since}}` is the bare date ("Nov 9"); `{{new_since_text}}` is "New since Nov 9". Keep both, or say what to change.
- [x] Open question Q7 (pinning `custom_query` on crouton's details view) is applied: on `?meeting-id=` the details view ignores a visitor's `?custom_query=` (see the M7 review fixes in `docs/build-log.md`).

## 1. Composer lock

```bash
composer update --no-interaction
git add composer.lock
git commit -m "Add composer.lock"
```

`composer.lock` is export-ignored, so it does not go in the zip.

## 2. Lint and tests

Docker Desktop must be running.

```bash
make lint
make test-unit
make test            # three Docker runs: default groups, crouton group, multisite group
```

The three runs inside `make test` are also available one by one:

```bash
docker compose -f docker-compose.test.yml run --rm --build test --exclude-group crouton,ms-required
docker compose -f docker-compose.test.yml run --rm -e NM_WITH_CROUTON=1 test --group crouton
docker compose -f docker-compose.test.yml run --rm -e WP_TESTS_MULTISITE=1 test --group ms-required
docker compose -f docker-compose.test.yml down
```

Expected: no failures. The sandbox saw 327 unit tests, 108 default integration tests, 23 crouton-group tests and 1 multisite-group test. Report any failure that mentions MariaDB, `esc_like`, or `autoload`: the sandbox ran SQLite.

Optional checks:

```bash
make fixture-checks                              # prints the capture checks block
make fixtures-derived && git diff --exit-code tests/fixtures/derived
```

## 3. Package check

```bash
make build
unzip -Z1 build/new-meetings-bmlt.zip | sort
unzip -Z1 build/new-meetings-bmlt.zip | grep -v '^new-meetings-bmlt/' && echo "FILES OUTSIDE THE FOLDER" || echo "all inside new-meetings-bmlt/"
unzip -Z1 build/new-meetings-bmlt.zip | grep -E '^new-meetings-bmlt/((tests|bin|docs|vendor|\.sandbox|\.github|assets)/|.*(composer|phpunit|Dockerfile|docker-compose|Makefile|CONTRIBUTING|\.phpcs))' && echo "FOUND DEV FILES" || echo "zip is clean"
grep -rniI upcoming --exclude-dir={.git,vendor,docs,.sandbox,build} . | head
```

Expected: `all inside new-meetings-bmlt/`, `zip is clean`, and nothing from the grep. Inside the `new-meetings-bmlt/` folder the zip holds only `new-meetings-bmlt.php`, `index.php`, `uninstall.php`, `license.txt`, `readme.txt`, `src/`, `css/`, `js/` and `templates/`. The folder means WordPress installs it as `wp-content/plugins/new-meetings-bmlt` whatever the zip file is called. `make build` packages the last commit, so commit first. (`ZIP_PREFIX= make build` makes the flat zip the wordpress.org deploy uses; the release workflow builds both.)

Version check (all four must say 1.0.0):

```bash
grep -n "^Version:" new-meetings-bmlt.php
grep -n "NEW_MEETINGS_VERSION =" new-meetings-bmlt.php
grep -n "^Stable tag:" readme.txt
grep -n "^= 1.0.0 =" readme.txt
```

Validate the readme: paste `readme.txt` into https://wordpress.org/plugins/developers/readme-validator/ (the done-when for M8 is "clean").

## 4. Manual checks in a browser (`make dev`)

```bash
make dev                 # WordPress on http://localhost:8080, MariaDB, WP_DEBUG on
```

`docker-compose.yml` mounts the parent folder of the repo as `wp-content/plugins`, so the checkout folder must be named `new-meetings-bmlt`. Open http://localhost:8080, finish the install, use Twenty Twenty-Five, and activate New Meetings BMLT.

Install crouton 4.3.6 from the wordpress.org zip (it has the built JS), into the same plugins folder, in a second terminal:

```bash
cd "$(git rev-parse --show-toplevel)/.."
curl -LO https://downloads.wordpress.org/plugin/crouton.4.3.6.zip
unzip -q crouton.4.3.6.zip && rm crouton.4.3.6.zip
```

Activate crouton in Plugins. For the without-crouton checks, deactivate it again.

### M5: settings page (Meeting Lists, New Meetings)

1. With no root server saved, an admin notice says so on every admin screen. With crouton inactive, the page shows a crouton notice.
2. Enter your root server URL and save (to reproduce the test data, use the fixture server `https://bmlt.wszf.org/main_server/` with region `1155`). The service body picker lists names as `Name (id)`. Choose your region, `<REGION>`, and save.
3. Press Refresh now: the page returns with the outcome, and the status panel shows the last refresh, the count (3 at capture time), the earliest new ID and no error.
4. Enter `https://bmlt.invalid/main_server` and save: a notice or error appears, the picker falls back to a text field, and the old state is not shown for the new server.
5. Take screenshot 1 (see section 5).

### M6: shortcode, compact list, templates

1. On a page, add a Shortcode block: `[new_meetings services="<REGION>"]`. Check the list markup, the badge, the "See all new meetings" link (set "New meetings page" in settings first), and a name link.
2. Repeat with crouton deactivated: the list shows, name links are not links.
3. `[new_meetings services="<REGION>" limit="3" show_area="1"]`, then `limit="0"`.
4. Put a template in the Compact template setting (`<strong>{{meeting_name}}</strong>: {{weekday}} {{start_time}} {{new_since_text}}`) and check the output: each meeting is one `<li class="new-meetings-item">` with no `<li>` nested inside it. Add a `<script>` to it: it must not appear.
5. As an administrator, use `services="9999"`: view source for the `<!-- New Meetings BMLT: service body 9999 ... -->` comment. Log out: the comment is gone.
6. Decide on `{{new_since}}` (section 0).

### M7: crouton page

1. Page with `[new_meetings services="<REGION>" display="full"]`. Crouton's table lists exactly the new meetings (on the fixture server at capture time: 21480, 21479, 21430). In the browser network tab, GetSearchResults carries `meeting_ids[]=` and no `services[]=`.
2. Open a meeting that is not the first one: the details view shows the clicked meeting. Go back.
3. Widget (or another page) with `[new_meetings services="<REGION>" limit="3"]`: click an in-person and a virtual meeting. Each opens its own details.
4. Add `?custom_query=%26services%5B%5D%3D1`, then `?root_server=https%3A%2F%2Fexample.org` to the page address. The table does not change and the console shows no errors.
5. Empty state: `[new_meetings services="<REGION>" display="full" days="1"]` on a day with no new meeting. The notice sits above the regular finder, which lists the region's meetings including its areas.
6. A widget with a root server other than crouton's (`root_server="https://other.example/main_server"`): its links carry `&root_server=` and the details load from that server.
7. Fallbacks: put `[bmlt_tabs]` before the shortcode, then put the shortcode in a sidebar Shortcode block, then deactivate crouton. Each time the built-in list shows and the page has no JavaScript errors.
8. Passthrough: `view_by="city" has_areas="1"` changes crouton's view; the map and filters work.

### Uninstall

Deactivate and delete the plugin in the admin. Then check that the options are gone:

```bash
docker compose exec db mariadb -uwordpress -pwordpress wordpress -e "SELECT option_name FROM wp_options WHERE option_name LIKE '%new_meetings%';"
```

Expected: no rows.

## 5. Screenshots to capture

Save as PNG, about 1280 px wide, with the file names below. Put them in `assets/` (export-ignored). wordpress.org takes screenshots from the plugin's SVN `assets` folder, and `deploy-wordpress.sh` does not copy them there: after the plugin is approved, upload them once by hand (see section 9). Use the Twenty Twenty-Five theme and `https://bmlt.wszf.org/main_server/`, body 1155.

| File | Contents (matches the readme caption) |
|---|---|
| `assets/screenshot-1.png` | Meeting Lists, New Meetings settings page: root, service body picker with a region selected, days/dormancy/limit, and the status panel with a good last refresh. Crouton active (no notice). |
| `assets/screenshot-2.png` | The compact list in a sidebar widget or a page: three meetings with badge, weekday and time, city, and the "See all new meetings" link. |
| `assets/screenshot-3.png` | A page with `display="full"`: crouton's table listing only the new meetings. |
| `assets/screenshot-4.png` | The empty state: the notice ("No new meetings in the last 1 days") above crouton's regular meeting finder. |

```bash
mkdir -p assets
# move the four files into assets/, then:
ls -l assets/screenshot-*.png
git add assets && git commit -m "Add screenshots"
```

## 6. GitHub repo and CI

Install and sign in to the GitHub CLI once: `brew install gh && gh auth login`.

Done: the repo is https://github.com/amandareilly/new-meetings-bmlt (public), created with `gh repo create new-meetings-bmlt --public --source=. --remote=origin --push`.

Workflows:

| Workflow | Trigger | Jobs |
|---|---|---|
| `pull-request` | pull request to `main` | lint, fixtures, test on PHP 8.3/8.4/8.5, `test (PHP 8.0, WP 6.5)` |
| `latest` | push to `main` | lint, the same tests, `package` (an installable plugin zip on the run page, under Artifacts, kept 30 days: upload it as it is in Plugins, Add New, Upload Plugin; downloading needs a GitHub login) |
| `release` | any tag | lint, the same tests, `package` (GitHub release; wordpress.org for non-beta tags once the secrets exist) |

Change things through a pull request so CI runs first:

```bash
gh pr create --fill
gh pr checks --watch
```

Secrets: none are needed for CI, the build artifact or GitHub releases (they use the built-in `GITHUB_TOKEN`). The wordpress.org step needs two, set only after wordpress.org approves the plugin (section 9). Each command prompts for its value:

```bash
gh secret set WORDPRESS_USERNAME --repo amandareilly/new-meetings-bmlt
gh secret set WORDPRESS_PASSWORD --repo amandareilly/new-meetings-bmlt
```

Until `WORDPRESS_PASSWORD` exists, a non-beta tag still makes the GitHub release and shows a notice that wordpress.org was skipped.

## 7. Tag the beta

Do this only after sections 1 to 6 pass and `main` has everything merged.

Tags are the plugin version with no `v`, as in the other BMLT plugins: `1.0.0-beta1`, then `1.0.0`. `deploy-wordpress.sh` refuses a tag that differs from `Version:` (a `v1.0.0` tag against `Version: 1.0.0` fails).

```bash
git checkout main && git pull
make build && unzip -Z1 build/new-meetings-bmlt.zip | wc -l
git tag 1.0.0-beta1
git push origin 1.0.0-beta1
gh run watch
gh release view 1.0.0-beta1
```

The release workflow lints, runs the tests, builds the zip, and creates a GitHub prerelease with the notes from the `= 1.0.0 =` changelog. The release asset is `new-meetings-bmlt.zip`. A tag containing `beta` skips the wordpress.org step. Download the release zip for M9:

```bash
gh release download 1.0.0-beta1 --pattern '*.zip' --dir ~/Downloads
```

Check on a clean WordPress 6.5 / PHP 8.0 site (the M8 done-when):

```bash
docker run -d --name nm-clean-db -e MARIADB_ROOT_PASSWORD=r -e MARIADB_DATABASE=wp -e MARIADB_USER=wp -e MARIADB_PASSWORD=wp mariadb:10.11
docker run -d --name nm-clean-wp --link nm-clean-db:db -p 8090:80 -e WORDPRESS_DB_HOST=db -e WORDPRESS_DB_USER=wp -e WORDPRESS_DB_PASSWORD=wp -e WORDPRESS_DB_NAME=wp -e WORDPRESS_DEBUG=1 wordpress:6.5-php8.0-apache
# open http://localhost:8090, install WordPress, upload the zip in Plugins, Add New, Upload; activate; no notices or errors
docker rm -f nm-clean-wp nm-clean-db
```

## 8. Acceptance check on a staging site

1. Use any non-production WordPress site (a staging copy of a live site, or a fresh install) running PHP 8.0+ and WordPress 6.5+, with outbound HTTPS to the root server allowed. Set it to discourage search engines.
2. Install the beta zip: Plugins, Add New, Upload `new-meetings-bmlt.zip` from the `1.0.0-beta1` release. Install and activate crouton (4.3.6 tested).
3. Settings: your root server URL and a region (or other parent) service body `<REGION>`. Create a page "New Meetings" with `[new_meetings services="<REGION>" display="full"]`. Add a widget with `[new_meetings services="<AREA>" limit="3"]`, where `<AREA>` is a child of `<REGION>`. Set "New meetings page" to the new page.
4. Press Refresh now in Meeting Lists, New Meetings (curl cannot do this). The status panel shows no error.
5. Run the acceptance script (it needs bash 3.2+, `curl` and `grep`). The last argument is the widget's `limit` (default 5):

```bash
bash bin/acceptance.sh https://<staging-host> /new-meetings/ /<widget-page-path>/ 3
```

   It checks: the widget lists no more than its limit; the page's crouton config has `meeting_ids[]=` for every ID the widget lists; `?meeting-id=<first>` returns the details config for that meeting; `?custom_query=...` and `?root_server=...` leave the config's `custom_query` and `root_server` unchanged; two cached loads of each page are each under one second. It prints PASS or FAIL per check and exits 1 if any check fails. Run on 1.0.0-beta1 on 2026-11-27: 9 passed on a classic theme (Blocksy) and on Twenty Twenty-Five.
6. Compare the list with a fresh capture and the BMLT admin by hand:

```bash
ROOT=https://<your-root>/main_server REGION=<REGION> make fixtures   # needs curl and jq; captures into tests/fixtures/live
git diff --stat tests/fixtures/live/_candidates.json            # don't commit a capture from another server
```

7. Outage drill: set the root to `https://bmlt.invalid/main_server` on a test page. The first view shows the last good list or the empty text, and logs. The second view makes no request (the status panel shows the error). Restore the root.
8. Browser check: click two widget links (one in-person, one virtual) and confirm each opens the clicked meeting.
9. Deactivate, then reactivate the plugin: the status panel, list and settings are unchanged.
10. Sign off on the list, the outage drill, both clicks and the reactivation check. Then delete the staging site.

## 9. Final release (after sign-off)

- [ ] Submit the plugin at https://wordpress.org/plugins/developers/add/ with the beta zip (review takes days; the slug `new-meetings-bmlt` must be approved before deploy works).
- [ ] After approval, set `WORDPRESS_USERNAME` and `WORDPRESS_PASSWORD` (section 6), then:

```bash
git checkout main && git pull
git tag 1.0.0
git push origin 1.0.0
gh run watch
```

A tag without `beta` runs the wordpress.org deploy step. Check https://wordpress.org/plugins/new-meetings-bmlt/ afterwards.

- [ ] Upload the screenshots to SVN `assets/` once (the deploy script only writes `trunk` and `tags`):

```bash
svn co https://plugins.svn.wordpress.org/new-meetings-bmlt/assets nm-svn-assets
cp assets/screenshot-*.png nm-svn-assets/
svn add --force nm-svn-assets/screenshot-*.png
svn ci nm-svn-assets -m "Add screenshots" --username talknerdy2mee   # prompts for the password
rm -rf nm-svn-assets
```
