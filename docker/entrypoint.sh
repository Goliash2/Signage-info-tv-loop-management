#!/bin/sh
# docker/entrypoint.sh
#
# Waits for the database, creates the schema on an empty one, and then hands
# over to Apache. Deliberately does NOT create an account: this project has no
# default password, and a container that invented one would undo that.
set -eu

log() { echo "[signage] $*"; }

DB_HOST_ONLY="${SIGNAGE_DB_HOST%%:*}"
DB_PORT="${SIGNAGE_DB_HOST#*:}"
[ "$DB_PORT" = "$SIGNAGE_DB_HOST" ] && DB_PORT=3306

# ---------------------------------------------------------------------------
# Wait for the database to accept connections
# ---------------------------------------------------------------------------
log "waiting for ${DB_HOST_ONLY}:${DB_PORT}"
attempt=0
until mysqladmin ping -h "$DB_HOST_ONLY" -P "$DB_PORT" \
        -u "$SIGNAGE_DB_USER" -p"$SIGNAGE_DB_PASS" --silent 2>/dev/null; do
    attempt=$((attempt + 1))
    if [ "$attempt" -ge 60 ]; then
        log "database did not become reachable in 60 attempts, giving up"
        exit 1
    fi
    sleep 2
done
log "database is up"

# ---------------------------------------------------------------------------
# Schema
# ---------------------------------------------------------------------------
TABLE_COUNT=$(mysql -h "$DB_HOST_ONLY" -P "$DB_PORT" \
    -u "$SIGNAGE_DB_USER" -p"$SIGNAGE_DB_PASS" \
    -N -B -e "SELECT COUNT(*) FROM information_schema.tables
              WHERE table_schema = '$SIGNAGE_DB_NAME' AND table_name = 'users';" 2>/dev/null || echo 0)

if [ "$TABLE_COUNT" = "0" ]; then
    log "empty database - importing schema"
    mysql -h "$DB_HOST_ONLY" -P "$DB_PORT" \
        -u "$SIGNAGE_DB_USER" -p"$SIGNAGE_DB_PASS" \
        "$SIGNAGE_DB_NAME" < /var/www/signage/backend/db/schema.sql
    log "schema imported"
else
    # Existing database: bring it up to date. Every migration checks what is
    # already there, so running them all on every start is a no-op once the
    # schema is current. Order matters - screens must exist before heartbeat.
    log "existing database - applying any pending migrations"
    for migration in \
        apply-logging-migration-mysql.php \
        apply-auth-migration.php \
        apply-screens-migration.php \
        apply-heartbeat-migration.php
    do
        if php "/var/www/signage/backend/db/$migration" >/dev/null 2>&1; then
            log "  $migration ok"
        else
            # Not fatal: a migration that cannot apply is worth knowing about,
            # but the container should still come up so the admin is reachable.
            log "  $migration FAILED - run it by hand to see why"
        fi
    done
fi

# ---------------------------------------------------------------------------
# First-run notice
# ---------------------------------------------------------------------------
USER_COUNT=$(mysql -h "$DB_HOST_ONLY" -P "$DB_PORT" \
    -u "$SIGNAGE_DB_USER" -p"$SIGNAGE_DB_PASS" \
    -N -B -e "SELECT COUNT(*) FROM \`$SIGNAGE_DB_NAME\`.users;" 2>/dev/null || echo 0)

if [ "$USER_COUNT" = "0" ]; then
    cat <<'NOTICE'
[signage]
[signage] ============================================================
[signage]  No accounts exist yet. Create the first one with:
[signage]
[signage]    docker compose exec app \
[signage]      php backend/db/manage-user.php create <username>
[signage]
[signage]  The password is generated, shown once, and must be changed
[signage]  at first sign-in. This is not done automatically on purpose.
[signage] ============================================================
[signage]
NOTICE
fi

# uploads/ is a named volume; Docker creates it owned by root on first run.
chown -R www-data:www-data /var/www/signage/backend/public/uploads || true

log "starting web server"
exec "$@"
