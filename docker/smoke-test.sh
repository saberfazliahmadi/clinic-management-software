#!/usr/bin/env bash
# Visits the running demo like a person and stops at the first thing that is wrong. First: docker compose up --build --detach
# At the end the AI service is stopped, to see that the pages of the clinic do not need it.
set -euo pipefail
cd "$(dirname "$0")/.."

address="$(docker compose port app 8080)"
base="http://$address"
work="$(mktemp -d)"
trap 'rm -rf "$work"' EXIT

ok() { echo "ok    $1"; }
fail() { echo "WRONG $1" >&2; [ ! -s "$work/page" ] || sed 's/<[^>]*>//g' "$work/page" | grep -v '^\s*$' | head -40 >&2; exit 1; }
# <path> [more options of curl]: saves the page and prints the status
visit() { curl --silent --max-time 20 --cookie "$work/cookies" --cookie-jar "$work/cookies" --output "$work/page" --write-out '%{http_code}' "${@:2}" "$base$1" || true; }
# <page with the form> <address of the form> [fields]: sends a form with the token of its page, like a browser
submit() {
    [ "$(visit "$1")" = 200 ] || fail "$1 does not open"
    local token; token="$(grep --only-matching --max-count 1 'name="_token" value="[^"]*"' "$work/page" | head -1 | cut -d '"' -f 4)"
    visit "$2" --location --data-urlencode "_token=$token" "${@:3}"
}
has() { grep --quiet --fixed-strings -- "$1" "$work/page"; }
example() { # <key> <expected headline>
    [ "$(submit /ai/inspector "/ai/inspector/$1")" = 200 ] && has 'id="check_outcome"' && has "$2" || fail "example $1 does not say: $2"
    ok "example $1: $2"
}

for _ in $(seq 1 90); do [ "$(visit /login)" = 200 ] && break; sleep 2; done
[ "$(visit /login)" = 200 ] || fail "the application did not start"
ok "the application answers at $base"

for container in $(docker compose ps --all --quiet); do
    docker inspect --format '{{range .NetworkSettings.Ports}}{{range .}}{{.HostIp}} {{end}}{{end}}' "$container"
done | tr ' ' '\n' | sed '/^$/d' | sort | uniq --count > "$work/ports"
[ "$(awk '{print $1, $2}' "$work/ports")" = "1 127.0.0.1" ] || fail "a container can be reached from other computers: $(cat "$work/ports")"
ok "one port, only on this computer"

reaches() { docker compose exec -T ai-service python -c "import socket, sys; host, port = sys.argv[1].split(':'); socket.create_connection((host, int(port)), 3)" "$1" 2> /dev/null; }
# The first one has to work, otherwise the two others would prove nothing
reaches 127.0.0.1:8100 || fail "the AI service does not run"
for host in 1.1.1.1:443 database:3306; do
    if reaches "$host"; then fail "the AI service reaches $host"; fi
done
ok "the AI service reaches neither the internet nor the database"

[ "$(visit /home)" = 302 ] || fail "a guest can open the clinic"
[ "$(visit /register)" = 403 ] || fail "the registration is open"
ok "guests see nothing and can not register"

[ "$(submit /login /login --data-urlencode email=owner@example.com --data-urlencode password=demo-only-password)" = 200 ] || fail "the owner can not sign in"
[ "$(visit /home)" = 200 ] || fail "the first page does not open after the sign-in"
for patient in Sample Muster Test Demo; do has "$patient" || fail "$patient is not in the list of today"; done
ok "the owner signs in and sees the patients of today"
# The name is in the address of the search, so it must not be in a log (see the end)
[ "$(visit '/patients/show?search_text=Muster')" = 200 ] && has Jonas || fail "the search does not find a patient"
ok "the search finds a patient"

example medication "1 possible conflict found"
example schedule "These entries can not all be true"
example injection "This question was not searched"
example guidelines "The guidelines disagree"
example photo "the shape model does not know such pictures"

docker compose stop ai-service > /dev/null 2>&1
example medication "Nothing was checked"
for page in /home /patients /patients/create /appointments /financial /financial/create /users/edit /users/activities_logs /ai/status /guidelines; do
    [ "$(visit "$page")" = 200 ] || fail "$page does not open without the AI service"
done
ok "every page of the clinic works without the AI service"

docker compose restart app > /dev/null 2>&1
for _ in $(seq 1 60); do [ "$(visit /login)" != 000 ] && break; sleep 1; done
docker compose logs --no-color app > "$work/log" 2>&1
grep --quiet 'The database is not empty' "$work/log" || fail "the second start did not find the clinic of the first one"
rm "$work/cookies"
[ "$(submit /login /login --data-urlencode email=owner@example.com --data-urlencode password=demo-only-password)" = 200 ] && has Sample || fail "the clinic is not there after a restart"
ok "a restart keeps the clinic and its data"

docker compose logs --no-color > "$work/log" 2>&1
if grep --ignore-case --extended-regexp 'muster|epilepsy|quelvatrin|fampridine|penicillin|base64:' "$work/log" > "$work/page"; then fail "the logs hold data of patients or a secret"; fi
ok "no data of patients and no secret in the logs"
