#!/bin/bash
# Backup and restore of an installed release package, with only what the package ships (tools/backup.php) and HTTP.
#
#   bash tools/package-restore-test.sh SITE_DIR BASE_URL STORY_SLUG IMAGE_PATH [RUN_AS_USER]
#
# STORY_SLUG and IMAGE_PATH come from the last line of tools/package-smoke-test.php. The script makes a full backup,
# verifies it, then damages the site the way an accident would (the story's database row deleted, the image file
# removed, a stray tag added), restores the backup, and checks that the story page, the image and the sign-in page
# are back and the stray tag is gone. RUN_AS_USER (e.g. www-data) runs the CLI as the web server's account.
# Exit 1 on the first failure.
set -euo pipefail
SITE=$1; BASE=${2%/}; SLUG=$3; IMG=$4; AS=${5:-}
asu() { if [ -n "$AS" ]; then sudo -u "$AS" -H "$@"; else "$@"; fi; }   # files of the site belong to the web server's account
run() { asu php "$@"; }
fail() { echo "FAIL: $*" >&2; exit 1; }
ok() { echo "ok   $*"; }
code() { curl -s -o /dev/null -w '%{http_code}' "$BASE$1"; }
sql() {   # sql "STATEMENT" -> first column of the first row (the site's own config.php holds the credentials)
  asu php -r '$c = (require $argv[1])["db"]; $p = new PDO("mysql:host={$c["host"]};port=" . (int) ($c["port"] ?? 3306) . ";dbname={$c["name"]};charset=utf8mb4", $c["user"], $c["pass"]);
          $r = $p->query($argv[2]); echo $r ? (string) $r->fetchColumn() : "";' "$SITE/config/config.php" "$1"
}

cd "$SITE"
[ "$(code "/article/$SLUG")" = 200 ] || fail "the story is not public before the backup"
[ "$(code "$IMG")" = 200 ] || fail "the image is not served before the backup"
articles=$(sql "SELECT COUNT(*) FROM articles")
media=$(sql "SELECT COUNT(*) FROM media")
users=$(sql "SELECT COUNT(*) FROM users")

out=$(run tools/backup.php create --name="Release package check" --scope=full 2>&1) || { echo "$out"; fail "the backup failed"; }
echo "$out" | tail -2
id=$(echo "$out" | sed -n 's/^Backup #\([0-9]*\) completed and verified.*/\1/p' | tail -1)
[ -n "$id" ] || fail "no backup id in the output"
ok "full backup #$id created and verified"
run tools/backup.php verify "$id" > "${TMPDIR:-/tmp}/verify.out" 2>&1 || { cat "${TMPDIR:-/tmp}/verify.out"; fail "backup #$id did not pass every check"; }
tail -1 "${TMPDIR:-/tmp}/verify.out"
ok "backup #$id passes every check, including the test restore into isolated tables"
zip=$(asu find storage/backups -name '*.zip' -newer config/config.php | head -1)
[ -n "$zip" ] || fail "the backup archive was not found under storage/backups/"
dbpass=$(asu php -r '$c=(require $argv[1])["db"]; echo $c["pass"];' "$SITE/config/config.php")
if [ "${#dbpass}" -ge 12 ]; then   # a short password could match random bytes; CI uses a long random one
  hits=$(asu unzip -p "$zip" manifest.json 'configuration/*' 'database/*' 2>/dev/null | grep -aFc "$dbpass" || true)
  [ "$hits" = 0 ] || fail "the archive contains the database password ($hits lines)"
  ok "the archive's manifest, configuration and database dump do not contain the database password"
fi
bk=$(code "/${zip}")
[[ "$bk" =~ ^(403|404)$ ]] || fail "the backup archive can be downloaded without signing in (HTTP $bk)"
ok "the backup archive is not downloadable over the web (HTTP $bk)"

# the accident
sql "DELETE FROM articles WHERE slug = '$SLUG'" > /dev/null
sql "INSERT INTO tags (name, slug) VALUES ('stray after backup', 'stray-after-backup')" > /dev/null
asu rm -f "$SITE/${IMG#/}"
[ "$(code "/article/$SLUG")" != 200 ] && [ "$(code "$IMG")" != 200 ] || fail "the damage did not take effect"
ok "damaged: story deleted, image removed, a stray tag added"

out=$(run tools/backup.php restore "$id" --yes 2>&1) || { echo "$out"; fail "the restore failed"; }
echo "$out" | tail -4
echo "$out" | grep -q 'Status: SUCCESS' || fail "the restore did not report SUCCESS"
ok "restore of backup #$id reports SUCCESS"

[ "$(code "/article/$SLUG")" = 200 ] || fail "the story is not back after the restore"
[ "$(code "$IMG")" = 200 ] || fail "the image is not back after the restore"
[ "$(sql "SELECT COUNT(*) FROM tags WHERE slug = 'stray-after-backup'")" = 0 ] || fail "the stray tag survived the restore"
[ "$(sql "SELECT COUNT(*) FROM articles")" = "$articles" ] && [ "$(sql "SELECT COUNT(*) FROM media")" = "$media" ] && [ "$(sql "SELECT COUNT(*) FROM users")" = "$users" ] \
  || fail "row counts differ after the restore"
[ "$(code /)" = 200 ] && [ "$(code /admin/login.php)" = 200 ] || fail "home page or sign-in page broken after the restore"
ok "after the restore: the story, the image, the counts (articles $articles, media $media, users $users), home and sign-in are as before"
