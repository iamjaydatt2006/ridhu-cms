## What does this change?

<!-- One or two sentences. Link the issue if there is one: Fixes #123 -->

## How was it tested?

- [ ] Ran it locally (`php -S 127.0.0.1:8099 router.php`) and checked the affected pages
- [ ] Checked phone (≈390px) and desktop widths for layout changes
- [ ] CI passes (every job: syntax, security scans, the end-to-end suites, layout, package, Apache, upgrade)

## Checklist

- [ ] No credentials, `config/config.php`, database dumps or personal data are included
- [ ] Database changes are a migration in `database/migrations/` (additive, safe to run twice; no manual SQL needed on existing sites)
- [ ] User input is escaped with `e()` on output and passed to SQL as bound parameters
- [ ] `CHANGELOG.md` updated if the change is user-visible
