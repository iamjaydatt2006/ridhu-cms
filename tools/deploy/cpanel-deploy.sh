#!/bin/bash
# Ridhu CMS — deployment from a cPanel Git Version Control checkout into the website's document root.
# Called by .cpanel.yml:   /bin/bash tools/deploy/cpanel-deploy.sh DEPLOYPATH [CANONICAL_HOST]
#
# What it does (see DEPLOYMENT.md):
#   * copies the tracked application files (git ls-files) into DEPLOYPATH, database/admin/ → admin/;
#   * only files whose content changed are written, each one atomically (temporary name, then rename);
#   * every file it replaces is first saved to the backup of this run (outside the document root);
#   * never deletes anything in DEPLOYPATH (no sync, no rm);
#   * never writes production configuration (config/config.php, config/config.local.php, install lock),
#     never overwrites uploads (assets/uploads/), storage (storage/) or the website defaults (config/brand.php)
#     — files there are only added when they do not exist yet; their .htaccess protection files are kept current;
#   * install.php and database/install.sql are deployed only until the site is installed (config/config.php
#     exists); after that they are never restored or overwritten (an existing copy is left as it is);
#   * .htaccess: the cPanel-generated blocks of the existing file (PHP version, ini directives) are kept, the CMS
#     rules are taken from the repository and, when CANONICAL_HOST is given, the canonical-host block redirects
#     everything to https://CANONICAL_HOST;
#   * no database access, no secrets read or printed.
# State (logs, backups, manifests) is written to $RIDHU_DEPLOY_STATE (default: ~/.ridhu-deploy), never inside
# the document root. Safe to run repeatedly: an unchanged repository copies nothing.

set -u
umask 022

fail() { echo "DEPLOY FAILED: $*" >&2; [ -n "${LOG:-}" ] && echo "FAILED: $*" >> "$LOG"; exit 1; }
say()  { echo "$*"; [ -n "${LOG:-}" ] && echo "$*" >> "$LOG"; }

# ---------------------------------------------------------------- arguments and environment
DEST="${1:-}"
CANON="${2:-}"
[ -n "$DEST" ] || fail "no deployment path given (usage: cpanel-deploy.sh DEPLOYPATH [CANONICAL_HOST])"
DEST="${DEST%/}"
case "$DEST" in
  /*) ;;
  *) fail "the deployment path must be absolute: $DEST" ;;
esac
case "$DEST" in
  *..*|*'//'*) fail "the deployment path must not contain '..' or '//': $DEST" ;;
esac
[ -d "$DEST" ] || fail "the deployment path does not exist or is not a directory: $DEST"
[ -w "$DEST" ] || fail "the deployment path is not writable: $DEST"
[ "$DEST" != "/" ] && [ "$DEST" != "${HOME%/}" ] || fail "refusing to deploy into / or the home directory itself"
if [ -n "$CANON" ] && ! printf '%s' "$CANON" | grep -Eq '^[a-z0-9]([a-z0-9-]*[a-z0-9])?(\.[a-z0-9]([a-z0-9-]*[a-z0-9])?)+$'; then
  fail "CANONICAL_HOST must be a lower-case host name such as www.example.com (got: $CANON)"
fi

SRC="$(cd "$(dirname "$0")/../.." && pwd)"
[ -f "$SRC/index.php" ] && [ -f "$SRC/includes/bootstrap.php" ] && [ -d "$SRC/database/admin" ] || fail "the repository at $SRC does not look like Ridhu CMS"
case "$DEST/" in
  "$SRC"/*) fail "the deployment path is inside the repository ($SRC)" ;;
esac

for tool in cp mv mkdir chmod cmp sed grep awk date dirname tr; do
  command -v "$tool" >/dev/null 2>&1 || fail "required command not found: $tool"
done

STATE="${RIDHU_DEPLOY_STATE:-$HOME/.ridhu-deploy}"
case "$STATE/" in
  "$DEST"/*) fail "the deploy state folder must not be inside the document root" ;;
esac
TS="$(date +%Y%m%d-%H%M%S)-$$"
mkdir -p "$STATE/logs" "$STATE/backups" "$STATE/manifests" || fail "cannot create $STATE"
chmod 700 "$STATE" 2>/dev/null
LOG="$STATE/logs/deploy-$TS.log"
BK="$STATE/backups/$TS"
MAN="$STATE/manifests/$TS.txt"
: > "$LOG" || fail "cannot write $LOG"

# one deployment at a time
LOCKDIR="$STATE/deploy.lock"
if ! mkdir "$LOCKDIR" 2>/dev/null; then
  fail "another deployment is running (remove $LOCKDIR if a previous run was interrupted)"
fi
trap 'rmdir "$LOCKDIR" 2>/dev/null' EXIT

COMMIT="unknown"
if command -v git >/dev/null 2>&1 && git -C "$SRC" rev-parse --git-dir >/dev/null 2>&1; then
  COMMIT="$(git -C "$SRC" rev-parse --short HEAD 2>/dev/null || echo unknown)"
fi
say "Ridhu CMS deployment $TS: commit $COMMIT → $DEST${CANON:+ (canonical host $CANON)}"

INSTALLED=0
[ -f "$DEST/config/config.php" ] && INSTALLED=1
say "Site installed: $([ $INSTALLED = 1 ] && echo yes || echo 'no (installer files are deployed)')"

# ---------------------------------------------------------------- the file list
list_files() {
  if command -v git >/dev/null 2>&1 && git -C "$SRC" rev-parse --git-dir >/dev/null 2>&1; then
    git -C "$SRC" ls-files -z | tr '\0' '\n'
  else
    (cd "$SRC" && find . -type f ! -path './.git/*' | sed 's#^\./##')
  fi
}

# never deployed: version control, CI, documentation, development tools, the dev router, the deploy scripts
excluded() {
  case "$1" in
    lib/vendor/*|assets/vendor/*) return 1 ;;  # third-party code ships whole, with its licence files
    .git/*|.github/*|.gitignore|.gitattributes|.editorconfig|.cpanel.yml) return 0 ;;
    docs/*|reference/*|*.md|composer.json|composer.lock|router.php|phpstan.neon.dist) return 0 ;;
    tools/.htaccess|tools/cron.php|tools/backup.php|tools/resanitize.php|tools/db-collation.php|tools/xsd/*.xsd) return 1 ;;
    tools/*) return 0 ;;
    admin/*) return 0 ;;                       # a local preview copy, never the source
  esac
  return 1
}

# never written by a deployment (production secrets and state)
protected() {
  case "$1" in
    config/config.php|config/config.local.php|config/install.lock|config/mail.php) return 0 ;;
  esac
  return 1
}

# added when missing, never overwritten (site content and defaults that the site may have changed)
seed_only() {
  case "$1" in
    assets/uploads/.htaccess|storage/.htaccess|storage/*/.htaccess) return 1 ;;   # protection files stay current
    assets/uploads/*|storage/*|config/brand.php) return 0 ;;
  esac
  return 1
}

ADDED=0; UPDATED=0; SAME=0; KEPT=0; SKIPPED=0; ERRORS=0
: > "$MAN"
echo "# deployment $TS commit $COMMIT" >> "$MAN"

put() {   # put SOURCE_REL TARGET_REL
  local s="$SRC/$1" t="$DEST/$2" d
  if protected "$2"; then SKIPPED=$((SKIPPED + 1)); return; fi
  if [ $INSTALLED = 1 ] && { [ "$2" = "install.php" ] || [ "$2" = "database/install.sql" ]; }; then SKIPPED=$((SKIPPED + 1)); return; fi
  if [ -e "$t" ] || [ -L "$t" ]; then
    if [ -L "$t" ] || [ -d "$t" ]; then
      say "  kept (not a regular file on the server): $2"; KEPT=$((KEPT + 1)); return
    fi
    if cmp -s "$s" "$t"; then SAME=$((SAME + 1)); return; fi
    if seed_only "$2"; then KEPT=$((KEPT + 1)); echo "kept $2" >> "$MAN"; return; fi
    mkdir -p "$BK/$(dirname "$2")" && cp -p "$t" "$BK/$2" || { say "  ERROR: could not back up $2 — not changed"; ERRORS=$((ERRORS + 1)); return; }
    state="updated"
  else
    state="added"
  fi
  d="$(dirname "$t")"
  if [ ! -d "$d" ]; then
    mkdir -p "$d" || { say "  ERROR: could not create $(dirname "$2")"; ERRORS=$((ERRORS + 1)); return; }
  fi
  if cp "$s" "$t.ridhu-deploy-tmp" && chmod 644 "$t.ridhu-deploy-tmp" && mv -f "$t.ridhu-deploy-tmp" "$t"; then
    echo "$state $2" >> "$MAN"
    if [ "$state" = added ]; then ADDED=$((ADDED + 1)); else UPDATED=$((UPDATED + 1)); fi
  else
    [ -f "$t.ridhu-deploy-tmp" ] && mv -f "$t.ridhu-deploy-tmp" "$BK/.failed-$(basename "$2")" 2>/dev/null
    say "  ERROR: could not write $2"; ERRORS=$((ERRORS + 1))
  fi
}

# ---------------------------------------------------------------- copy
while IFS= read -r f; do
  [ -n "$f" ] || continue
  [ -f "$SRC/$f" ] && [ ! -L "$SRC/$f" ] || continue
  excluded "$f" && continue
  [ "$f" = ".htaccess" ] && continue                     # merged below
  case "$f" in
    database/admin/*) put "$f" "admin/${f#database/admin/}" ;;
    *) put "$f" "$f" ;;
  esac
done < <(list_files)

# folders the application writes to (created when missing, never emptied)
for d in storage storage/cache storage/logs storage/backups assets/uploads errors; do
  if [ ! -d "$DEST/$d" ]; then
    mkdir -p "$DEST/$d" && chmod 755 "$DEST/$d" && say "  created folder $d" || { say "  ERROR: could not create $d"; ERRORS=$((ERRORS + 1)); }
  fi
done
[ $INSTALLED = 0 ] && [ -d "$DEST/config" ] && chmod 755 "$DEST/config" 2>/dev/null   # the installer writes config.php here

# ---------------------------------------------------------------- .htaccess (merge)
merge_htaccess() {
  local new="$DEST/.htaccess.ridhu-deploy-tmp" cur="$DEST/.htaccess" esc
  : > "$new" || return 1
  if [ -f "$cur" ]; then
    # keep every cPanel-generated block (MultiPHP version handler, ini directives) exactly as cPanel wrote it
    sed -n '/^# BEGIN cPanel-generated/,/^# END cPanel-generated/p; /^# php -- BEGIN cPanel-generated/,/^# php -- END cPanel-generated/p' "$cur" >> "$new"
    [ -s "$new" ] && echo "" >> "$new"
  fi
  if [ -n "$CANON" ]; then
    local blk="$STATE/logs/canonical-$TS.tmp"
    esc="$(printf '%s' "$CANON" | sed 's/\./\\./g')"
    {
      echo "  # BEGIN canonical host (written by tools/deploy/cpanel-deploy.sh for $CANON)"
      echo "  # every address answers 301 to https://$CANON with the preferred path (RIDHU_URI, set above) and the same query; certificate checks pass through"
      echo '  RewriteCond %{REQUEST_URI} !^/\.well-known/'
      echo "  RewriteCond %{HTTP_HOST} !^$esc\$ [NC]"
      echo '  RewriteCond %{HTTP_HOST} !^(localhost|127\.0\.0\.1)(:\d+)?$ [NC]'
      echo "  RewriteRule ^ https://$CANON%{ENV:RIDHU_URI} [R=301,L,NE]"
      echo '  RewriteCond %{REQUEST_URI} !^/\.well-known/'
      echo '  RewriteCond %{HTTPS} off'
      echo '  RewriteCond %{HTTP:X-Forwarded-Proto} !https'
      echo "  RewriteRule ^ https://$CANON%{ENV:RIDHU_URI} [R=301,L,NE]"
      echo '  # END canonical host'
    } > "$blk" || return 1
    grep -q '# BEGIN canonical host' "$SRC/.htaccess" && grep -q '# END canonical host' "$SRC/.htaccess" || { rm -f "$blk"; return 1; }
    awk -v blk="$blk" '
      /# BEGIN canonical host/ { while ((getline line < blk) > 0) print line; skip = 1; next }
      /# END canonical host/   { skip = 0; next }
      !skip { print }
    ' "$SRC/.htaccess" >> "$new" || { rm -f "$blk"; return 1; }
    rm -f "$blk"
  else
    cat "$SRC/.htaccess" >> "$new" || return 1
  fi
  grep -q 'RewriteEngine On' "$new" || return 1
  if [ -f "$cur" ] && cmp -s "$new" "$cur"; then rm -f "$new"; SAME=$((SAME + 1)); return 0; fi
  if [ -f "$cur" ]; then
    mkdir -p "$BK" && cp -p "$cur" "$BK/.htaccess" || return 1
    echo "updated .htaccess" >> "$MAN"; UPDATED=$((UPDATED + 1))
  else
    echo "added .htaccess" >> "$MAN"; ADDED=$((ADDED + 1))
  fi
  chmod 644 "$new" && mv -f "$new" "$cur"
}
if ! merge_htaccess; then
  [ -f "$DEST/.htaccess.ridhu-deploy-tmp" ] && mv -f "$DEST/.htaccess.ridhu-deploy-tmp" "$STATE/logs/htaccess-failed-$TS" 2>/dev/null
  say "  ERROR: .htaccess could not be merged — the existing file is unchanged"; ERRORS=$((ERRORS + 1))
fi

# ---------------------------------------------------------------- report
echo "$COMMIT" > "$STATE/last-commit" 2>/dev/null
[ -d "$BK" ] && say "Backup of replaced files: $BK"
say "Manifest: $MAN"
say "Done: $ADDED added, $UPDATED updated, $SAME unchanged, $KEPT kept (site content), $SKIPPED skipped (configuration / installer), $ERRORS errors"
[ $INSTALLED = 0 ] && say "Next: open https://${CANON:-your-domain}/install.php to install the site."
[ $ERRORS = 0 ] || fail "$ERRORS file(s) could not be deployed (see $LOG); everything else is in place"
exit 0
