#!/usr/bin/env bash
# bin/acceptance.sh: M9 staging checks for New Meetings BMLT (docs/build-plan.md, M9).
#
#   bash bin/acceptance.sh https://<staging-host> /new-meetings/ /<widget-page-path>/ [LIMIT]
#
# PAGE is the page with [new_meetings ... display="full"] (crouton active). WIDGET is a page whose compact
# list's services are inside PAGE's (for example an area of PAGE's region). LIMIT is that list's limit
# (default 5, the plugin's default). Press Refresh now in the admin first: curl can't.
# Needs bash 3.2+, curl and grep (plus awk, sort, tr). Exits 1 if any check fails.
set -u

if [ $# -lt 3 ]; then
    sed -n '4,9p' "$0" | sed 's/^# \{0,1\}//'
    exit 2
fi
BASE=${1%/}
PAGE=$2
WIDGET=$3
LIMIT=${4:-5}

pass=0
fail=0
ok() { echo "PASS  $*"; pass=$((pass + 1)); }
bad() { echo "FAIL  $*"; fail=$((fail + 1)); }
fetch() { curl -sS --max-time 30 "$1"; }
# The custom_query and root_server crouton prints in its inline config.
custom_query() { grep -oE '"custom_query":("[^"]*"|null)' | head -1; }
root_server() { grep -oE '"root_server":"[^"]*"' | head -1; }
# Meeting IDs in the compact list's links (details links end in meeting-id=<id>).
list_ids() { grep -oE 'meeting-id=[0-9]+' | cut -d= -f2 | sort -u; }
sep() { case "$1" in *\?*) echo '&' ;; *) echo '?' ;; esac; }

page_html=$(fetch "$BASE$PAGE") || { bad "could not fetch $BASE$PAGE"; page_html=''; }
widget_html=$(fetch "$BASE$WIDGET") || { bad "could not fetch $BASE$WIDGET"; widget_html=''; }
page_cq=$(printf '%s' "$page_html" | custom_query)
page_root=$(printf '%s' "$page_html" | root_server)

if [ -z "$page_cq" ]; then
    bad "$PAGE has no crouton config: is crouton active and the shortcode display=\"full\" in the page content?"
fi

# 1. The widget lists no more than its limit.
items=$(printf '%s' "$widget_html" | grep -o 'class="new-meetings-item"' | wc -l | tr -d ' ')
if [ "$items" -le "$LIMIT" ]; then
    ok "widget lists $items meeting(s), limit $LIMIT"
else
    bad "widget lists $items meetings, limit $LIMIT"
fi

# 2. The page's crouton config has meeting_ids[]= for every ID in the widget's list.
widget_ids=$(printf '%s' "$widget_html" | list_ids)
if [ -z "$widget_ids" ]; then
    echo "SKIP  widget lists no meetings, so there is nothing to look for in the page config"
else
    missing=''
    for id in $widget_ids; do
        case "$page_cq" in *"meeting_ids[]=$id&"* | *"meeting_ids[]=$id\""*) ;; *) missing="$missing $id" ;; esac
    done
    if [ -z "$missing" ]; then
        ok "page config $page_cq has every widget ID:" $widget_ids
    else
        bad "page config $page_cq lacks widget ID(s):$missing"
    fi
fi

# 3. ?meeting-id=<first> returns the details config for that meeting.
first=$(printf '%s' "$page_cq" | grep -oE 'meeting_ids\[\]=[0-9]+' | head -1 | cut -d= -f2)
[ -n "$first" ] || first=$(printf '%s\n' $widget_ids | head -1)
if [ -z "$first" ]; then
    echo "SKIP  no meeting ID to open (no new meetings): ?meeting-id= not checked"
else
    det=$(fetch "$BASE$PAGE$(sep "$PAGE")meeting-id=$first")
    det_cq=$(printf '%s' "$det" | custom_query)
    if [ "$det_cq" = "\"custom_query\":\"&meeting_ids[]=$first\"" ]; then
        ok "?meeting-id=$first returns the details config for $first"
    else
        bad "?meeting-id=$first returned config ${det_cq:-(none)}"
    fi
fi

# 4. ?custom_query= and ?root_server= in the URL leave the config unchanged.
for q in 'custom_query=%26services%5B%5D%3D1' 'root_server=https%3A%2F%2Fexample.org'; do
    h=$(fetch "$BASE$PAGE$(sep "$PAGE")$q")
    c=$(printf '%s' "$h" | custom_query)
    r=$(printf '%s' "$h" | root_server)
    if [ -n "$page_cq" ] && [ "$c" = "$page_cq" ] && [ "$r" = "$page_root" ]; then
        ok "?${q%%=*}= leaves custom_query and root_server unchanged"
    else
        bad "?${q%%=*}= changed the config: ${c:-(none)} ${r:-(none)} (was $page_cq $page_root)"
    fi
done

# 5. Two cached loads in a row are each under one second.
for path in "$PAGE" "$WIDGET"; do
    for i in 1 2; do
        t=$(curl -sS -o /dev/null --max-time 30 -w '%{time_total}' "$BASE$path")
        if awk -v t="$t" 'BEGIN { exit !(t < 1) }'; then
            ok "$path load $i: ${t}s"
        else
            bad "$path load $i: ${t}s (1 s or more)"
        fi
    done
done

echo "--- $pass passed, $fail failed"
[ "$fail" -eq 0 ]
