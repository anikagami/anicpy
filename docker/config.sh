#!/command/with-contenv sh
set -eu
cd /app
. docker/status.sh

mkdir -p storage/app/private storage/app/public storage/lists storage/logs/access
chown -R anicpy:anicpy storage
status_line "Storage" "READY"

if ! key_result=$(s6-setuidgid anicpy sh docker/app-key.sh /app/storage/app.key); then
    failure_line "App key" "FAILED"
    exit 1
fi
export APP_KEY="${key_result#*:}"
status_line "App key" "${key_result%%:*}"
unset key_result

# with-contenv also makes this key available to admin commands run via docker exec.
printf '%s' "$APP_KEY" > /run/s6/container_environment/APP_KEY

case "${RUN_MIGRATIONS:-1}" in
    0|false|FALSE|no|NO)
        status_line "Database migrations" "SKIPPED"
        ;;
    *)
        if ! s6-setuidgid anicpy /app/anicpy migrate --force --quiet; then
            failure_line "Database migrations" "FAILED"
            exit 1
        fi
        status_line "Database migrations" "OK"
        ;;
esac
