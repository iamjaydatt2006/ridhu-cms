#!/bin/bash
# Ridhu CMS — build a clean upload package (ZIP) for a fresh installation.
#
#   bash tools/package.sh            → dist/ridhu-cms-<version>.zip  (v1.2.3 when HEAD is tagged, else <version>-<commit>)
#                                      + dist/ridhu-cms-<…>.zip.sha256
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

# the installation guides travel with the package (the root .htaccess refuses *.md, so they are never served)
for f in README.md CHANGELOG.md INSTALL.md DEPLOYMENT.md SECURITY.md HOSTING_REQUIREMENTS.md HOSTINGER_INSTALLATION.md \
         HOSTINGER_CRON_SETUP.md HOSTINGER_EMAIL_SETUP.md HOSTINGER_MIGRATION.md; do
  [ -f "$WORK/src/$f" ] && cp "$WORK/src/$f" "$WORK/site/$f"
done
# backup, update and database guides from docs/ (docs/ itself is not shipped)
for f in BACKUPS.md UPDATES.md DATABASE_COMPATIBILITY.md; do
  [ -f "$WORK/src/docs/$f" ] && cp "$WORK/src/docs/$f" "$WORK/site/$f"
done

# version: the tag on HEAD (vX.Y.Z) must match App\Cms::VERSION; untagged builds are named version-commit
VERSION="$(sed -n "s/.*const VERSION = '\([^']*\)'.*/\1/p" "$WORK/src/src/Cms.php" | head -1)"
[ -n "$VERSION" ] || { echo "could not read App\\Cms::VERSION" >&2; exit 1; }
TAG="$(git describe --tags --exact-match HEAD 2>/dev/null || true)"
if [ -n "$TAG" ]; then
  [ "$TAG" = "v$VERSION" ] || { echo "tag $TAG does not match App\\Cms::VERSION $VERSION" >&2; exit 1; }
  NAME="ridhu-cms-$TAG"
else
  NAME="ridhu-cms-v$VERSION-$COMMIT"
fi

# release.json: version, requirements, upgrade path and the SHA-256 of every file (the updater checks all of it)
#   RELEASE_SECURITY=1          mark the release as a security release (sites may install it automatically)
#   RELEASE_UPGRADE_FROM='>=1.0.0'   versions that may update to this one directly
command -v php >/dev/null || { echo "php is required (release.json)" >&2; exit 1; }
php "$WORK/src/tools/release-manifest.php" "$WORK/site" --commit="$COMMIT" ${RELEASE_SECURITY:+--security} \
  --upgrade-from="${RELEASE_UPGRADE_FROM:->=1.0.0}" >&2 || { echo "release.json could not be written" >&2; exit 1; }

OUT="$ROOT/dist/$NAME.zip"
rm -f "$OUT" "$OUT.sha256" "$OUT.sig" "$ROOT/dist/release.json"
(cd "$WORK/site" && find . -exec touch -h -d "@$(git -C "$ROOT" log -1 --format=%ct HEAD)" {} + && zip -qr -X "$OUT" .)
(cd "$ROOT/dist" && sha256sum "$NAME.zip" > "$NAME.zip.sha256")
cp "$WORK/site/release.json" "$ROOT/dist/release.json"
# optional Ed25519 signature (RELEASE_SIGNING_KEY = the 64-byte secret key, hex; App\Cms::RELEASE_PUBLIC_KEY holds
# the public half). Message: ridhu-cms-release:<sha256>:<zip name>
if [ -n "${RELEASE_SIGNING_KEY:-}" ]; then
  RIDHU_SHA="$(cut -d' ' -f1 "$OUT.sha256")" RIDHU_ZIP="$NAME.zip" php -r '
    $k = hex2bin(trim((string) getenv("RELEASE_SIGNING_KEY")));
    if ($k === false || strlen($k) !== SODIUM_CRYPTO_SIGN_SECRETKEYBYTES) { fwrite(STDERR, "RELEASE_SIGNING_KEY is not a hex Ed25519 secret key\n"); exit(1); }
    echo base64_encode(sodium_crypto_sign_detached("ridhu-cms-release:" . getenv("RIDHU_SHA") . ":" . getenv("RIDHU_ZIP"), $k)), "\n";
  ' > "$OUT.sig" || { rm -f "$OUT.sig"; echo "signing failed" >&2; exit 1; }
  echo "Signature: $OUT.sig"
fi
echo "Package: $OUT ($(du -h "$OUT" | cut -f1), $(cd "$WORK/site" && find . -type f | wc -l) files, commit $COMMIT)"
echo "SHA-256: $(cut -d' ' -f1 "$OUT.sha256")"
echo "Upload it to public_html, extract it there, then open https://your-domain/install.php"
