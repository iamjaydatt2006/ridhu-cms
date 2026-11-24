# Security policy

## Supported versions

| Version | Security fixes |
| --- | --- |
| 1.4.x (latest release) | yes |
| 1.3.x | no — update from *Admin → System → Updates* |
| 1.2.x and older | no — replace the files with the latest release once; then *Admin → System → Updates* |

Fixes are made on `main` and published as a new release.

## Reporting a vulnerability

Please **do not** open a public issue for security problems.

Report it privately through GitHub's [private vulnerability reporting](https://github.com/iamjaydatt2006/ridhu-cms/security/advisories/new). Include:

- what is affected (page, endpoint or file) and the impact;
- steps or a request that reproduces it;
- the PHP / database / server versions, if relevant.

You will get a reply within 7 days. Please allow time for a fix before disclosing the issue publicly.

## Operator checklist

If you run Ridhu CMS:

- Keep `config/config.php` out of version control and set `app.debug` to `false` in production.
- Delete `install.php` and `database/install.sql` after installation.
- Serve the site over HTTPS only.
- Make sure `src/`, `includes/`, `database/`, `config/` and `storage/` are not reachable from the web. The bundled `.htaccess` blocks them; Nginx needs the rules in `INSTALL.md`.
- Use strong, unique passwords for admin accounts and the database user, and give the database user access to the CMS database only.
- If credentials or a database dump were ever exposed (for example committed to a repository), change the passwords. Deleting the file afterwards does not remove it from Git history or from copies others have made.
