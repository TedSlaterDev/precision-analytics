#!/usr/bin/env bash
# Stop the scratch mysqld and delete the scratch dir made by setup.sh.
# (Also remove the temporary launch.json entry / stop the preview server.)
set -uo pipefail

E="${1:?usage: teardown.sh <scratch-dir>}"
E="${E%/}"
HERE="$(cd "$(dirname "$0")" && pwd)"
# shellcheck source=guard.sh
. "$HERE/guard.sh"
pa_e2e_guard "$E" || exit 1
[ -e "$E" ] || { echo "nothing to tear down: $E"; exit 0; }
# Only ever delete a directory setup.sh made (it writes login-token first thing).
[ -f "$E/login-token" ] || { echo "refusing: $E has no login-token, so setup.sh did not make it" >&2; exit 1; }
MYSQL_BIN="/Applications/Local.app/Contents/Resources/extraResources/lightning-services/mysql-8.4.0+2/bin/darwin-arm64/bin"

if [ -S "$E/m.sock" ]; then
	"$MYSQL_BIN/mysqladmin" --no-defaults -S "$E/m.sock" -uroot shutdown
	for _ in $(seq 1 40); do [ -S "$E/m.sock" ] || break; sleep 0.5; done
fi
# Never delete a datadir under a running server: kill it by its pid file.
if [ -f "$E/mysqld.pid" ]; then
	PID="$(cat "$E/mysqld.pid")"
	if [ -n "$PID" ] && kill -0 "$PID" 2>/dev/null; then
		kill "$PID"
		for _ in $(seq 1 20); do kill -0 "$PID" 2>/dev/null || break; sleep 0.5; done
	fi
fi
# The plugin is a symlink; remove it first so nothing can follow it.
rm -f "$E/wp/wp-content/plugins/precision-analytics"
rm -rf -- "$E"
echo "torn down: $E"
