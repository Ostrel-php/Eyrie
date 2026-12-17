#!/usr/bin/env bash
# run.sh <trial> [arguments]: runs a script of trials/ (PHP=8.4|8.5|8.6, MONGO=8|9), such as: MONGO=8 work/odm/run.sh oracle
# run.sh down: removes the servers. Needs the dependencies of the project: make install
set -euo pipefail
root=$(cd "$(dirname "$0")/../.." && pwd) php=${PHP:-8.5} mongo=${MONGO:-9}
servers=(odm-mongo-8 odm-mongo-9 odm-mongo-alone)
if [[ ${1:?trial, or down} == down ]]; then
    docker rm --force --volumes "${servers[@]}" > /dev/null 2>&1 || true
    docker network rm odm-spike > /dev/null 2>&1 || true
    exit
fi

if ! docker image inspect "odm-spike:$php" > /dev/null 2>&1; then
    (cd "$root" && PHP_VERSION=$php docker compose build php)
    # The image of PHP 8.6 has no pecl command
    file=Dockerfile; [[ $php == 8.6 ]] && file=Dockerfile.86
    docker build --build-arg "V=$php" --tag "odm-spike:$php" --file "$root/work/odm/$file" "$root/work/odm"
fi

docker network inspect odm-spike > /dev/null 2>&1 || docker network create odm-spike > /dev/null
start() { # <name> <image> [arguments of mongod]
    docker container inspect "$1" > /dev/null 2>&1 && return
    docker run --detach --name "$1" --network odm-spike --tmpfs /data/db "$2" --bind_ip_all "${@:3}" > /dev/null
    until docker exec "$1" mongosh --quiet --eval 'db.runCommand({ping: 1}).ok' > /dev/null 2>&1; do sleep 1; done
    [[ $# == 2 ]] && return
    docker exec "$1" mongosh --quiet --eval "rs.initiate({_id: 'rs0', members: [{_id: 0, host: '$1:27017'}]})" > /dev/null
    until [[ $(docker exec "$1" mongosh --quiet --eval 'db.hello().isWritablePrimary') == true ]]; do sleep 1; done
}
start odm-mongo-8 mongo:8.0 --replSet rs0
start odm-mongo-9 mongo:9.0 --replSet rs0
start odm-mongo-alone mongo:9.0

docker run --rm --network odm-spike --volume "$root:/app:ro" --env "M=odm-mongo-$mongo" "odm-spike:$php" \
    php -d memory_limit=1G "/app/work/odm/trials/$1.php" "${@:2}"
