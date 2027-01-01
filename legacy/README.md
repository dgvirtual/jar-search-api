# Legacy plain-PHP application (frozen)

This directory holds the original plain-PHP implementation of the legal persons
search application. It is kept **for reference only** and is no longer the code
that runs the site or the API.

The application has been rewritten as a CodeIgniter 4 project which lives in the
repository root (`app/`, `public/`, `writable/`).

## What is here

| Path | Was |
| ------ | ----- |
| `config.php` | global settings, constants, session bootstrap |
| `back/api-functions.php` | API response helper, request validation, scraping helper |
| `common/classes.php` | `mySQlite3` database wrapper, CSV importer |
| `common/functions.php` | misc helpers, search folding, subscription helpers |
| `common/notification-functions.php` | notification digests and email batch sender |
| `data/` | CLI scripts: DB init, CSV import, cron dispatcher, journal scraping, pruning |
| `front/` | API/data documentation partials and the Alpine.js application script |
| `public/` | web entry points (document root of the old app) |
| `redirect/` | redirect stubs used when the app moved to its own sub-domain |
| `tests/` | standalone test scripts |
| `views/` | HTML header/footer partials |
| `env`, `crontab.example` | configuration and cron templates |

## Running it

The legacy code resolves every path relative to this directory, so it can still
be started with:

```bash
php -S localhost:5000 -t legacy/public
```

with a copy of `env` as `legacy/.env`. The database is **not** duplicated here:
the shared SQLite file lives in `writable/persons.db` at the repository root and
is used by both the legacy code (when pointed at it with `DBFILE`) and the
CodeIgniter application.

## Status

* Functionality is frozen — bug fixes and new features go to the CodeIgniter 4
  code base only.
* The whole legacy tree is scheduled to be deleted and tagged as `plain-php`
  once the rewrite has proven stable in production.
