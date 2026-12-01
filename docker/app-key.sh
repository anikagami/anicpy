#!/bin/sh
set -eu

if [ -n "${APP_KEY:-}" ]; then
    printf 'PROVIDED:%s' "$APP_KEY"
    exit 0
fi

key_file=$1
key_source=RESTORED

if [ ! -e "$key_file" ] && [ ! -L "$key_file" ]; then
    temporary_key=$(mktemp -- "$key_file.XXXXXXXX.key")
    trap 'rm -f -- "$temporary_key"' EXIT
    php -r 'echo "base64:", base64_encode(random_bytes(32)), PHP_EOL;' > "$temporary_key"

    # Publish only a complete key. Another container may already have published its own.
    if ln -T -- "$temporary_key" "$key_file" 2>/dev/null; then
        key_source=GENERATED
    else
        test -f "$key_file"
    fi
fi

if [ ! -f "$key_file" ] || [ ! -r "$key_file" ]; then
    echo "Cannot read $key_file. Restore the original app key or supply APP_KEY." >&2
    exit 1
fi

php -r '
    $key = rtrim(file_get_contents($argv[1]), "\r\n");
    $bytes = str_starts_with($key, "base64:") ? base64_decode(substr($key, 7), true) : $key;
    if ($bytes === false || strlen($bytes) !== 32 || preg_match("/[\\x00\\r\\n]/", $key)) {
        fwrite(STDERR, "Invalid app key in ".$argv[1].". Restore the original key or supply APP_KEY.\n");
        exit(1);
    }
    echo $argv[2], ":", $key;
' "$key_file" "$key_source"
