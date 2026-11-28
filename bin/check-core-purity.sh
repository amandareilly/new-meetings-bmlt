#!/usr/bin/env bash
#
# Fail if src/Core contains a WordPress call or a local-time call.
# Core classes are pure PHP: they use the injected Clock, gmdate() and UTC-explicit DateTimeImmutable.
# Comment-only lines are ignored. Run by `make lint`.
#
# usage: bash bin/check-core-purity.sh [dir]     (default: src/Core)

set -u

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DIR="${1:-$ROOT/src/Core}"

if [ ! -d "$DIR" ]; then
	echo "check-core-purity: $DIR does not exist yet, nothing to check."
	exit 0
fi

FAIL=0

# Matches "path:line:" followed by a comment-only line.
COMMENT_LINE='^[^:]+:[0-9]+:[[:space:]]*(\*|//|#|/\*)'

# report <label> <hits>
report() {
	if [ -n "$2" ]; then
		echo "check-core-purity: $1"
		echo "$2"
		FAIL=1
	fi
}

# check <label> <extended regex>
check() {
	local hits
	hits="$(grep -rnE --include='*.php' -e "$2" "$DIR" | grep -vE "$COMMENT_LINE" || true)"
	report "$1" "$hits"
}

# The class excludes identifier characters, "$", ">" and ":" on the left, so method calls
# ($x->date(), Foo::date()) and longer names (gmdate, my_time) don't match.
LEFT='(^|[^A-Za-z0-9_>:$\\])'

check "WordPress function call in src/Core" \
	"${LEFT}(wp_[a-z_]+|get_option|update_option|delete_option|[a-z_]*_transient|add_action|add_filter|apply_filters|do_action|esc_[a-z_]+|__|_e|_x|_n|is_admin)[[:space:]]*\\("
check "WordPress global or superglobal in src/Core" \
	'\$wpdb|\$_GET|\$_POST|\$_SERVER|\$_REQUEST|\$_COOKIE'
check "local-time function in src/Core (use Clock::now() or gmdate())" \
	"${LEFT}(time|date|mktime|strtotime|date_default_timezone_get|date_default_timezone_set)[[:space:]]*\\("

# DateTime / DateTimeImmutable constructors must name UTC on the same line.
hits="$(grep -rnE --include='*.php' -e 'new[[:space:]]+\\?DateTime(Immutable)?[[:space:]]*\(' "$DIR" \
	| grep -vE "$COMMENT_LINE" | grep -vE "DateTimeZone[[:space:]]*\([[:space:]]*['\"]UTC['\"]" || true)"
report "DateTime without an explicit new \\DateTimeZone('UTC') in src/Core" "$hits"

exit "$FAIL"
