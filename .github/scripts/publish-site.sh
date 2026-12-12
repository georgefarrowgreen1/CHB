#!/usr/bin/env bash
# IONOS shares the web root with permanent owner data. Publish only what
# stage-site.sh built. No deletion, no download of the live configuration.
set -euo pipefail
dir="$1"
mode="$2"
root="${REMOTE:-/}"
remote="${root%/}"
sftp=.github/scripts/sftp.sh
[[ "$dir" == deploy || "$dir" == rollback ]]
[[ -s "$dir/.deploy-commit" && ! -e "$dir/config.php" ]]
grep -Eq '^[0-9a-f]{40}$' "$dir/.deploy-commit"

if [ "$mode" = marker ]; then
    bash "$sftp" "put $dir/.deploy-commit -o \"$remote/.deploy-commit\""
    bash "$sftp" "cat \"$remote/.deploy-commit\"" | cmp "$dir/.deploy-commit" -
    echo "Verified release marker."
    exit 0
fi

[ "$mode" = files ]
# Rollback files may have older timestamps than the failed release.
# A new timestamp also forces replacement of equal-size edits.
if [ "$dir" = rollback ]; then
    sleep 1
    find rollback -type f -exec touch {} +
fi
source_dir="$dir"
if [ "$dir" = deploy ] && [ -s rollback/.deploy-commit ]; then
    python3 .github/scripts/release-delta.py
    source_dir=deploy-delta
fi
target="./$source_dir/ \"$root\""
mirror="mirror -R --verbose --no-perms --parallel=2"
# lftp -e must be one line. Both passes keep the same dependency order.
upload=""
if [ -d "$source_dir/assets/releases" ]; then
    upload="$mirror ./$source_dir/assets/ \"$remote/assets/\"; "
fi
upload+="$mirror --no-recursion -I 'stamps-lib.php' -I 'ssr-store.php' $target"
upload+="; $mirror --no-recursion -I '*-lib.php' -I '*-store.php' -I 'shell-etag.php' -I 'cottage-ssr.php' -I 'hero-shell.php' $target"
upload+="; $mirror --no-recursion -I 'db.php' -I 'pricing.php' $target"
upload+="; $mirror -X 'assets/' -X '.deploy-commit' -X 'index.html' -X 'sw.js' $target"
upload+="; $mirror --no-recursion -I 'index.html' -I 'sw.js' $target"
bash "$sftp" "$upload"
echo "Checking for missed transfers."
bash "$sftp" "$upload"

# Check dependencies byte-for-byte from a fresh connection. The browser
# smoke checks the served assets too, including content negotiation.
verify=$(mktemp -d)
trap 'rm -rf "$verify"' EXIT
readback=""
for name in stamps-lib.php jobs-lib.php jobs-store.php content-store.php booking-finance-lib.php \
    archive-store.php sync-store.php admin-bootstrap.php cron-status.php migration-154-sync.sql \
    backup-store.php backup.php cron.php db.php pricing.php bootstrap.php diagnostics.php \
    reviews-lib.php rates.php bookings.php migrate.php migration-153-operations.sql index.html sw.js; do
    [ -f "$dir/$name" ] || continue
    readback+="get \"$remote/$name\" -o \"$verify/$name\"; "
done
bash "$sftp" "$readback"
for copy in "$verify"/*; do
    cmp "$dir/$(basename "$copy")" "$copy"
done
echo "Critical files verified."
