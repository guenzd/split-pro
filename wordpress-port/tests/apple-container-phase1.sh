#!/bin/sh
set -eu

ENGINE="${PHASE1_CONTAINER_CLI:-container}"
command -v "$ENGINE" >/dev/null 2>&1 || { echo "Container CLI not found: $ENGINE" >&2; exit 1; }
ROOT="$(CDPATH= cd -- "$(dirname -- "$0")/../.." && pwd)"

exists() {
  if [ "$ENGINE" = docker ]; then
    docker ps --all --quiet --filter "name=^/$1$" | grep -q .
  else
    "$ENGINE" list --all --quiet | grep -Fx "$1" >/dev/null 2>&1
  fi
}

start_one() {
  name="$1"
  image="$2"
  host_port="$3"
  container_port="$4"
  shift 4
  if exists "$name"; then
    "$ENGINE" start "$name" >/dev/null 2>&1 || true
  else
    "$ENGINE" run --name "$name" --detach --publish "127.0.0.1:$host_port:$container_port" "$@" "$image" >/dev/null
  fi
}

wait_one() {
  name="$1"
  check="$2"
  tries=0
  until "$ENGINE" exec "$name" sh -lc "$check" >/dev/null 2>&1; do
    tries=$((tries + 1))
    if [ "$tries" -ge 60 ]; then
      "$ENGINE" logs "$name" >&2 || true
      echo "Timed out waiting for $name" >&2
      exit 1
    fi
    sleep 2
  done
}

case "${1:-test}" in
  start)
    if [ "$ENGINE" != docker ]; then
      "$ENGINE" system start --enable-kernel-install
    fi
    start_one splitpro-pg-phase1 postgres:17-alpine 55441 5432 --env POSTGRES_USER=postgres --env POSTGRES_PASSWORD=test --env POSTGRES_DB=splitpro
    start_one splitpro-maria-phase1 mariadb:10.11 55442 3306 --env MARIADB_ROOT_PASSWORD=test --env MARIADB_DATABASE=splitpro
    start_one splitpro-mysql-phase1 mysql:8.0 55443 3306 --env MYSQL_ROOT_PASSWORD=test --env MYSQL_DATABASE=splitpro
    wait_one splitpro-pg-phase1 'pg_isready -U postgres -d splitpro'
    wait_one splitpro-maria-phase1 'healthcheck.sh --connect --innodb_initialized'
    wait_one splitpro-mysql-phase1 'mysqladmin ping -uroot -ptest --silent'
    echo 'Phase 1 database containers are ready.'
    ;;
  test)
    sh "$0" start
    php "$ROOT/wordpress-port/tests/balance-parity.php" 'pgsql:host=127.0.0.1;port=55441;dbname=splitpro' postgres test
    php "$ROOT/wordpress-port/tests/balance-parity.php" 'mysql:host=127.0.0.1;port=55442;dbname=splitpro;charset=utf8mb4' root test
    php "$ROOT/wordpress-port/tests/balance-parity.php" 'mysql:host=127.0.0.1;port=55443;dbname=splitpro;charset=utf8mb4' root test
    ;;
  stop)
    "$ENGINE" stop splitpro-pg-phase1 splitpro-maria-phase1 splitpro-mysql-phase1 >/dev/null 2>&1 || true
    ;;
  *)
    echo "Usage: $0 [start|test|stop]" >&2
    exit 2
    ;;
esac
