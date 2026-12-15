#!/bin/sh
# Worker mode, with a single worker: successive requests must not inherit from each other,
# and the memory of the worker must stay stable once its caches are warm.
set -eu

url=${WORKER_URL:-http://localhost:8083/worker.php}

get() {
    curl --fail --silent --show-error --retry 10 --retry-delay 1 --retry-all-errors "$url?min=$1"
}

field() { # JSON body, field name: the last integer value of that field
    printf '%s' "$1" | grep -o "\"$2\":[0-9]*" | tail -n 1 | cut -d: -f2
}

# min => expected number of users, from docker/postgres/init.sql (ages 36, 41, 85, 17, 25)
check() {
    body=$(get "$1")
    count=$(printf '%s' "$body" | grep -o '"id":' | wc -l)
    if [ "$count" -ne "$2" ]; then
        echo "min=$1: $count users instead of $2: $body" >&2
        exit 1
    fi
    if ! printf '%s' "$body" | grep -q '"worker":true'; then
        echo "Not served by a worker: $body" >&2
        exit 1
    fi
}

check 30 3
first=$(get 0)

rounds=20
i=0
while [ "$i" -lt "$rounds" ]; do
    check 0 5
    check 90 0
    check 30 3
    check 18 4
    check 50 1
    i=$((i + 1))
done

last=$(get 0)
served=$(( $(field "$last" requests) - $(field "$first" requests) ))
if [ "$served" -ne $((rounds * 5 + 1)) ]; then
    echo "Expected a single worker to serve every request, counted $served" >&2
    exit 1
fi
if [ "$(field "$first" memory)" -ne "$(field "$last" memory)" ]; then
    echo "Memory changed between requests: $(field "$first" memory) then $(field "$last" memory) bytes" >&2
    exit 1
fi

# The database closes the connection of the worker, as a restart does: the same worker opens it again
docker compose exec -T db psql --quiet --username=eyrie --dbname=eyrie --output=/dev/null \
    --command="SELECT pg_terminate_backend(pid, 5000) FROM pg_stat_activity WHERE datname = 'eyrie' AND pid <> pg_backend_pid()"
sleep 2
after=$(curl --fail --silent --show-error "$url?min=0")
if [ "$(field "$after" requests)" -ne $(($(field "$last" requests) + 1)) ]; then
    echo "The worker did not survive the loss of its connection: $after" >&2
    exit 1
fi
echo "Worker mode: $served requests without state leak, memory stable at $(field "$last" memory) bytes, connection opened again when lost"
