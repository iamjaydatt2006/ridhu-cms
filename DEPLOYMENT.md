# Deploying with cPanel Git Version Control

> Not on cPanel? Hostinger's hPanel does not run `.cpanel.yml`. Install from the release ZIP instead:
> [HOSTINGER_INSTALLATION.md](HOSTINGER_INSTALLATION.md). Updates then come from Admin → Updates.

This guide deploys Ridhu CMS from GitHub to a cPanel account with **Git Version Control** and the `.cpanel.yml`
file in this repository. It is written for the production site:

| | |
|---|---|
| Website | https://www.theridhutimes.com |
| cPanel user | `fcfuxnab` |
| Repository (clone) path | `/home/fcfuxnab/repositories/ridhu-cms` |
| Document root (deploy path) | `/home/fcfuxnab/public_html/` |
| GitHub repository | https://github.com/iamjaydatt2006/ridhu-cms (public, branch `main`) |

For another site, change the two `export` lines in `.cpanel.yml` (deploy path and canonical host name).

Requirements on the server: PHP 8.1 or newer (cPanel MultiPHP, `ea-php82` is set today) with `pdo_mysql`,
`mbstring`, `fileinfo`, `gd` or `imagick` and `zip`; MySQL 5.7+ or MariaDB 10.4+. No Composer, Node.js or rsync is
needed: PHP libraries are committed in `lib/vendor/`, and the deploy script uses only `bash` and standard tools
(`cp`, `mv`, `mkdir`, `chmod`, `cmp`, `sed`, `grep`, `awk`, `date`, `tr`). It checks that they exist before it starts.

## 1. Clone the repository in cPanel

1. cPanel » Files » **Git Version Control** » **Create**.
2. Turn on **Clone a Repository**.
3. **Clone URL:** `https://github.com/iamjaydatt2006/ridhu-cms.git`
4. **Repository Path:** `/home/fcfuxnab/repositories/ridhu-cms`
   (keep the clone outside `public_html`, so `.git/` and the development files are never reachable from the web).
5. **Repository Name:** `ridhu-cms`
6. Click **Create**. cPanel clones the default branch (`main`).

The repository is public, so no deploy key is needed. If it is made private later, add an SSH deploy key
(cPanel » SSH Access » Manage Keys, then GitHub » Settings » Deploy keys, read-only) and clone with
`git@github.com:iamjaydatt2006/ridhu-cms.git`.

## 2. How `.cpanel.yml` works

When you click **Deploy HEAD Commit** (or push directly to the cPanel repository), cPanel runs the tasks in
`.cpanel.yml` from the repository folder:

```yaml
deployment:
  tasks:
    - export DEPLOYPATH=/home/fcfuxnab/public_html/
    - export CANONICAL_HOST=www.theridhutimes.com
    - /bin/bash tools/deploy/cpanel-deploy.sh "$DEPLOYPATH" "$CANONICAL_HOST"
```

cPanel only deploys when `.cpanel.yml` is committed at the top of the repository and the clone has no
uncommitted changes. Do not edit files inside `/home/fcfuxnab/repositories/ridhu-cms`; change them on GitHub
and pull.

`tools/deploy/cpanel-deploy.sh` does the work:

- **Which files.** It copies the files tracked by Git (`git ls-files`). The admin panel source `database/admin/`
  is copied to `admin/` (it must be served at `/admin/`).
- **Never deployed.** `.git/`, `.github/`, `.gitignore`, `.gitattributes`, `.editorconfig`, `.cpanel.yml`,
  every `*.md` file, `docs/`, `reference/`, `composer.json`/`composer.lock`, `router.php` (the local dev server
  router), and everything in `tools/` except `tools/cron.php`, `tools/backup.php`, `tools/resanitize.php`,
  `tools/xsd/*.xsd` (used by the SEO validator) and `tools/.htaccess`. The deploy script itself is not deployed.
- **Only changes are written.** A file is written only when its content differs from the server copy
  (`cmp`). Each write goes to a temporary name in the same folder and is then renamed, so a visitor never gets a
  half-written file. Files get mode 644, created folders 755. Nothing is ever made world-writable.
- **Nothing is deleted.** The script has no delete or sync step. Files that exist only on the server (yours,
  cPanel's `.user.ini`, `php.ini`, `cgi-bin/`, `.well-known/`, `error_log`) are left alone. A file removed from the
  repository stays on the server until you remove it yourself.
- **Backups.** Before a server file is replaced, it is copied to `~/.ridhu-deploy/backups/<run>/` (outside the
  document root). Every run writes a log to `~/.ridhu-deploy/logs/` and a manifest of what it added, updated and
  kept to `~/.ridhu-deploy/manifests/`.
- **One run at a time.** A lock folder `~/.ridhu-deploy/deploy.lock` stops two deployments from overlapping.
- **Repeatable.** Running it again with no new commits writes nothing ("0 added, 0 updated").
- **No database access.** Deployments never connect to MySQL and never read or print `config/config.php`.

### What is preserved

| Path | Behaviour |
|---|---|
| `config/config.php`, `config/config.local.php`, `config/install.lock` | Never written, never read. They are not in Git. |
| `assets/uploads/` | Added only when missing, never overwritten (`assets/uploads/.htaccess` is kept current: it stops scripts running in uploads). |
| `storage/` (cache, logs, backups, media trash) | Same: added only when missing; the `.htaccess` files that deny web access are kept current. |
| `config/brand.php` (website defaults) | Added on the first deployment, never overwritten afterwards. |
| `errors/` (generated error pages) | Not in Git; the folder is created if missing, its files are never touched. |
| `install.php`, `database/install.sql` | Deployed only while the site is not installed (`config/config.php` does not exist). After installation they are never restored or overwritten. |
| Any other file that exists only on the server | Left as it is. |

### `.htaccess`

The root `.htaccess` is merged, not copied:

1. The cPanel-generated blocks of the server's current file are kept exactly as cPanel wrote them
   (`# BEGIN cPanel-generated php ini directives …` and `# php -- BEGIN cPanel-generated handler …`, which select
   PHP 8.2 and the error log). Change them only in cPanel » MultiPHP Manager / MultiPHP INI Editor.
2. The CMS rules from the repository follow (clean URLs, security headers, blocks for `src/`, `includes/`,
   `database/`, `config/`, `storage/`, `lib/`, `tools/`, dotfiles, `composer.*`).
3. The block between `# BEGIN canonical host` and `# END canonical host` is replaced with rules for
   `CANONICAL_HOST`:
   - any other host name (`theridhutimes.com`, an IP address …) → `301 https://www.theridhutimes.com/same/path?same=query`;
   - `http://www.theridhutimes.com/…` → `301 https://www.theridhutimes.com/…` (skipped when the request already came
     over HTTPS through a proxy such as Cloudflare, `X-Forwarded-Proto: https`, so there is no redirect loop);
   - `/.well-known/` (SSL certificate checks) is never redirected.

   Every address reaches the canonical one in a single redirect, and the merged file contains this block once.

Any other hand-made line in the server's `.htaccess` (outside the cPanel blocks) is replaced. The previous file
is always saved in the run's backup folder first. Put permanent custom rules in the repository's `.htaccess`.

## 3. First release

1. **Database.** cPanel » MySQL Databases: create a database (for example `fcfuxnab_ridhu`) and a user with a
   strong password, and add the user to the database with **All Privileges**.
2. **Deploy.** Git Version Control » `ridhu-cms` » **Manage** » **Pull or Deploy** » **Deploy HEAD Commit**.
   The first run copies about 690 files into `public_html`, including `install.php` and `database/install.sql`.
3. **DNS and SSL.** `www.theridhutimes.com` must resolve to the server and have a valid certificate (cPanel »
   SSL/TLS Status » Run AutoSSL). With Cloudflare, use SSL/TLS mode **Full (strict)**; **Flexible** also works
   with these rules, but encrypts only the visitor-to-Cloudflare half.
4. **Install.** Open https://www.theridhutimes.com/install.php and follow the seven steps (see INSTALL.md §2):
   requirements, the database details from step 1 (use *Test connection*), website, administrator, options, the
   installation stages and the summary. The installer writes `config/config.php` and `config/install.lock`; from
   then on it is closed.
5. **Delete `install.php`**: use the button on the installer's last page, or cPanel » File Manager
   (`public_html/install.php`). Deployments will not put it back.
   `database/install.sql` can stay: web access to `database/` is denied, and the Backup & Restore tool reads it to
   recognise the CMS tables. Deleting it is safe for the website, but then keep backups complete by leaving it.
6. **Cron job.** cPanel » Cron Jobs, every minute (publishes scheduled stories on time):
   `/usr/local/bin/php /home/fcfuxnab/public_html/tools/cron.php >/dev/null 2>&1`
   (check the PHP path in cPanel » MultiPHP; `ea-php82` is usually `/opt/cpanel/ea-php82/root/usr/bin/php`).
7. **Admin.** Sign in at https://www.theridhutimes.com/admin/. In SEO settings, set the host preference to
   **www** (or leave **as is**). Do not choose **without www**: PHP would then redirect to the bare domain and
   `.htaccess` back to www, which loops.
8. **Check.** Open `http://theridhutimes.com/some-page?x=1`: it should end at
   `https://www.theridhutimes.com/some-page?x=1` after one redirect. Check the home page, an article,
   `/sitemap.xml`, `/admin/`, and that `/config/config.php`, `/storage/` and `/.git/` answer 403 or 404.

## 4. Future updates

1. Commit and push to `main` on GitHub.
2. cPanel » Git Version Control » `ridhu-cms` » **Manage** » **Pull or Deploy** » **Update from Remote**.
3. Click **Deploy HEAD Commit**.
4. Open the site and the admin. Database changes run automatically on the next request (`App\Upgrade`).

Only changed files are written. Configuration, uploads, storage and website defaults are untouched.

## 5. Backup and rollback

**Before a release** with database changes, take a full backup: Admin » Backup & Restore (database + uploads), or
cPanel » phpMyAdmin » Export plus a download of `public_html/assets/uploads/`. cPanel » Backup can also download
a full home directory backup. Deployments never change the database.

**Rolling back files**, two ways:

- **Deploy an older commit.** Revert the bad commit on GitHub (`git revert <commit>` and push), then Update from
  Remote and Deploy HEAD Commit. This is the recommended way: the server matches a known commit.
- **Restore from the deploy backup.** Each run's manifest (`~/.ridhu-deploy/manifests/<run>.txt`) lists
  `updated <path>` lines; the previous versions of exactly those files are in `~/.ridhu-deploy/backups/<run>/<path>`.
  Copy them back with File Manager, or with cPanel » Terminal:

  ```bash
  RUN=20261120-120000-12345        # the run to undo, from ~/.ridhu-deploy/manifests/
  cd ~/.ridhu-deploy/backups/$RUN && find . -type f -exec cp -p --parents {} /home/fcfuxnab/public_html/ \;
  ```

  Files that the run *added* (`added <path>` lines) are not removed by this; delete them yourself if needed.

`~/.ridhu-deploy/backups/` grows with each run that replaces files. Delete old run folders when you no longer need
them.

## 6. Troubleshooting

| Problem | What to do |
|---|---|
| **Deploy HEAD Commit is greyed out / "not deployable"** | `.cpanel.yml` must be committed at the top of the repository, and the clone must have no uncommitted changes. Never edit files in `~/repositories/ridhu-cms`. |
| **Where are the logs?** | cPanel's own log: `~/.cpanel/logs/` (`vc_*_git_deploy.log`). The script's log: `~/.ridhu-deploy/logs/deploy-<run>.log`; it ends with `Done: … added, … updated, … errors` or `DEPLOY FAILED: <reason>`. |
| **"another deployment is running"** | A previous run was interrupted. If no deployment is running, remove the empty folder `~/.ridhu-deploy/deploy.lock`. |
| **"the deployment path is not writable" / "could not write …"** | Files in `public_html` must belong to `fcfuxnab`. Fix ownership/permissions in File Manager (files 644, folders 755); never use 777. Files that could not be written are listed in the log; everything else was deployed. Run the deploy again. |
| **".htaccess could not be merged"** | The existing `.htaccess` was left unchanged. Check that the repository's `.htaccess` still contains `# BEGIN canonical host` and `# END canonical host`. |
| **Too many redirects** | Cloudflare SSL mode must not send HTTPS traffic to the origin as HTTP without `X-Forwarded-Proto` (use Full (strict)); Admin » SEO host preference must not be "without www". |
| **500 error after deploy** | Read `/home/fcfuxnab/logs/php.error.log` and `public_html/storage/logs/`. Check the PHP version in MultiPHP Manager (8.1+). |
| **Site shows the installer again / "not installed"** | `public_html/config/config.php` is missing. Restore it from your backup; deployments never create or remove it. |
| **A file is not updated** | Uploads, storage files and `config/brand.php` are never overwritten by design (see the table above). Files listed as "kept (not a regular file on the server)" are symlinks or folders on the server. |
| **`/admin/` is 404** | The deploy copies `database/admin/` to `admin/`; check the log for errors writing `admin/`. |

## 7. Testing the deploy script locally

The script can be run against any empty folder; it never touches the repository:

```bash
mkdir -p /tmp/site && RIDHU_DEPLOY_STATE=/tmp/site-state \
  bash tools/deploy/cpanel-deploy.sh /tmp/site/ www.example.com
```
