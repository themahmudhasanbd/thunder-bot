#!/usr/bin/env bash
#
# Thunder Bot — daily Postgres backup.
# Dumps the thunderbot database, compresses it, keeps 7 days of history.
# Scheduled via the "thunderbot-db-backup" cron job (runs this script on the VPS).
#
# NOTE: uses the explicit PG14 pg_dump path. The bare `pg_dump` on some VPS
# PATHs resolves to a v17 client whose dumps fail to restore on PG14.
#
set -euo pipefail

BACKUP_DIR="/var/backups/thunderbot"
RETENTION_DAYS=7
STAMP="$(date +%Y%m%d-%H%M%S)"
CRED_FILE="/root/.thunderbot_db_cred"
PG_DUMP="/usr/lib/postgresql/14/bin/pg_dump"

mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

if [ ! -r "$CRED_FILE" ]; then
  echo "backup FAILED: cannot read $CRED_FILE" >&2
  exit 1
fi

if [ ! -x "$PG_DUMP" ]; then
  echo "backup FAILED: $PG_DUMP not executable" >&2
  exit 1
fi

export PGPASSWORD="$(tr -d ' \n\r' < "$CRED_FILE")"

OUT="$BACKUP_DIR/thunderbot-${STAMP}.sql.gz"
"$PG_DUMP" -h localhost -U thunderbot -d thunderbot --no-owner --no-acl | gzip -9 > "$OUT"
unset PGPASSWORD

# 7-day rotation: delete dumps older than RETENTION_DAYS.
find "$BACKUP_DIR" -maxdepth 1 -name 'thunderbot-*.sql.gz' -mtime +$RETENTION_DAYS -delete

SIZE="$(du -h "$OUT" | cut -f1)"
echo "backup OK: $OUT ($SIZE)"
