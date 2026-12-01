# The status lines of the container's start-up, sourced by config.sh and ready.sh.

if [ -n "${NO_COLOR:-}" ]; then
    GREEN=""
    RED=""
    RESET=""
else
    GREEN=$(printf '\033[32m')
    RED=$(printf '\033[31m')
    RESET=$(printf '\033[0m')
fi

status_line() {
    LABEL_WIDTH=60
    DOT_COUNT=$((LABEL_WIDTH - ${#1}))
    if [ "$DOT_COUNT" -lt 3 ]; then
        DOT_COUNT=3
    fi
    DOTS=$(printf '%*s' "$DOT_COUNT" '' | tr ' ' '.')
    printf '  %s %s %b%s%b\n' "$1" "$DOTS" "$GREEN" "$2" "$RESET"
}

failure_line() {
    LABEL_WIDTH=60
    DOT_COUNT=$((LABEL_WIDTH - ${#1}))
    if [ "$DOT_COUNT" -lt 3 ]; then
        DOT_COUNT=3
    fi
    DOTS=$(printf '%*s' "$DOT_COUNT" '' | tr ' ' '.')
    printf '  %s %s %b%s%b\n' "$1" "$DOTS" "$RED" "$2" "$RESET" >&2
}
