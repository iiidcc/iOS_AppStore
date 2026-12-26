#!/bin/sh
set -eu
base=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd -P)
# One foreground process only. Cron exits with PHP and releases its own lock.
exec "${ALT_SYNC_PHP:-php}" -d session.auto_start=0 -d display_errors=0 "$base/sync.php" "$@"
