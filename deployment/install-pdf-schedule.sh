#!/bin/sh
# Manual, private, one-time repair. Never execute a cleanup or alter the approval.
set -eu
umask 077
base="$HOME/omtiffin-private"
private="$base/private"
rev=$(cat "$base/current-release.txt")
test "$rev" = "$1"
test "$(realpath "$private")" = "$private"
dir="$base/releases/$rev/php"
test "$(realpath "$0")" = "$dir/install-pdf-schedule.sh"
test "$(realpath "$HOME/omtiffinservices.com/current")" = "$HOME/omtiffinservices.com/releases/$rev/web"
test "$(date +%z)" = +0530
command -v flock >/dev/null
test -x /usr/local/bin/crontab
test ! -L "$private/omt-pdf-daily.lock"
exec 9>"$private/omt-pdf-daily.lock"
flock -n 9
job="$private/omt-pdf-daily.sh"
if test -e "$job" || test -L "$job"; then
    test ! -L "$job" && cmp "$dir/omt-pdf-daily.sh" "$job" || exit 1
else
    (set -C; cat "$dir/omt-pdf-daily.sh" > "$job")
fi
/bin/sh -n "$job"
snap=$(mktemp -d "$private/omt-cron-XXXXXXXX")
/usr/local/bin/crontab -l > "$snap/before"
old="$base/releases/deec4839dffd5265a39cc6111b0d9fc5a27d3739/php"
expected="47 0 * * * umask 077; /usr/local/bin/php $old/pdf-cleanup-runner.php >> $private/pdf-cleanup-cron.log 2>&1; /usr/local/bin/php $old/storage-telemetry.php # omtiffin-pdf-daily-cleanup"
target="47 0 * * * umask 077; /bin/sh $job # omtiffin-pdf-daily-cleanup"
awk -v old="$expected" -v new="$target" '
/^[[:space:]]*(TZ|CRON_TZ)[[:space:]]*=/ {bad=1}
/pdf-cleanup-runner[.]php|omt-pdf-daily[.]sh|omtiffin-pdf-daily-cleanup/ {
    if ($0!=old && $0!=new) bad=1
    n++
    print new
    next
}
{print}
END {if (bad || n!=1) exit 1}' "$snap/before" > "$snap/after"
test "$(cat "$base/current-release.txt")" = "$rev"
/usr/local/bin/crontab -l > "$snap/recheck"
cmp -s "$snap/before" "$snap/recheck"
if ! cmp -s "$snap/before" "$snap/after"; then /usr/local/bin/crontab "$snap/after"; fi
/usr/local/bin/crontab -l > "$snap/actual"
cmp -s "$snap/actual" "$snap/after"
echo "OM_CRON_VERIFIED $(basename "$snap")"
/usr/local/bin/php "$dir/storage-telemetry.php"
