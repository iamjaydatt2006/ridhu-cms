# MySQL and MariaDB compatibility

One Ridhu CMS release runs on MySQL and on MariaDB. There is no separate build, no setting to change and no source
edit when a site moves from one to the other.

## Supported servers

| Server | Status |
|---|---|
| MySQL 8.0 and newer (8.4, 9.x) | Supported, tested |
| MariaDB 10.6 and newer (10.11, 11.4, 11.8) | Supported, tested |
| MySQL 5.7, MariaDB 10.4 and 10.5 | Accepted (the schema works), not tested. The installer and Admin → Hosting & Server say so. |
| Older than that | Refused by the installer with the reason |

The server kind and version are detected from `SELECT VERSION()` (`App\DbCompat::parseVersion`; MariaDB behind a
`5.5.5-` handshake prefix is recognised). The installer shows them in step 2, and Admin → Hosting & Server shows them
afterwards. The driver is PDO `mysql` for both.

## What the schema uses, and what it avoids

The audit covered `database/install.sql`, `database/migrations/`, every `CREATE TABLE` in `src/` (91 statements), and
the SQL in `src/`, `includes/`, `database/admin/` and `api/`.

- Tables: InnoDB, `utf8mb4`, `utf8mb4_unicode_ci`, written out explicitly in every statement. No table depends on a
  server default, so MySQL 8's `utf8mb4_0900_ai_ci` and MariaDB 11.4's `utf8mb4_uca1400_ai_ci` defaults never apply.
- Types: integers, `varchar`, `text`, `longtext`, `datetime`, `timestamp`, `decimal`, `enum`. JSON is stored as text
  (`json_encode` / `json_decode` in PHP), so there is no `JSON` column type and no `JSON_*` SQL function. No generated
  columns, sequences, invisible columns, spatial types or engine-specific table options.
- Statements: prepared statements everywhere (`App\Database`, native prepares). `ON DUPLICATE KEY UPDATE col =
  VALUES(col)` (works on both; MySQL 8.0.20+ calls it deprecated but still runs it, MariaDB has no alias form),
  `INSERT IGNORE`, `GET_LOCK`, `FULLTEXT` on InnoDB, `GROUP_CONCAT`, `REGEXP` with plain ASCII patterns only.
- Migrations check `information_schema` before changing anything and never use `IF NOT EXISTS` on columns or
  indexes (MariaDB-only syntax).
- Session: every connection sets `utf8mb4` and the PHP time zone. SQL modes differ between servers (MySQL has
  `ONLY_FULL_GROUP_BY` by default, MariaDB does not); the CMS queries are valid under the stricter one.

Where the two servers differ in what they write, `App\DbCompat` converts, with a note for each change:

| Difference | Handling |
|---|---|
| `utf8mb4_0900_*` (MySQL only) or `utf8mb4_uca1400_*` (MariaDB 11.4+ only) collations | Replaced by `utf8mb4_unicode_ci` (`_bin` stays `_bin`); a collation with no safe replacement stops the import |
| MySQL 8 executable comments such as `/*!80016 DEFAULT ENCRYPTION='N' */` | Removed for MariaDB (it would run them and fail) |
| MySQL-only options (`ENGINE_ATTRIBUTE`, `SECONDARY_ENGINE`, `AUTOEXTEND_SIZE`) | Removed for MariaDB |
| MariaDB-only options (`PAGE_CHECKSUM`, `TRANSACTIONAL`, `ROW_FORMAT=PAGE`) | Removed for MySQL |
| Other storage engines (Aria, MyISAM, MEMORY) | Converted to InnoDB |
| System-versioned or period tables | Not convertible: the import stops |
| `DEFINER`, `ALGORITHM`, `SQL SECURITY` of triggers and views | Removed; the importing account owns the object |
| Foreign key rule `NO ACTION` (MySQL) and `RESTRICT` (MariaDB) | Treated as the same when comparing |
| `AUTO_INCREMENT` of an empty table (MySQL: NULL, MariaDB: 1) | Treated as the same |

This conversion is also applied by **Admin → Backup & Restore** when a backup made on one kind of server is restored on
the other.

## Session collation and mixed collations (error 1267)

Every connection the CMS opens runs `SET NAMES utf8mb4 COLLATE utf8mb4_unicode_ci` (`App\Database::COLLATION`), so
string literals and bound parameters always carry the collation of the CMS tables. Without it, a server configured
with `collation-server=utf8mb4_unicode_ci` and `skip-character-set-client-handshake` (common on shared hosting) gives
the session `collation_connection = utf8mb4_unicode_ci` while the client character set keeps `utf8mb4_general_ci`;
MariaDB then hands parameters one collation and literals the other, and comparing them fails with
“Illegal mix of collations … for operation '<>'” (error 1267). MySQL gives parameters the connection collation and is
not affected. Queries also avoid comparing a parameter with a literal in SQL.

A column compared with a parameter or a literal is always safe: the column's collation wins. A comparison between two
*columns* of different collations is not (a `JOIN` or `IN (subquery)` on text). Tables made by the CMS all use
`utf8mb4_unicode_ci`; tables created by hand or imported without their `COLLATE` clauses take the server default.
A restore or import of a Ridhu CMS backup gives the CMS tables `utf8mb4_unicode_ci` whatever the dump says (a dump
from MySQL 8 carries `utf8mb4_0900_ai_ci`, which MariaDB 11.4+ accepts as is). *Admin → Hosting & Server* lists the
tables and columns that still differ. The cron job converts them on its own, at most once an hour, when a verified
database backup of the last 24 hours exists (the undo); the result is in the SEO log. By hand:

```
php tools/db-collation.php                     # report, changes nothing
php tools/db-collation.php --fix --backup=ID   # convert them, after checking backup #ID (completed, verified, < 24 h)
```

`--fix` runs one `ALTER TABLE … CONVERT TO CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci` per listed Ridhu CMS
table (rows, indexes, unique and foreign keys and column types are kept; InnoDB applies it completely or not at all).
A table where a unique key would collide under the new collation is left unchanged and named. To undo, restore the
backup (database only). Other applications' tables are never touched.

## Moving a database between servers

`tools/db-migrate.php` (command line; for a host without SSH use Admin → Backup & Restore, which carries the same
conversions). It works between any two supported servers, in either direction, and between two of the same kind.

```
# 1. check: connects to both, lists every conversion and anything that blocks. Changes nothing.
RIDHU_DST_PASS=… php tools/db-migrate.php check --src-config=config/config.php \
    --dst-host=localhost --dst-port=3306 --dst-name=new_db --dst-user=new_user

# 2. copy: backup of the source, load into the destination, verify, report
RIDHU_DST_PASS=… php tools/db-migrate.php copy  --src-config=config/config.php --dst-… [--backup-dir=DIR]

# files instead of a live destination
php tools/db-migrate.php export --src-config=config/config.php --file=site.sql
php tools/db-migrate.php import --dst-… --file=site.sql

# compare two live databases (counts, content hashes, columns, indexes, foreign keys)
php tools/db-migrate.php compare --src-… --dst-…
```

Passwords come from `--src-config` / `--dst-config` (a Ridhu `config.php`), the environment (`RIDHU_SRC_PASS`,
`RIDHU_DST_PASS`) or `--src-pass-file` / `--dst-pass-file`. They are never printed or written to a report. `--json`
prints the report as JSON.

### Safety rules

- **The source is only read**, in one consistent snapshot (read only). Nothing is deleted from it, ever. Put the site
  in maintenance mode for the final migration; if the source changed while it was read, the report says which tables.
- **A backup is always made first**: a complete SQL dump of the source in `storage/db-migration/` (random name, folder
  denied to the web, mode 0600, SHA-256 beside it). It is read back and must be complete before anything is loaded.
- **The destination must hold none of the tables.** To replace existing ones you pass `--replace` and type the
  destination database name (`--confirm-db=NAME`). Then a validated backup of exactly those tables is made, and
  only those tables are dropped. Other tables are never touched.
- **Rollback**: if anything fails (including verification), the tables this run created are dropped, and replaced tables
  are restored from the backup. The report says whether that worked.
- Unsupported features are never skipped silently. The check lists them; the import stops on what cannot be converted.
  `--skip-triggers` is the one explicit opt-out (when the destination account may not create triggers).

### What "verified" means

The migration is reported successful only if all of these hold, table by table:

1. same set of tables;
2. same row count (counted inside the source snapshot, and again in the destination);
3. same content: an order-independent hash of every row (so a different collation cannot reorder rows and hide or fake a
   difference), covering text, binary values, NULLs, 4-byte characters and dates;
4. same columns, same indexes (name, uniqueness, columns), same foreign keys (columns, parent, ON DELETE / ON UPDATE);
5. no row points at a missing parent (checked in the destination for every foreign key);
6. same character set for every column;
7. the next auto-increment value is not lower than the source's.

Otherwise the report says `NOT SUCCESSFUL`, lists the failures, and the destination is rolled back. The exit code is 1.

## Tests

- `php tools/db-migrate-test.php --s1=… --s2=…` builds a fixture with awkward data (emoji, Devanagari, quotes,
  backslashes, NUL bytes, binary, zero dates, NULLs, 600 KB text values, an auto-increment gap, cascading foreign keys, a
  self-referencing key, a table without a primary key, a trigger) and migrates it between every ordered pair of the
  given servers. It also tests refusal over existing tables, confirmed replacement, rollback and restore after a failed
  verification, damaged and hostile dump files, wrong credentials, and that no password reaches a report.
  `--real=config.php` adds a migration of a real site database.
- CI job `database-compat` runs it on MySQL 8.0 + MariaDB 10.6 and MySQL 8.4 + MariaDB 11.4. CI job
  `installer-recovery` runs the installer on MySQL 8.0 and MariaDB 10.11.

## Limitations

- Spatial (`GEOMETRY`) columns are not migrated (the tool refuses). Ridhu CMS has none.
- Stored procedures, functions, events and views are not part of Ridhu CMS and are not migrated; the check reports them
  when the source database has any. Triggers on CMS tables are migrated (needs the TRIGGER privilege on the
  destination, and with binary logging `log_bin_trust_function_creators=1` or SUPER).
- A `JSON` column of MySQL migrated into MariaDB (or the reverse) is re-normalised by the destination, which the content
  hash reports as a difference. Ridhu CMS has no JSON columns.
- Row contents are compared by value as text; `FLOAT`/`DOUBLE` values that the two servers print differently are
  reported as differences rather than accepted.
- `lower_case_table_names` differences (Windows/macOS hosts) are not handled; Ridhu table names are all lower case.
- The tool copies a database, not users, grants or server settings. Create the database user on the new server first.
- MySQL 5.7, MariaDB 10.4 and 10.5 are accepted but not tested. MariaDB 11.8 and MySQL 9 are expected to work (the
  version policy accepts them) but are not in the automated matrix.
