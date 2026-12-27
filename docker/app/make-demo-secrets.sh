#!/bin/sh
# Random secrets for this demo, written once. "docker compose down --volumes" deletes them. Never use them for a real clinic
set -eu

write_once() { # <file> <PHP expression>
    if [ ! -s "$1" ]; then
        php -r "echo $2;" > "$1.new"
        # The containers of the demo run as different users, and only those with this volume can read the file
        chmod 444 "$1.new"
        mv "$1.new" "$1"
    fi
}

write_once /demo-secrets/app/key "'base64:'.base64_encode(random_bytes(32))"
write_once /demo-secrets/database/password "bin2hex(random_bytes(24))"
write_once /demo-secrets/database/root_password "bin2hex(random_bytes(24))"
write_once /demo-secrets/ai/secret "bin2hex(random_bytes(32))"
echo "The secrets of the demo are ready"
