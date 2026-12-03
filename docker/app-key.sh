#!/bin/sh
set -eu

key_file=$1
if [ -n "${APP_KEY:-}" ]; then
    key=$APP_KEY
    source=PROVIDED
else
    source=RESTORED
    if [ ! -e "$key_file" ] && [ ! -L "$key_file" ]; then
        temporary_key=$(mktemp "${key_file}.XXXXXXXX")
        trap 'rm -f "$temporary_key"' EXIT
        /app/anicpy key:generate --show > "$temporary_key"

        # Publish only a complete key, even if two containers start together.
        if ln -T "$temporary_key" "$key_file" 2>/dev/null; then
            source=GENERATED
        fi
    fi

    if [ ! -f "$key_file" ] || [ ! -r "$key_file" ]; then
        echo "Cannot read $key_file. Restore the original key or supply APP_KEY." >&2
        exit 1
    fi
    key=$(cat "$key_file")
    key=${key%"$(printf '\r')"}
fi

# The framework accepts either a raw key or standard base64.
case "${APP_CIPHER:-AES-256-CBC}" in
    AES-128-*|aes-128-*) bytes=16 ;;
    *) bytes=32 ;;
esac
case "$key" in
    base64:*)
        encoded=${key#base64:}
        actual=$(printf '%s' "$encoded" | base64 -d | wc -c)
        canonical=$(printf '%s' "$encoded" | base64 -d | base64)
        [ "$encoded" = "$canonical" ] || actual=0
        ;;
    *) actual=$(printf '%s' "$key" | tr -d '\r\n' | wc -c)
       [ "$actual" -eq "${#key}" ] || actual=0 ;;
esac
if [ "$actual" -ne "$bytes" ]; then
    echo 'Invalid application key. Restore the original key or supply APP_KEY.' >&2
    exit 1
fi
printf '%s:%s' "$source" "$key"
