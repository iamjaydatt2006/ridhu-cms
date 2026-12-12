#!/bin/bash
# Ridhu CMS - the single test environment. One website on one port, one disposable database on MariaDB or MySQL, each
# on its own fixed port (tools/test-env.conf). Running services are reused; what this script starts, it stops.
#
# The website runs from an isolated copy of this working tree (TEST_CACHE_DIR/site: the tracked and new files, the admin
# as a deployment installs it, an empty storage/ and its own config/config.local.php). Tests may create backups, restore,
# lock the site or rewrite files there; this working tree and its configuration are never touched. CMD runs in the copy.
#
#   bash tools/test-env.sh up [ENGINE]         start what is missing, create the test database, sync and start the site
#   bash tools/test-env.sh run [ENGINE] CMD    up, run CMD, then down (also on failure and Ctrl-C)
#   bash tools/test-env.sh matrix CMD          run CMD on MariaDB, then on MySQL (one website, the same port)
#   bash tools/test-env.sh down                stop what this script started and drop the test database
#   bash tools/test-env.sh status              ports, owners and the active test database
#   bash tools/test-env.sh mysql-install       download and verify the MySQL tarball once (user space, no root)
#
# ENGINE is mariadb or mysql (default TEST_ENGINE). CMD gets TEST_BASE, TEST_ENGINE, TEST_DB_HOST, TEST_DB_PORT,
# TEST_DB_NAME, TEST_DB_USER, TEST_DB_PASS, TEST_ADMIN_USER and TEST_ADMIN_PASS.
# TEST_DB_ROOT (default: the engine's client as root) is used once per engine, to create the limited test account.
#
# Safety: the database name must contain "test"; nothing in this working tree is written; the system MariaDB is never
# started or stopped.
set -eu
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
# shellcheck source=tools/test-env.conf
. "$ROOT/tools/test-env.conf"
CACHE="${TEST_CACHE_DIR:-${XDG_CACHE_HOME:-$HOME/.cache}/ridhu-test}"
SITE="$CACHE/site"
STATE="$CACHE/state"
LOCAL="$SITE/config/config.local.php"
BASE="http://$TEST_HOST:$TEST_WEB_PORT"
MYSQL_DIR="$CACHE/mysql-$TEST_MYSQL_VERSION"
MYSQL_DATA="$CACHE/mysql-data-$TEST_MYSQL_VERSION"
MYSQL_SOCK="$CACHE/mysql.sock"
MYSQL_KEY=BCA43417C3B485DD128EC6D4B7B3B788A8D3785C   # MySQL Release Engineering <mysql-build@oss.oracle.com>

case "$TEST_DB_NAME" in *test*) ;; *) echo "TEST_DB_NAME must contain \"test\"" >&2; exit 2 ;; esac
mkdir -p "$STATE"

say() { echo "test-env: $*"; }
listening() { (exec 3<>"/dev/tcp/$TEST_HOST/$1") 2> /dev/null; }
alive() { [ -f "$1" ] && kill -0 "$(cat "$1")" 2> /dev/null; }
port_of() { if [ "$1" = mysql ]; then echo "$TEST_MYSQL_PORT"; else echo "$TEST_MARIADB_PORT"; fi; }
engine_ok() { case "$1" in mariadb|mysql) ;; *) echo "unknown engine \"$1\" (mariadb or mysql)" >&2; exit 2 ;; esac; }
is_engine() { [ "${1:-}" = mariadb ] || [ "${1:-}" = mysql ]; }

# The client of each engine: the MySQL tarball's own client for MySQL (its authentication), mariadb for MariaDB.
# The test account's password is in a private option file (mode 0600), never on the command line or in the environment.
client() {
  local e=$1; shift
  if [ "$e" = mysql ] && [ -x "$MYSQL_DIR/bin/mysql" ]; then LD_LIBRARY_PATH="$MYSQL_DIR/lib-extra" "$MYSQL_DIR/bin/mysql" "$@"
  elif [ "$e" = mysql ]; then mysql "$@"
  else mariadb "$@"; fi
}
dbuser() {
  local e=$1; shift
  local cnf="$STATE/client-$e.cnf"
  if [ ! -f "$cnf" ]; then
    (umask 077; printf '[client]\nhost=%s\nport=%s\nuser=%s\npassword=%s\n' "$TEST_HOST" "$(port_of "$e")" "$TEST_DB_USER" "$TEST_DB_PASS" > "$cnf")
  fi
  client "$e" --defaults-extra-file="$cnf" "$@"
}
dbroot() {
  local e=$1; shift
  if [ -n "${TEST_DB_ROOT:-}" ]; then $TEST_DB_ROOT "$@"
  elif [ "$e" = mysql ] && [ -S "$MYSQL_SOCK" ]; then client mysql --socket="$MYSQL_SOCK" -u root "$@"
  else client "$e" -h "$TEST_HOST" -P "$(port_of "$e")" -u root "$@"; fi
}

# ---------------------------------------------------------------- MySQL in user space
mysql_install() {
  [ -x "$MYSQL_DIR/bin/mysqld" ] && return 0
  local f="mysql-$TEST_MYSQL_VERSION-linux-glibc2.28-x86_64-minimal.tar.xz"
  local url="https://cdn.mysql.com/Downloads/MySQL-${TEST_MYSQL_VERSION%.*}/$f"
  mkdir -p "$CACHE/gnupg" && chmod 700 "$CACHE/gnupg"
  [ -f "$CACHE/$f" ] || curl -sSfL -o "$CACHE/$f" "$url"
  curl -sSfL -o "$CACHE/$f.asc" "$url.asc"
  GNUPGHOME="$CACHE/gnupg" gpg -q --list-keys "$MYSQL_KEY" > /dev/null 2>&1 \
    || GNUPGHOME="$CACHE/gnupg" gpg -q --keyserver hkps://keyserver.ubuntu.com --recv-keys "$MYSQL_KEY"
  GNUPGHOME="$CACHE/gnupg" gpg -q --status-fd 1 --verify "$CACHE/$f.asc" "$CACHE/$f" 2> /dev/null | grep -q "VALIDSIG $MYSQL_KEY" \
    || { echo "the MySQL tarball does not carry a valid signature of $MYSQL_KEY" >&2; rm -f "$CACHE/$f"; exit 1; }
  mkdir -p "$MYSQL_DIR" && tar -xJf "$CACHE/$f" -C "$MYSQL_DIR" --strip-components=1
  rm -f "$CACHE/$f" "$CACHE/$f.asc"
  # Ubuntu 24.04+ ships libaio under its time64 name: a private link, no change to the system
  mkdir -p "$MYSQL_DIR/lib-extra"
  local aio; aio="$(ldconfig -p | awk '/libaio\.so\.1/ {print $NF; exit}')"
  if [ -n "$aio" ]; then ln -sf "$aio" "$MYSQL_DIR/lib-extra/libaio.so.1"; fi
  say "MySQL $TEST_MYSQL_VERSION installed in $MYSQL_DIR (signature verified)"
}

mysql_start() {
  if listening "$TEST_MYSQL_PORT"; then return 0; fi   # reuse whatever MySQL already answers on its port
  mysql_install
  local run=(env LD_LIBRARY_PATH="$MYSQL_DIR/lib-extra" "$MYSQL_DIR/bin/mysqld" --no-defaults --basedir="$MYSQL_DIR" --datadir="$MYSQL_DATA")
  if [ ! -d "$MYSQL_DATA/mysql" ]; then
    "${run[@]}" --initialize-insecure --log-error="$CACHE/mysql-init.log" || { cat "$CACHE/mysql-init.log" >&2; exit 1; }
  fi
  # small and quiet: no X protocol port, no binary log, no performance schema, a small buffer pool and redo log
  setsid "${run[@]}" --port="$TEST_MYSQL_PORT" --bind-address="$TEST_HOST" --socket="$MYSQL_SOCK" --pid-file="$CACHE/mysql.pid" \
    --mysqlx=OFF --skip-log-bin --performance-schema=OFF --skip-name-resolve --innodb-buffer-pool-size=64M \
    --innodb-redo-log-capacity=33554432 --max-connections=60 --log-error="$CACHE/mysql.log" < /dev/null > /dev/null 2>&1 &
  for _ in $(seq 1 100); do listening "$TEST_MYSQL_PORT" && break; sleep 0.2; done
  listening "$TEST_MYSQL_PORT" || { tail -20 "$CACHE/mysql.log" >&2; exit 1; }
  cp "$CACHE/mysql.pid" "$STATE/mysql.pid"           # started here, so "down" stops it
  say "MySQL $TEST_MYSQL_VERSION started on $TEST_HOST:$TEST_MYSQL_PORT"
}

mysql_stop() {
  alive "$STATE/mysql.pid" || { rm -f "$STATE/mysql.pid"; return 0; }
  kill "$(cat "$STATE/mysql.pid")"
  for _ in $(seq 1 100); do alive "$STATE/mysql.pid" || break; sleep 0.2; done
  rm -f "$STATE/mysql.pid"
  say "MySQL stopped"
}

# ---------------------------------------------------------------- the site copy
# The files a deployment would get from this working tree (tracked and new; never ignored ones such as
# config/config.php, uploads or logs), refreshed incrementally; files that left the tree leave the copy too.
site_sync() {
  mkdir -p "$SITE"
  git -C "$ROOT" ls-files -co --exclude-standard -z \
    | while IFS= read -r -d '' f; do if [ -e "$ROOT/$f" ]; then printf '%s\0' "$f"; fi; done | sort -z > "$STATE/want"
  rsync -a --from0 --files-from="$STATE/want" "$ROOT/" "$SITE/"
  (cd "$SITE" && find . -type f ! -path './admin/*' ! -path './storage/*' ! -path './assets/uploads/*' ! -path './config/config.local.php' -print0 \
    | sed -z 's#^\./##' | sort -z) > "$STATE/have"
  comm -z -23 "$STATE/have" "$STATE/want" | (cd "$SITE" && xargs -0 -r rm -f)
  rsync -a --delete "$SITE/database/admin/" "$SITE/admin/"
}

# storage/ and uploads start empty with every new test database: only their tracked skeleton files
site_reset_state() {
  rm -rf "$SITE/storage" "$SITE/assets/uploads"
  git -C "$ROOT" ls-files -z storage assets/uploads | rsync -a --from0 --files-from=- "$ROOT/" "$SITE/"
  mkdir -p "$SITE/storage/cache" "$SITE/storage/logs"
}

config_up() {
  local e=$1 port
  port="$(port_of "$e")"
  printf '%s\n' "<?php" "declare(strict_types=1);" "// written by tools/test-env.sh for the test copy ($e)" "return [" \
    "    'db' => ['host' => '$TEST_HOST', 'port' => $port, 'name' => '$TEST_DB_NAME', 'user' => '$TEST_DB_USER', 'pass' => '$TEST_DB_PASS', 'charset' => 'utf8mb4']," \
    "    'app' => ['name' => 'Test Site', 'debug' => false, 'base_url' => '$BASE', 'timezone' => 'Asia/Kolkata', 'locale' => 'en']," \
    "    'mail' => ['host' => '', 'port' => 465, 'encryption' => 'ssl', 'username' => '', 'password' => '', 'from_email' => '', 'from_name' => '']," \
    "    'cms' => ['name' => 'Ridhu CMS']," "];" > "$LOCAL"
  echo "$e" > "$STATE/engine"
}

# ---------------------------------------------------------------- test database
db_up() {
  local e=$1
  listening "$(port_of "$e")" || { echo "$e does not answer on port $(port_of "$e")" >&2; exit 1; }
  if ! dbuser "$e" -e "SELECT 1" > /dev/null 2>&1; then
    dbroot "$e" -e "CREATE USER IF NOT EXISTS '$TEST_DB_USER'@'$TEST_HOST' IDENTIFIED BY '$TEST_DB_PASS';
                    GRANT ALL ON \`$TEST_DB_NAME\`.* TO '$TEST_DB_USER'@'$TEST_HOST';"
  fi
  dbuser "$e" -e "CREATE DATABASE IF NOT EXISTS \`$TEST_DB_NAME\` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci"
  if [ "$(dbuser "$e" -N -e "SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA='$TEST_DB_NAME'")" = "0" ]; then
    dbuser "$e" "$TEST_DB_NAME" < "$SITE/database/install.sql"
    dbuser "$e" "$TEST_DB_NAME" < "$SITE/database/demo/demo.sql"
    local hash; hash="$(php -r 'echo password_hash($argv[1], PASSWORD_DEFAULT);' "$TEST_ADMIN_PASS")"
    dbuser "$e" "$TEST_DB_NAME" -e "UPDATE users SET password_hash='$hash' WHERE username='$TEST_ADMIN_USER'"
  fi
}

db_drop() { dbuser "$1" -e "DROP DATABASE IF EXISTS \`$TEST_DB_NAME\`" 2> /dev/null || true; }

# ---------------------------------------------------------------- website
# The PHP server that listens on the website port and serves the test copy, or nothing. Found by port and working
# directory, never by a remembered process id alone: a server left behind by an interrupted run is found too.
web_pid() {
  local pids pid
  pids=" $(ss -Htlnp "sport = :$TEST_WEB_PORT" 2> /dev/null | grep -o 'pid=[0-9]*' | cut -d= -f2 | sort -un | tr '\n' ' ') "
  for pid in $pids; do
    # the master: serves the test copy, and its parent is not one of the listening processes (those are its workers)
    if [ "$(readlink "/proc/$pid/cwd" 2> /dev/null)" = "$SITE" ] && [[ "$pids" != *" $(ps -o ppid= -p "$pid" | tr -d ' ') "* ]]; then
      echo "$pid"; return 0
    fi
  done
  return 1
}

web_start() {
  if web_pid > /dev/null; then return 0; fi              # the test copy is already served: reuse it
  if listening "$TEST_WEB_PORT"; then echo "port $TEST_WEB_PORT is held by another process; stop it (no second port is used)" >&2; exit 1; fi
  # OpenSSL: a configuration that can create EC keys (web push), whatever the distribution's default says
  printf '[req]\ndefault_bits = 2048\ndistinguished_name = dn\n[dn]\n' > "$STATE/openssl.cnf"
  # exec: the background job IS the server (no wrapper shell whose id would be remembered instead)
  (cd "$SITE" || exit 1; OPENSSL_CONF="$STATE/openssl.cnf" PHP_CLI_SERVER_WORKERS="$TEST_WORKERS" \
    exec setsid php -S "$TEST_HOST:$TEST_WEB_PORT" router.php) > "$STATE/web.log" 2>&1 < /dev/null &
  for _ in $(seq 1 50); do listening "$TEST_WEB_PORT" && break; sleep 0.1; done
  listening "$TEST_WEB_PORT" || { tail -20 "$STATE/web.log" >&2; exit 1; }
  say "website on $BASE (from $SITE)"
}

web_stop() {
  local pid
  pid="$(web_pid)" || return 0
  pkill -P "$pid" 2> /dev/null || true                # the worker processes
  kill "$pid" 2> /dev/null || true
  for _ in $(seq 1 50); do listening "$TEST_WEB_PORT" || break; sleep 0.1; done
}

# ---------------------------------------------------------------- commands
up() {
  local e=${1:-$TEST_ENGINE}; engine_ok "$e"
  if [ "$e" = mysql ]; then mysql_start; fi
  site_sync
  if [ ! -f "$STATE/engine" ]; then site_reset_state; fi   # a new test database gets an empty storage/ too
  db_up "$e"
  config_up "$e"
  web_start
  say "ready: $BASE -> $e:$(port_of "$e")/$TEST_DB_NAME"
}

down() {
  web_stop
  if [ -f "$STATE/engine" ]; then db_drop "$(cat "$STATE/engine")"; fi
  rm -f "$STATE/engine" "$LOCAL"
  mysql_stop
  say "down: website stopped, $TEST_DB_NAME dropped"
}

with_env() {
  local e=$1; shift
  (cd "$SITE" && TEST_BASE="$BASE" TEST_ENGINE="$e" TEST_DB_HOST="$TEST_HOST" TEST_DB_PORT="$(port_of "$e")" TEST_DB_NAME="$TEST_DB_NAME" \
    TEST_DB_USER="$TEST_DB_USER" TEST_DB_PASS="$TEST_DB_PASS" TEST_ADMIN_USER="$TEST_ADMIN_USER" TEST_ADMIN_PASS="$TEST_ADMIN_PASS" \
    OPENSSL_CONF="$STATE/openssl.cnf" "$@")
}

status() {
  local p
  for p in "website:$TEST_WEB_PORT" "mariadb:$TEST_MARIADB_PORT" "mysql:$TEST_MYSQL_PORT"; do
    if listening "${p#*:}"; then echo "${p%%:*} :${p#*:} listening"; else echo "${p%%:*} :${p#*:} -"; fi
  done
  if web_pid > /dev/null; then echo "website serves the test copy (pid $(web_pid))"; fi
  if alive "$STATE/mysql.pid"; then echo "mysql started by test-env (pid $(cat "$STATE/mysql.pid"))"; fi
  if [ -f "$STATE/engine" ]; then echo "test copy $SITE -> $(cat "$STATE/engine"):$(port_of "$(cat "$STATE/engine")")/$TEST_DB_NAME"; else echo "no test database"; fi
}

case "${1:-}" in
  up) up "${2:-}" ;;
  down) down ;;
  status) status ;;
  mysql-install) mysql_install ;;
  run)
    shift; e=$TEST_ENGINE; if is_engine "${1:-}"; then e=$1; shift; fi
    [ $# -gt 0 ] || { echo "usage: test-env.sh run [ENGINE] COMMAND..." >&2; exit 2; }
    trap down EXIT INT TERM
    up "$e"
    with_env "$e" "$@"
    ;;
  matrix)
    shift; [ $# -gt 0 ] || { echo "usage: test-env.sh matrix COMMAND..." >&2; exit 2; }
    trap down EXIT INT TERM
    rc=0
    for e in mariadb mysql; do
      if [ -f "$STATE/engine" ]; then db_drop "$(cat "$STATE/engine")"; rm -f "$STATE/engine"; fi   # fresh database and storage per engine
      up "$e"
      say "=== $e"
      with_env "$e" "$@" || rc=$?
    done
    exit $rc
    ;;
  *) sed -n '2,21p' "$0" | sed 's/^# \{0,1\}//'; exit 2 ;;
esac
