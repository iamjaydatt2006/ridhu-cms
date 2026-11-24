# Contributing to Ridhu CMS

Thanks for helping. This project is plain PHP 8.1+, MySQL and vanilla JavaScript, so a PHP install and a database are all you need.

## Getting set up

1. Fork and clone the repository.
2. Create a database, import `database/install.sql`, and copy `config/config.sample.php` to `config/config.local.php` with your local credentials and `'debug' => true`.
3. Link the admin panel: `ln -s database/admin admin`.
4. Run `php -S 127.0.0.1:8099 router.php`.

## Making a change

- Branch from `main` (`git switch -c fix/short-description`).
- Follow the existing style: `declare(strict_types=1)`, 4-space indentation in PHP, 2 spaces in CSS and JS (see `.editorconfig`).
- **Output:** escape every value with `e()`.
- **Database:** use `App\Database` with bound parameters; never concatenate input into SQL.
- **Forms:** every state-changing form or request needs `csrf_field()` / `csrf_check()`.
- **Schema changes:** add a migration `database/migrations/YYYYMMDDNNNN_short_name.php` (additive and safe to run twice; see [docs/UPDATES.md](docs/UPDATES.md#database-migrations)), not SQL you run by hand. The flag-guarded steps in `src/Upgrade.php` are the baseline up to 1.2.
- **Styles:**
  - Public site: `assets/css/site.css`, using the tokens in §1 of that file.
  - Admin panel: `database/admin/admin.css`.
  - Keep the plain style: no shadows, gradients or decorative radii.
- **Icons:**
  - Public site: `icon('name')` from `includes/helpers.php`.
  - Admin panel: Font Awesome classes (`fa-solid fa-…`).
  - Don't use emoji as icons.
- Check the affected pages at phone (≈390px) and desktop widths.

## Before opening a pull request

```bash
git ls-files -z '*.php' | xargs -0 -n1 php -l > /dev/null && echo "PHP OK"
git ls-files '*.js' ':!assets/vendor/**' | xargs -n1 node --check && echo "JS OK"
# static analysis, as CI runs it (PHPStan 2.3.7, a single PHAR: https://github.com/phpstan/phpstan/releases/tag/2.3.7)
php -d memory_limit=2G phpstan.phar analyse -c phpstan.neon.dist
```

CI also runs the end-to-end suites in `tools/` and `tools/a11y/` (each file says how to run it, always against a
disposable copy of the site and database), a secret scan, `composer audit`, and a fresh install and an upgrade from the
release package.

- Never commit `config/config.php`, `config/config.local.php`, database dumps, `.env` files, keys or personal data. CI fails if any of these are tracked.
- Add a line to `CHANGELOG.md` under **Unreleased** for user-visible changes.
- Fill in the pull request template.

## Reporting bugs

Use the issue templates. Leave credentials and server paths out of public issues. Security problems go through [SECURITY.md](SECURITY.md).
