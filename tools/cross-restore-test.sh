#!/bin/bash
# A backup made on one database server restored on a site that runs on the other kind (MySQL <-> MariaDB), with the
# shipped tools/backup.php only, then the content compared table by table with the source.
#
#   bash tools/cross-restore-test.sh SOURCE_SITE_DIR TARGET_SITE_DIR TARGET_BASE_URL [RUN_AS_USER]
#
# Both sites must be installed (each with its own config/config.php and database). The source is only read. The
# target's database is replaced by the restore (its own address settings and credentials are kept, as the CLI does by
# default). Compared afterwards: row counts and an order-independent content hash of every content table (articles,
# categories, tags, links, users, comments, media, pages, menus, redirects, settings without per-server keys).
# Exit 1 on the first failure.
set -euo pipefail
SRC=$1; DST=$2; BASE=${3%/}; AS=${4:-}
asu() { if [ -n "$AS" ]; then sudo -u "$AS" -H "$@"; else "$@"; fi; }
run() { asu php "$@"; }
fail() { echo "FAIL: $*" >&2; exit 1; }
ok() { echo "ok   $*"; }

engine() { asu php -r '$c=(require $argv[1])["db"]; $p=new PDO("mysql:host={$c["host"]};port=".(int)($c["port"]??3306).";dbname={$c["name"]}",$c["user"],$c["pass"]); echo $p->query("SELECT VERSION()")->fetchColumn();' "$1/config/config.php"; }
echo "source: $(engine "$SRC")   target: $(engine "$DST")"

out=$(cd "$SRC" && run tools/backup.php create --name="Cross-server check" --scope=full 2>&1) || { echo "$out"; fail "backup on the source failed"; }
id=$(echo "$out" | sed -n 's/^Backup #\([0-9]*\) completed and verified.*/\1/p' | tail -1)
[ -n "$id" ] || { echo "$out"; fail "no backup id"; }
zip=$(cd "$SRC" && asu sh -c 'ls -t storage/backups/archives/*.zip' | head -1)
ok "backup #$id on the source: $(echo "$out" | tail -1 | sed 's/.*verified: //')"
asu cat "$SRC/$zip" > "${TMPDIR:-/tmp}/cross-restore.zip"
chmod 644 "${TMPDIR:-/tmp}/cross-restore.zip"

out=$(cd "$DST" && run tools/backup.php import "${TMPDIR:-/tmp}/cross-restore.zip" --name="From the other server" 2>&1) || { echo "$out"; fail "import on the target failed"; }
echo "$out" | sed 's/^/     /'
tid=$(echo "$out" | sed -n 's/^Imported as backup #\([0-9]*\).*/\1/p')
[ -n "$tid" ] || fail "no imported backup id"
ok "imported on the target as backup #$tid"
(cd "$DST" && run tools/backup.php verify "$tid" > "${TMPDIR:-/tmp}/cross-verify.out" 2>&1) || { cat "${TMPDIR:-/tmp}/cross-verify.out"; fail "the imported backup does not pass verification on the target"; }
ok "the imported backup passes every check on the target (test restore into isolated tables included)"
out=$(cd "$DST" && run tools/backup.php restore "$tid" --yes 2>&1) || { echo "$out"; fail "the restore on the target failed"; }
echo "$out" | grep -q 'Status: SUCCESS' || { echo "$out"; fail "the restore did not report SUCCESS"; }
ok "restored on the target: SUCCESS"

# compare content table by table
asu php -r '
  $open = static function (string $f): PDO { $c = (require $f)["db"]; return new PDO("mysql:host={$c["host"]};port=" . (int) ($c["port"] ?? 3306) . ";dbname={$c["name"]};charset=utf8mb4", $c["user"], $c["pass"], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]); };
  $a = $open($argv[1] . "/config/config.php"); $b = $open($argv[2] . "/config/config.php");
  $tables = ["articles", "categories", "tags", "article_category", "article_tag", "article_authors", "users", "comments", "media", "pages", "nav_menus", "nav_items", "redirects", "web_stories", "advertisements", "settings"];
  $skip = "/^(upgrade_(failed_|flushed_)?signature|install_state|site_url|base_url|.*(_cron_|_token|_secret|_key|_tick|_last|_lock|_at)$)/";
  // credentials never travel in an unencrypted backup (App\Backup\Catalog::SECRET_PATTERN): the target keeps its own
  require $argv[1] . "/src/Backup/Catalog.php";
  $secret = App\Backup\Catalog::SECRET_PATTERN;
  $bad = 0;
  foreach ($tables as $t) {
    $has = static fn (PDO $p): bool => (bool) $p->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = " . $p->quote($t))->fetchColumn();
    if (!$has($a)) { continue; }
    if (!$has($b)) { echo "FAIL $t missing on the target\n"; $bad++; continue; }
    $sum = static function (PDO $p) use ($t, $skip, $secret): array {
      $n = 0; $acc = 0;
      foreach ($p->query("SELECT * FROM `$t`", PDO::FETCH_ASSOC) as $r) {
        if ($t === "settings" && (preg_match($skip, (string) $r["setting_key"]) || preg_match($secret, (string) $r["setting_key"]))) { continue; }
        $n++; $acc = ($acc + hexdec(substr(hash("sha256", json_encode(array_map(static fn ($v) => $v === null ? null : (string) $v, $r))), 0, 13))) % 0x3FFFFFFFFFFFFF;
      }
      return [$n, $acc];
    };
    [$na, $ha] = $sum($a); [$nb, $hb] = $sum($b);
    if ($na !== $nb || $ha !== $hb) { echo "FAIL $t: source $na rows, target $nb rows" . ($na === $nb ? " (contents differ)" : "") . "\n"; $bad++; }
    else { echo "ok   $t: $na rows identical\n"; }
  }
  exit($bad ? 1 : 0);
' "$SRC" "$DST" || fail "content differs between the source and the target"
for p in / /admin/login.php /sitemap.xml; do
  c=$(curl -s -o /dev/null -w '%{http_code}' "$BASE$p"); [ "$c" = 200 ] || fail "$p answers $c on the target after the restore"
done
ok "the target site answers (home, sign-in, sitemap) after the cross-server restore"
