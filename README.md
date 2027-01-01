# Lithuanian Legal Persons Search tool and API

This project allows to do a convenient search of Lithuanian company and other legal persons data, also providing an API for that purpose. 

On the development side, the idea was to build an app backend using only the libraries available within PHP itself (so, no composer, no frameworks, no external database server), and simple UI libraries on the frontend (Bootstrap 5 and Alpine.js 3).

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Usage](#usage)
- [Keeping data up-to-date](#keeping-data-up-to-date)
- [Speeding up search](#speeding-up-search)
- [License](#license)

## Features

- Automatically imports legal persons data from VĮ Registrų centras (initially and, if configured via cron - regularly, so the data is only up to 1 day old)
- Offers convenient search by legal person code, name, address, legal form, legal status, registration date, etc.
- Offers free API to use outside of this tool's scope 

## Requirements

- PHP 7.4 or higher, with:
- SQLite3, mbstring, curl PHP modules
- exec() and shell_exec() commands not disabled (they are on some shared hosting systems)
- Linux `pdftohtml` tool (available on Linux for install) for data scrapping from the official journal; not necessary for regular operation
- Web server (Apache or PHP's native development server; easy to adapt to other servers supporting PHP)

No Composer; no external PHP libraries; no external DB (runs on SQlite3)

Tested mostly on Linux, should work on Windows with php as well

## Installation

### Step 1: Clone the repository

```bash
git clone https://github.com/dgvirtual/jar-search-api.git
```

### Step 2: Set up site config variables

```bash
cd jar-search-api
cp env .env
```

### Step 3: Review the settings in config.php, adjust to your environment

Review and change constants (only the first two are absolutely necessary):
  * `BASE_URL` (full url of the website, like `https://example.com/jar`)
  * `SUBDIR` (leave empty if the site will run at root and not in subfolder, otherwise - value is subfolder name, like `jar`)
  * `ADMIN_EMAIL`
  * `FROM_EMAIL`

### Step 4: Upload the files to the web server

Configure the web server document root as the project's `public/` directory.
Only that directory should be publicly accessible; configuration, database data,
and internal PHP scripts remain outside it.

Alternatively, launch the local PHP development server from the project root:

```bash 
php -S localhost:5000 -t public
```

### Step 5: Open the `BASE_URL` address with your web browser

And push the start button. 

The app will download the necessary data and set up it's database. 

## Usage

Web app usage is self-explanatory and detailed in the app itself. The web app also contains documentation for the usage of the API.

To update the app regularly with the newest data some cronjobs need to be added to crontab. 

TODO: info to be added.

### Subscriber notification delivery

Legal-form subscriptions receive one digest per Registrų centras journal rather than
one email per matching legal person. The subscription form shows the current number
of active persons in the selected form. Individual-person subscriptions are limited
to `SUBSCRIPTION_EMAIL_DAILY_LIMIT` separate alerts per recipient per day; further
alerts are grouped into a digest. `EMAIL_SEND_BATCH_LIMIT` caps messages sent in a
single sender run.

Schedule `data/sendEmails.php run` regularly so messages remaining after a batch are
sent later. For example, the supplied [crontab](./crontab.example) runs it every
five minutes. Existing pending notifications are retained and grouped when sent.

## Database health and retention

Install the `sqlite3` command-line tool to run these read-only checks. Replace the
database path with the `DBFILE` configured for your installation:

```bash
sqlite3 -readonly /var/www/jar/writable/jar.db <<'SQL'
PRAGMA quick_check;
PRAGMA journal_mode;
PRAGMA page_count;
PRAGMA page_size;
PRAGMA freelist_count;
SELECT name, sql FROM sqlite_master
  WHERE type IN ('table', 'index') AND name NOT LIKE 'sqlite_%'
  ORDER BY type, name;
SELECT COUNT(*) AS journal_rows, MIN(created_at), MAX(created_at),
       SUM(length(content)) AS content_bytes
  FROM journal;
SELECT COUNT(*) AS notification_rows,
       SUM(CASE WHEN sent_at IS NULL THEN 1 ELSE 0 END) AS pending_rows,
       MIN(created_at), MAX(created_at), SUM(length(content)) AS content_bytes
  FROM notifications;
SQL
```

`page_count * page_size` estimates the database file size; `freelist_count *
page_size` is space available for reuse after deletes. Use `PRAGMA integrity_check;`
for a thorough (slower) check. Journal parsing appends each entry to `journal`,
and sent messages are retained in `notifications`; the hourly dispatcher in
[`data/cron.php`](./data/cron.php) removes journal rows older than 30 days and
sent notifications older than one year on the first of each month, then runs
`VACUUM` to reclaim space.
Unsent notifications and the core registry tables (`persons`, `forms`, and
`statuses`) are not pruned. `VACUUM` temporarily needs extra disk space roughly
equal to the database size.

## Keeping data up to date

Configure `SCRAP_PROXIES` in `.env` before the database is initialized. The
proxy endpoint must be reachable from the server and return the Registrų centras
page; the supplied `proxy_here` entry uses the public `getfile.php` endpoint. The
endpoint reads `PROXY_API_KEY` from the process environment or the project `.env`
file and does not load `config.php`.

Create the log directory and install the jobs as the Unix user that can write
to the configured database and `writable/` directory:

```bash
cd /var/www/jar
mkdir -p writable/logs
crontab -e
```

Add these lines, replacing `/var/www/jar` with the absolute project directory.
The schedule uses Vilnius local time. The 22:00 batch harvests unresolved
individual-enterprise names; at 23:30 the hourly dispatcher applies harvested
names to the main `persons` table and sends its daily report. The batch makes
one request every three seconds, for at most 200 times the configured proxy
count total, and stops sooner when no unresolved names or unstopped proxies
remain. Failed requests time out and are reported in the batch log rather than
hanging indefinitely.

```cron
CRON_TZ=Europe/Vilnius
MAILTO=""
30 * * * * /usr/bin/nice -n 19 /usr/bin/ionice -c3 /usr/bin/php /var/www/jar/data/cron.php >> /var/www/jar/writable/logs/dispatcher.log 2>&1
0 22 * * * /usr/bin/nice -n 19 /usr/bin/ionice -c3 /usr/bin/php /var/www/jar/data/scrapit-batch.php >> /var/www/jar/writable/logs/individual-scraper.log 2>&1
*/5 * * * * /usr/bin/php /var/www/jar/data/sendEmails.php run >> /var/www/jar/writable/logs/email-sender.log 2>&1
```

Before relying on cron, run one scrape attempt from the project directory as
that same Unix user, then check the report:

```bash
cd /var/www/jar
/usr/bin/php data/scrapit.php
/usr/bin/php data/scrapit.php report
```

The first command should print `Scrape result for <code>: Success.` for a
successfully extracted name; the report shows the daily and total harvest
counts. Other statuses (for example `Limit exceeded` or `Repeat`) point to a
proxy/upstream response that needs attention. Do not add a separate frequent
`scrapit.php` cron job; the batch runner handles the requests and the hourly
dispatcher performs the daily main-table update.

## Speeding up search
### How search is executed

Searches do not run a PHP `LOWER()`/`REGEXP` callback per row any more. The
`persons` table keeps two derived columns, filled at import time by
`search_fold()` / `search_normalize()` from `common/functions.php`:

- `ja_pavadinimas_lc` — the name, lower-cased, matched with `LIKE '%word%'`;
- `adresas_norm` — the address, lower-cased with punctuation turned into
  spaces and padded with spaces, so each search token is matched as a whole
  word with `LIKE '% token %'` (searching `g` does not match `Gedimino`).

This is several times faster than the old per-row callbacks and folds
Lithuanian letters (Ą/Č/Ę/Ė/Į/Š/Ų/Ū/Ž) correctly, so `UKMERGĖ` now finds
`Ukmergės` where it previously found nothing.

A database created before this change must be migrated once; the script is
idempotent and also adds the indexes used by the status/form/date filters:

```bash
php data/backfill-search-columns.php
```

Databases rebuilt by `data/importnew.php` get the columns automatically.

### SQLite extensions

The SQLite3 ICU extension is still used for the `utf8_lithuanian_ci` collation
(ordering), but it is no longer needed for search speed. It will halve the
speed of some queries if it cannot be loaded, because a PHP `strcoll()`
collation takes over.
See tutorial [Enhancing SQlite3 with ICU extension](https://dg.lapas.info/irasas/enhancing-sqlite3-with-icu-extension/) 
on how to do that on Ubuntu. If you are running this app on Linux, you can try using one of the two binaries distributed 
with this app (files libSqliteIcu_*.so, with sqlite version and Ubuntu version specified in the file name).

The ICU extension name should be put into the constant `SQLITE_ICU_EXT` in `.env` file.

Enabling the SQLite3 PCRE extension is optional and no longer required by the
built-in search; it only matters for custom `REGEXP` queries.

To enable this feature, follow these steps for a Unix system (Ubuntu example):

```bash
# install the package
sudo apt-get install qlite3-pcre
# link the plugin to the place where it is accessible to php sqlite plugin
sudo ln /usr/lib/sqlite3/pcre.so /usr/lib/sqlite3/ext
# make it readable by the web server
sudo chmod 755 pcre.so
```

The PCRE extension name should be put into the constant `SQLITE_PCRE_EXT` in `.env` file.

## Contributing

Contributions are welcome! Fork the project and so some pull requests!

A fork using MySQL would be appreciated, to help compare the performance of the two DB's.

## Licence

The code is made available under MIT licence. See file [LICENCE.md](LICENCE.md) for details.

The open data, which the app imports, is distributed under the [Creative Commons Attribution 4.0](https://creativecommons.org/licenses/by/4.0/deed.lt). More info is available here: https://www.registrucentras.lt/atviri_duomenys/

## Random notes

To fix database if index errors are reported, you can recreate all the indexes this way: 

```sql
BEGIN TRANSACTION;

DROP INDEX idx_stat_pavadinimas;
DROP INDEX idx_stat_kodas;
DROP INDEX idx_ja_pavadinimas;
DROP INDEX idx_ja_kodas;
DROP INDEX idx_form_tipas;
DROP INDEX idx_form_pavadinimas;
DROP INDEX idx_form_pav_ilgas;
DROP INDEX idx_form_kodas;
DROP INDEX idx_adresas;

CREATE INDEX idx_stat_pavadinimas ON statuses(stat_pavadinimas COLLATE utf8_lithuanian_ci);
CREATE INDEX idx_stat_kodas ON statuses(stat_kodas);
CREATE INDEX idx_ja_pavadinimas ON persons(ja_pavadinimas COLLATE utf8_lithuanian_ci);
CREATE INDEX idx_ja_kodas ON persons(ja_kodas);
CREATE INDEX idx_form_tipas ON forms(tipas);
CREATE INDEX idx_form_pavadinimas ON forms(form_pavadinimas COLLATE utf8_lithuanian_ci);
CREATE INDEX idx_form_pav_ilgas ON forms(form_pav_ilgas COLLATE utf8_lithuanian_ci);
CREATE INDEX idx_form_kodas ON forms(form_kodas);
CREATE INDEX idx_adresas ON persons(adresas COLLATE utf8_lithuanian_ci);

COMMIT;
```

