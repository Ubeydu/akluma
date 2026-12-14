#!/bin/bash
set -euo pipefail

# =============================================================================
# Migrate with a restore point (issue #450)
#
# Runs the app's pending migrations, but only after dumping the database to a
# file on the MySQL machine's own volume. A bad migration is then undone by
# loading that file back, in place, with no new machine or volume. The recipe
# is in dev-notes/deploy-rollback-flyio.md.
#
# Usage:
#   ./scripts/fly-migrate-with-backup.sh <app> <mysql-app>
#   ./scripts/fly-migrate-with-backup.sh akluma-staging akluma-staging-mysql
#
# Exit codes:
#   0  nothing was pending, or the dump and the migration both succeeded
#   1  a step failed; the log says which, and the dump path if one was taken
#   2  usage error; nothing was touched
#
# Requires flyctl. FLY_API_TOKEN must reach the app; the MySQL app is a
# separate Fly app with its own deploy token, passed as FLY_MYSQL_API_TOKEN
# (falls back to FLY_API_TOKEN when unset). Both GitHub workflows call this
# script, so the path drilled on staging is the path production runs.
# =============================================================================

if [ "$#" -ne 2 ]; then
    echo "Usage: $0 <app> <mysql-app>" >&2
    exit 2
fi

APP="$1"
MYSQL_APP="$2"
BACKUP_DIR="/data/backups"
KEEP_DUMPS=5
MYSQL_TOKEN="${FLY_MYSQL_API_TOKEN:-${FLY_API_TOKEN:-}}"

export FLY_NO_UPDATE_CHECK=1

log() {
    printf '%s %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

app_ssh() {
    flyctl ssh console -a "$APP" --command "$1"
}

# migrate:status --pending=1 exits 1 when at least one migration is pending
# and 0 otherwise. flyctl also exits 1 when the ssh itself fails, so the
# output must name a Pending migration before anything is dumped or run.
log "checking $APP for pending migrations"
set +e
PENDING_OUTPUT=$(app_ssh "php artisan migrate:status --pending=1" 2>&1)
PENDING_EXIT=$?
set -e
printf '%s\n' "$PENDING_OUTPUT"
if [ "$PENDING_EXIT" -eq 0 ]; then
    log "no pending migrations on $APP; nothing to back up or migrate"
    exit 0
fi
if ! printf '%s' "$PENDING_OUTPUT" | grep -q 'Pending'; then
    log "could not read migration status on $APP (flyctl exit $PENDING_EXIT); not migrating"
    exit 1
fi

STAMP=$(date -u '+%Y%m%dT%H%M%SZ')
DUMP="$BACKUP_DIR/pre-migration-$STAMP.sql.gz"

# Runs on the MySQL machine, where MYSQL_ROOT_PASSWORD and MYSQL_DATABASE are
# environment variables, so no credential leaves that machine. Single quotes
# keep every $ for the remote shell.
REMOTE_DUMP='set -e
mkdir -p '"$BACKUP_DIR"'
mysqldump --user=root --password="$MYSQL_ROOT_PASSWORD" \
    --single-transaction --no-tablespaces --databases --add-drop-database \
    "$MYSQL_DATABASE" > '"$DUMP"'.sql
gzip '"$DUMP"'.sql
mv '"$DUMP"'.sql.gz '"$DUMP"'
test -s '"$DUMP"'
ls -l '"$DUMP"'
ls -1t '"$BACKUP_DIR"'/pre-migration-*.sql.gz | tail -n +'"$((KEEP_DUMPS + 1))"' | xargs -r rm -f --'

log "dumping $MYSQL_APP database to $DUMP"
FLY_API_TOKEN="$MYSQL_TOKEN" flyctl ssh console -a "$MYSQL_APP" --command "sh -c '$REMOTE_DUMP'"
log "restore point written: $DUMP on $MYSQL_APP"

log "SQL about to run on $APP (data migrations show only their reads):"
app_ssh "php artisan migrate --pretend --force"

log "running migrations on $APP"
app_ssh "php artisan migrate --force"

log "migration status on $APP after the run:"
app_ssh "php artisan migrate:status"
log "done"
