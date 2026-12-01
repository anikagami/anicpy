#!/command/with-contenv sh
# The container's one-time set-up, run by s6-overlay before the web server, the scheduler and the queue worker start.
set -e

. /app/docker/status.sh

# /app/storage is the volume, so it can arrive empty or owned by root.
cd /app
mkdir -p \
    storage/app/private \
    storage/app/public \
    storage/framework/cache/data \
    storage/framework/sessions \
    storage/framework/views \
    storage/lists \
    storage/logs
chown -R www-data:www-data storage
status_line "Storage" "READY"

# Everything below runs as www-data so the SQLite files (including the -wal and -shm files) stay writable by the server.
as_app_user() {
    runuser -u www-data -- "$@"
}

database_file=${DB_DATABASE:-/app/storage/database.sqlite}
if [ "${DB_CONNECTION:-sqlite}" = sqlite ] && [ "$database_file" != ':memory:' ]; then
    db_status=OK
    if [ ! -e "$database_file" ]; then
        status_line "DB File" "MISSING"
        # Noclobber leaves an existing file intact if another container creates it first.
        if as_app_user sh -C -c ': > "$1"' sh "$database_file"; then
            db_status=CREATED
        fi
    fi
    if [ ! -f "$database_file" ]; then
        failure_line "DB File" "FAILED"
        exit 1
    fi
    status_line "DB File" "$db_status"
fi

if ! key_result=$(as_app_user sh docker/app-key.sh /app/storage/app.key); then
    failure_line "App key" "FAILED"
    exit 1
fi
export APP_KEY="${key_result#*:}"
status_line "App key" "${key_result%%:*}"
unset key_result

# The services do not inherit this script's environment, only the container's, so the key is added to the container's
# environment. Every credential the application stores is encrypted with it, so the worker and the scheduler need
# exactly the key the web server uses.
printf '%s' "$APP_KEY" > /run/s6/container_environment/APP_KEY

case "${RUN_MIGRATIONS:-1}" in
0|false|FALSE|no|NO)
    status_line "Database migrations" "SKIPPED"
    ;;
*)
    if as_app_user php artisan migrate --force --no-interaction >/dev/null; then
        status_line "Database migrations" "OK"
    else
        failure_line "Database migrations" "FAILED"
        exit 1
    fi
    ;;
esac
