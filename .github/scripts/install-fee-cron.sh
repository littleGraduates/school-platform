#!/usr/bin/env bash
# Install once in the hosting account. Respect subsequent edits or removal.
set -euo pipefail
umask 077
worker=$1
php_bin=$2
logs=$3
[[ -f "$worker" && -x "$php_bin" && -d "$logs" ]] || exit 1
[[ "$worker" =~ ^/[a-zA-Z0-9_./-]+$ && "$php_bin" =~ ^/[a-zA-Z0-9_./-]+$ ]] || exit 1
command -v crontab >/dev/null
export LC_ALL=C
tmp=$(mktemp -d "$logs/fee-cron-XXXXXXXX")
trap 'rm -f "$tmp/error" "$tmp/recheck" "$tmp/next" "$tmp/installed" "$tmp/original"; rmdir "$tmp"' EXIT
read_jobs() {
    if crontab -l >"$1" 2>"$tmp/error"; then
        [[ ! -s "$tmp/error" ]]
    else
        [[ ! -s "$1" && "$(cat "$tmp/error")" == "no crontab for $(id -un)" ]]
    fi
}
read_jobs "$tmp/original"
if grep -Fq 'fee_invoice_worker.php' "$tmp/original"; then
    grep -E '^[[:space:]]*[^#[:space:]]' "$tmp/original" | grep -F "$worker" >/dev/null
    exit 0
fi
[[ ! -e "$logs/.fee-cron-installed" ]] || exit 1
# Keep a private backup and append only if the account's entries are unchanged.
cp "$tmp/original" "$tmp/next"
printf '\n*/15 * * * * %s %s >/dev/null 2>&1\n' "$php_bin" "$worker" >>"$tmp/next"
read_jobs "$tmp/recheck"
cmp -s "$tmp/original" "$tmp/recheck"
cp "$tmp/original" "$logs/.fee-cron-backup"
crontab "$tmp/next"
read_jobs "$tmp/installed"
grep -F "$worker" "$tmp/installed" >/dev/null
touch "$logs/.fee-cron-installed"
