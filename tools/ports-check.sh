#!/bin/bash
# Ridhu CMS - checks that every workflow and test script uses the ports of tools/test-env.conf and nothing else:
# the website on TEST_WEB_PORT, MariaDB on TEST_MARIADB_PORT, MySQL on TEST_MYSQL_PORT, the fake SMTP server on
# TEST_SMTP_PORT. Static, no network, no services: runs in a second, locally and in CI (job "hygiene").
#
#   bash tools/ports-check.sh            exit 1 and one line per finding when a port differs
set -eu
ROOT="$(cd "$(dirname "$0")/.." && pwd)"
# shellcheck source=tools/test-env.conf
. "$ROOT/tools/test-env.conf"
allowed=" $TEST_WEB_PORT $TEST_MARIADB_PORT $TEST_MYSQL_PORT $TEST_SMTP_PORT "
bad=0
report() { echo "$1: $2"; bad=1; }

for f in "$ROOT"/.github/workflows/*.yml "$ROOT"/tools/*.sh "$ROOT"/tools/test-env.conf; do
  rel="${f#"$ROOT"/}"
  # only the lines that mention a port or a service mapping are examined
  while IFS= read -r hit; do
    n="${hit%%:*}"; line="${hit#*:}"
    # addresses, listeners and --port style options with a literal number
    for port in $(printf '%s\n' "$line" | grep -oE '(127\.0\.0\.1|localhost):[0-9]{2,5}|Listen [0-9]{2,5}|-(-db|-smtp)?-port=[0-9]{2,5}|-P ?[0-9]{4,5}|port[" ]*=>? *[0-9]{4,5}' | grep -oE '[0-9]{2,5}$'); do
      case "$allowed" in *" $port "*) ;; *) report "$rel:$n" "port $port is not one of the assigned ports ($allowed)" ;; esac
      if [[ "$line" =~ (Listen|php\ .*-S) ]] && [ "$port" != "$TEST_WEB_PORT" ]; then report "$rel:$n" "a website listens on $port, not $TEST_WEB_PORT"; fi
    done
    # service containers: ports: ['HOST:CONTAINER']
    if [[ "$line" =~ ports:\ *\[\'([0-9]+):[0-9]+\'\] ]]; then
      host="${BASH_REMATCH[1]}"
      image="$(sed -n "1,${n}p" "$f" | grep -oE 'image: *[^ ]+' | tail -1 | sed 's/image: *//')"
      case "$image" in
        mariadb*) [ "$host" = "$TEST_MARIADB_PORT" ] || report "$rel:$n" "MariaDB ($image) on $host, assigned $TEST_MARIADB_PORT" ;;
        mysql*)   [ "$host" = "$TEST_MYSQL_PORT" ]   || report "$rel:$n" "MySQL ($image) on $host, assigned $TEST_MYSQL_PORT" ;;
        *)        report "$rel:$n" "service \"$image\" on $host: a matrix image must choose its port by engine (see tools/test-env.conf)" ;;
      esac
    fi
  done < <(grep -nE '[0-9]{4}|ports:' "$f" || true)
done
[ "$bad" = 0 ] && echo "ports: every workflow and script uses the assigned ports ($allowed)"
exit "$bad"
