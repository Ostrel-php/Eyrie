#!/bin/sh
# Measures each application alone: the others are stopped, only PostgreSQL stays up. The order alternates at each round.
# ROUNDS=5 RUNTIMES="fpm worker" ./bench.sh [options of run.php, such as --seconds=3 --only=export]
set -eu
cd "$(dirname "$0")"

servers="eyrie-fpm doctrine-fpm eyrie-worker doctrine-worker nginx"
rm -rf var/results
mkdir -p var/results
docker compose stop $servers >/dev/null 2>&1
docker compose up --detach --wait db >/dev/null 2>&1

round=1
while [ "$round" -le "${ROUNDS:-5}" ]; do
    [ $((round % 2)) -eq 1 ] && apps="eyrie doctrine" || apps="doctrine eyrie"
    for runtime in ${RUNTIMES:-fpm worker}; do
        for app in $apps; do
            echo "Round $round: $app, $runtime" >&2
            server="$app-$runtime"
            [ "$runtime" = fpm ] && server="$server nginx"
            docker compose up --detach $server >/dev/null 2>&1
            sleep 2
            docker compose run --rm -T php php run.php --app="$app" --runtime="$runtime" --round="$round" "$@" >"var/results/$round-$runtime-$app.jsonl" 2>var/error.log || { cat var/results/$round-$runtime-$app.jsonl var/error.log >&2; exit 1; }
            docker compose stop $server >/dev/null 2>&1
        done
    done
    round=$((round + 1))
done
docker compose run --rm -T php php report.php 2>/dev/null
