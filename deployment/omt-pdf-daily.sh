#!/bin/sh
# Private stable cron entry. Never update an approval or select a new cohort here.
set -eu
umask 077
base="$HOME/omtiffin-private"
test "$(realpath "$base/private")" = "$base/private"
test ! -L "$base/private/omt-pdf-daily.lock"
exec 9>"$base/private/omt-pdf-daily.lock"
flock -n 9 || exit 1
revision=$(cat "$base/current-release.txt")
printf '%s\n' "$revision" | grep -Eq '^[a-f0-9]{40}$' || exit 1
php="$base/releases/$revision/php"
test "$(realpath "$php")" = "$php"
log="$base/private/pdf-cleanup-cron.log"
test ! -L "$log"
test -f "$php/storage-telemetry.php"
test -f "$php/pdf-cleanup-runner.php"
result=0
/usr/local/bin/php "$php/pdf-cleanup-runner.php" >> "$log" 2>&1 || result=$?
test "$(cat "$base/current-release.txt")" = "$revision"
/usr/local/bin/php "$php/storage-telemetry.php"
exit "$result"
