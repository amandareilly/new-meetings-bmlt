#!/usr/bin/env bash
#
# Download third-party plugins needed by the `crouton` test group into tests/plugins/.
# Crouton is fetched as the wordpress.org zip because a git clone lacks the built JS
# (croutonjs/dist/crouton* is gitignored upstream). Run with NM_WITH_CROUTON=1 for the tests.
#
# usage: bash bin/install-test-plugins.sh [crouton-version]

set -euo pipefail

CROUTON_VERSION="${1:-${CROUTON_VERSION:-4.3.6}}"
ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEST="$ROOT/tests/plugins"

if [ -f "$DEST/crouton/crouton.php" ]; then
	echo "crouton already present at $DEST/crouton, skipping download."
	exit 0
fi

mkdir -p "$DEST"
TMP="$(mktemp -d)"
trap 'rm -rf "$TMP"' EXIT

echo "Downloading crouton ${CROUTON_VERSION}..."
curl -fsSL "https://downloads.wordpress.org/plugin/crouton.${CROUTON_VERSION}.zip" -o "$TMP/crouton.zip"
unzip -q "$TMP/crouton.zip" -d "$DEST"
test -f "$DEST/crouton/crouton.php"
echo "Installed crouton ${CROUTON_VERSION} into $DEST/crouton."
