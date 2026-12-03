#!/bin/sh
# Print the banner once the application is ready: Laravel answers its health check, and the scheduler and the queue
# worker are running. Started in the background by the web server's service.
#
# A scheduler or a worker that is not running is named, instead of READY. Being up is all this can tell: a worker that
# is up but fails every job still counts as running.

. /app/docker/status.sh

cd /app

# How long, in seconds, a service has to stay up to count as running, so that one that stops again right after it
# starts, as in a crash loop, never does.
MINIMUM_UPTIME=3

web_is_answering() {
    wget -q -T 1 -O /dev/null http://127.0.0.1:8000/up 2>/dev/null
}

service_is_running() {
    service_status=$(s6-svstat -o up,updownfor "/run/service/$1" 2>/dev/null) || return 1

    [ "${service_status%% *}" = true ] && [ "${service_status##* }" -ge "$MINIMUM_UPTIME" ]
}

for attempt in $(seq 1 60); do
    if web_is_answering && service_is_running scheduler && service_is_running worker; then
        status_line "anicpy" "READY"
        cat docker/banner.txt
        exit 0
    fi
    sleep 1
done

web_is_answering || failure_line "anicpy" "TIMEOUT"
service_is_running scheduler || failure_line "Scheduler" "FAILED"
service_is_running worker || failure_line "Worker" "FAILED"
