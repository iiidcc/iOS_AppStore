#!/bin/sh
set -eu
base=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
# Reuse the existing scheduled launcher as a watchdog. Read-only modes never
# start a worker; GET_LOCK inside the consumer rejects duplicate processes.
background=1
for arg do
    case "$arg" in --verbose) ;; *) background=0 ;; esac
done
if [ "$background" = 1 ] && [ -f "$base/subscription-worker.php" ]; then
    nohup "${ALT_SYNC_PHP:-php}" -d session.auto_start=0 -d display_errors=0 "$base/subscription-worker.php" --watch </dev/null >/dev/null 2>&1 &
fi
exec "${ALT_SYNC_PHP:-php}" -d session.auto_start=0 -d display_errors=0 "$base/sync.php" "$@"
