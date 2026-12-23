#!/usr/bin/env bash
# Build an update for the live site (pool.adamlopez.co, no SSH): a code zip to extract over ~/pool-queue,
# plus the SQL to import first. Output: zips/uploads/<date>-pool-queue-<name>/ (zip + SQL + README.txt).
#
#   scripts/build-update.sh table-mode database/updates/2026-12-23-table-mode.sql
set -euo pipefail

NAME="${1:?usage: build-update.sh <name> [database/updates/<file>.sql]}"
SQL="${2:-}"
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
CODE="$(dirname "$ROOT")"
OUTDIR="$CODE/zips/uploads/$(date +%F)-pool-queue-$NAME"
STAGE="$CODE/.deploy-build-pool-queue"

rm -rf "$STAGE" "$OUTDIR"
mkdir -p "$OUTDIR"

echo "==> staging"
rsync -a --exclude='.git' --exclude='tests' --exclude='vendor' --exclude='node_modules' --exclude='scripts' \
  --exclude='.env' --exclude='.env.*' --exclude='CLAUDE.md' --exclude='AGENTS.md' --exclude='phpunit.xml' \
  --exclude='.phpunit.result.cache' --exclude='database/*.sqlite' --exclude='storage/' --exclude='bootstrap/cache/*.php' \
  "$ROOT/" "$STAGE/"

echo "==> composer install --no-dev"
docker run --rm -u "$(id -u):$(id -g)" -e COMPOSER_HOME=/tmp -v "$STAGE":/app -w /app composer:2 \
  install --no-dev --optimize-autoloader --no-interaction --no-progress --ignore-platform-reqs >/dev/null 2>&1

echo "==> zip"
(cd "$STAGE" && zip -rq "$OUTDIR/pool-queue-update-$NAME.zip" .)
rm -rf "$STAGE"
[[ -n "$SQL" ]] && cp "$ROOT/$SQL" "$OUTDIR/"

cat > "$OUTDIR/README.txt" <<EOF
Pool Queue update: $NAME ($(date +%F), commit $(git -C "$ROOT" rev-parse --short HEAD))
Site: pool.adamlopez.co   Folder on the server: ~/pool-queue

1. Back up: phpMyAdmin > the Pool Queue database > Export > Quick > Go.
$( [[ -n "$SQL" ]] && echo "2. Database: phpMyAdmin > same database > Import > $(basename "$SQL") > Go (once).
   \"Duplicate column name\" means it was already imported: carry on." || echo "2. Database: nothing to import this time." )
3. Code: File Manager > ~/pool-queue > Upload pool-queue-update-$NAME.zip > Extract (overwrite all) > delete the zip.
   The zip never contains .env or storage/, so your settings, sessions and logs stay as they are.
4. Caches: delete bootstrap/cache/config.php and any bootstrap/cache/routes-*.php if present
   (keep packages.php and services.php).
5. Test: open https://pool.adamlopez.co on your phone.
EOF
echo "==> built $OUTDIR"
ls -la "$OUTDIR"
