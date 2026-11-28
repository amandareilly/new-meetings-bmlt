#!/usr/bin/env bash
# bin/capture-fixtures.sh: capture live BMLT fixtures for New Meetings BMLT tests.
# Run from the repo root on a machine that can reach the root server (e.g. your Mac):
#   bash bin/capture-fixtures.sh
#   DAYS=45 RESTORE_MONTHS=0 bash bin/capture-fixtures.sh      # overrides
# Needs bash 3.2+, curl, jq 1.6+ (brew install jq). Every GetChanges call is bounded by
# service_body_id, meeting_id or end_date: an unbounded whole-server GetChanges returns HTTP 500.
set -euo pipefail

ROOT="${ROOT:-https://bmlt.wszf.org/main_server}"   # default: the server the committed fixtures come from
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
  | (if has("google_api_key") then .google_api_key = "" else . end)
  | with_entries(if (.key|test("^contact_")) and (.value|type)=="string" and .value != ""
      and (.value|startswith("***")|not) then .value = "redacted" else . end)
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
