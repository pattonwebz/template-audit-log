#!/usr/bin/env bash
#
# Behaviour tests for Template Audit Log.
#
# Boots a real WordPress with the plugin installed as an mu-plugin and tests/playground/probe.php
# alongside it, drives the REST routes the Site Editor uses, and checks what the audit table
# recorded. Needs node (npx downloads WordPress Playground on first run) and python3.
#
#   tests/run-tests.sh
#
set -euo pipefail

PORT="${PORT:-9411}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
STAGE="$(mktemp -d)"

cp "$ROOT/template-audit-log.php" "$STAGE/"
cp "$ROOT/tests/playground/probe.php" "$STAGE/"

# npx spawns the server as a child of its own process group, so kill the group and only that group:
# other agents share this box and also run Playground, so never pkill the binary by name.
# Pinned: this is the release the harness was verified against. Bump deliberately.
setsid npx --yes @wp-playground/cli@3.1.57 server \
	--mount="$STAGE:/wordpress/wp-content/mu-plugins" \
	--port="$PORT" --verbosity=normal > "$STAGE/server.log" 2>&1 &
SERVER_PID=$!

cleanup() {
	kill -TERM -"$SERVER_PID" 2>/dev/null || kill -TERM "$SERVER_PID" 2>/dev/null || true
	sleep 2
	kill -KILL -"$SERVER_PID" 2>/dev/null || kill -KILL "$SERVER_PID" 2>/dev/null || true
	wait "$SERVER_PID" 2>/dev/null || true
	rm -rf "$STAGE"
}
trap cleanup EXIT

READY=0
for _ in $(seq 1 60); do
	if grep -q "Ready! WordPress is running" "$STAGE/server.log"; then
		READY=1
		break
	fi
	if ! kill -0 "$SERVER_PID" 2>/dev/null; then
		break
	fi
	sleep 5
done

if [ "$READY" -ne 1 ]; then
	echo "Playground was not ready after 5 minutes:"
	cat "$STAGE/server.log"
	exit 1
fi

curl -sL --max-time 180 "http://127.0.0.1:$PORT/?tal_probe=all" -o "$STAGE/result.json"
python3 "$ROOT/tests/playground/assert.py" "$STAGE/result.json"
