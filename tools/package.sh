#!/bin/bash
# Ridhu CMS — build a clean upload package (ZIP) for a fresh installation.
#
#   bash tools/package.sh            → dist/ridhu-cms-<commit>.zip
#
# Do not zip the working folder by hand: it contains this computer's config/config.php, config/config.local.php
# and config/install.lock (the installer then says "Already installed" on the server and the site tries to use the
# local database), plus .git/, local uploads, logs and development tools.
#
# The package holds exactly what a cPanel deployment installs (tools/deploy/cpanel-deploy.sh into an empty
# folder): the committed files only, database/admin/ as admin/, install.php and database/install.sql, no
# configuration, no install lock, no .git, docs or development tools. Uncommitted changes are NOT included.
set -eu

ROOT="$(cd "$(dirname "$0")/.." && pwd)"
cd "$ROOT"
command -v git >/dev/null || { echo "git is required" >&2; exit 1; }
command -v zip >/dev/null || { echo "zip is required (sudo apt install zip)" >&2; exit 1; }
if [ -n "$(git status --porcelain --untracked-files=no)" ]; then
  echo "Note: uncommitted changes are not in the package (it is built from the last commit)." >&2
fi

COMMIT="$(git rev-parse --short HEAD)"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT
mkdir -p "$WORK/src" "$WORK/site" "$WORK/state" "$ROOT/dist"

# the committed tree only (never the local config, lock, uploads or .git)
git archive HEAD | tar -x -C "$WORK/src"
# same file selection as a deployment, into an empty folder
RIDHU_DEPLOY_STATE="$WORK/state" /bin/bash "$WORK/src/tools/deploy/cpanel-deploy.sh" "$WORK/site" > "$WORK/deploy.log" \
  || { cat "$WORK/deploy.log" >&2; exit 1; }

# never ship configuration or an install lock
for f in config/config.php config/config.local.php config/install.lock; do
  [ ! -e "$WORK/site/$f" ] || { echo "refusing to package $f" >&2; exit 1; }
done
[ -f "$WORK/site/install.php" ] && [ -f "$WORK/site/database/install.sql" ] && [ -f "$WORK/site/admin/login.php" ] \
  || { echo "package is incomplete" >&2; exit 1; }

OUT="$ROOT/dist/ridhu-cms-$COMMIT.zip"
rm -f "$OUT"
(cd "$WORK/site" && zip -qr -X "$OUT" .)
echo "Package: $OUT ($(du -h "$OUT" | cut -f1), $(cd "$WORK/site" && find . -type f | wc -l) files, commit $COMMIT)"
echo "Upload it to public_html, extract it there, then open https://your-domain/install.php"
