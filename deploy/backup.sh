#!/bin/bash
# A database dump before each deploy, kept 14 days, in /var/backups/nexusdmz.
set -euo pipefail
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
DIR=/var/backups/nexusdmz
mkdir -p "$DIR" && chmod 700 "$DIR"
if [ -z "$("$ROOT/deploy/compose" ps -q dmz_postgres 2>/dev/null)" ]; then
  echo "Backup: skipped (the database isn't running yet: first deploy)"; exit 0
fi
FILE="$DIR/nexusdmz-$(date -u +%Y%m%d-%H%M%S).sql.gz"
"$ROOT/deploy/compose" exec -T dmz_postgres sh -c 'pg_dump -U "$POSTGRES_USER" "$POSTGRES_DB"' | gzip > "$FILE"
chmod 600 "$FILE"
find "$DIR" -name 'nexusdmz-*.sql.gz' -mtime +14 -delete
echo "Backup: $FILE ($(du -h "$FILE" | cut -f1))"
