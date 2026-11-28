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

