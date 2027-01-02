# Lithuanian Legal Persons Search tool and API

This project allows to do a convenient search of Lithuanian company and other
legal persons data, also providing an API for that purpose.

The application is built with [CodeIgniter 4](https://codeigniter.com) (PHP 8.2+,
Composer), stores everything in a single SQLite file and renders its pages with
Bootstrap 5 and Alpine.js.

> The previous plain-PHP implementation is kept, frozen, in
> [`legacy/`](./legacy/README.md) for reference. It is scheduled to be deleted
> and tagged `plain-php`.

## Table of Contents

- [Features](#features)
- [Requirements](#requirements)
- [Installation](#installation)
- [Configuration](#configuration)
- [Running](#running)
- [Deployment](#deployment)
- [The API](#the-api)
- [Keeping data up to date](#keeping-data-up-to-date)
- [Speeding up search](#speeding-up-search)
- [Database health and retention](#database-health-and-retention)
- [Tests](#tests)
- [Project layout](#project-layout)
- [License](#license)

## Features

- Imports legal persons data from VĮ Registrų centras (initially and, via cron,
  daily, so the data is at most one day old)
- Search by legal person code, name, address, legal form, legal status,
  registration date, etc.
- Free public API (same paths and response format as before the rewrite)
- E-mail subscriptions to the registry journal entries of a person or of a
  whole legal form

## Requirements

- PHP 8.2 or higher, with `sqlite3`, `mbstring`, `curl` and `intl` extensions
- Composer
- `exec()` and `shell_exec()` not disabled
- Linux `pdftohtml` (poppler-utils) for the registry journal, not needed for
  regular operation
- A web server whose document root is `public/` (Apache, nginx, or PHP's own
  development server)

No external database server is needed: the application uses one SQLite file.

## Installation

### Step 1. Clone the repository and install the dependencies

```bash
git clone https://github.com/dgvirtual/jar-search-api.git
cd jar-search-api
composer install
```

### Step 2. Create the environment file

```bash
cp env .env
```

Then edit `.env` (see [Configuration](#configuration)). The settings that have
to be reviewed are `app.baseURL`, `jar.adminEmail` and `jar.fromEmail`.

### Local development with Mailpit (optional shortcut)

Instead of steps 2–4 by hand there is a launcher script, `./am` (a symlink to
`app-manage.sh`). It runs the CodeIgniter app natively and starts Mailpit in
Docker so that every outgoing message — subscription confirmations and cron
reports — is captured instead of mailed, and can be read at
<http://localhost:8025>:

```bash
./am install     # composer install + .env (with the Mailpit settings) + database
./am up -d       # Mailpit (Docker) + app on :8080 + notification sender
./am status      # app, sender and Mailpit
./am logs app -f # or: logs scheduler -f, logs mailpit -f
./am down        # stop everything (down -v also drops the captured mail)
```

If the `am` symlink is missing after cloning, create it once with
`ln -s app-manage.sh am`. Mailpit is the only container (see
[`docker-compose.yml`](./docker-compose.yml)); it binds to loopback by default —
set `MAILPIT_BIND=0.0.0.0` to expose it on the LAN. Runtime files (PIDs, logs)
live in `.am/`, which is git-ignored.

Other commands: `./am doctor`, `./am init-db`, `./am spark <args>`, `./am emails`
(one notification batch), `./am cron`, `./am test`, `./am compose ps`,
`./am mailpit`. Run `./am help` for the full list.

The mail settings the launcher writes into `.env` are:

```
email.protocol = smtp
email.SMTPHost = 127.0.0.1
email.SMTPPort = 1025
email.SMTPCrypto =
email.mailType = html
```

`email.SMTPCrypto` has to stay empty: Mailpit speaks plain SMTP.

### Step 3. Point the web server at `public/`

Only the `public/` directory should be publicly accessible; the application
code, the `.env` file and `writable/` (including the database) stay outside it.

```apache
DocumentRoot /var/www/jar/public
```

Or start the development server from the project root:

```bash
php spark serve            # http://localhost:8080
php spark serve --port 5000
```

### Step 4. Initialise the database

Open the site in a browser: a database does not exist yet, so the import page
is shown. Press the button — the page starts

```bash
php spark jar:init
```

and polls its progress. The command creates the `settings` table, downloads the
open data of the registry and fills `persons`, `forms`, `statuses` and
`individual`.

An existing database of the plain-PHP version can be reused as is: put the file
at `writable/persons.db` (the default of `database.default.database`) and the
import page is skipped. To share one database between the old and the new code,
set `database.default.database` to the file name of the old one.

## Configuration

All settings live in `.env`; the defaults are in `app/Config/Jar.php` and
`app/Config/Database.php`. A commented template is the [`env`](./env) file.

| Setting | Meaning |
| --------- | --------- |
| `app.baseURL` | Full URL of the site, with a trailing slash. It has to match the host **and port** you open the site on, otherwise the asset and API URLs point elsewhere |
| `database.default.database` | SQLite file name (resolved inside `writable/`) or absolute path |
| `jar.adminEmail` | Receives cron reports and failure notices |
| `jar.fromEmail` | `From:` address of all outgoing mail |
| `jar.proxyApiKey` | Shared secret of the `getfile.php` scraping proxy |
| `jar.scrapProxies.proxy_*` | Proxies used to read the registry pages |
| `jar.subscriptionsUnlimited` | Comma separated addresses without subscription limits |
| `jar.subscriptionLimit` | Subscriptions per address |
| `jar.subscriptionEmailDailyLimit` | Separate person alerts per recipient per day |
| `jar.emailSendBatchLimit` | Messages per sender run |
| `jar.sqliteIcuExt`, `jar.sqlitePcreExt` | Optional SQLite extension binaries |

The `BASE_URL` and `PROXY_API_KEY` placeholders in proxy URLs are replaced by
the configured application URL and proxy key, like they were before.

Outgoing mail is sent through the framework mailer; set `email.*` variables to
use SMTP instead of the local mail transport.

## Running

```bash
php spark serve --port 8080   # development server, document root public/
```

The pages are:

| Path | Content |
| ------ | --------- |
| `/` | Search page |
| `/api`, `/api.php` | Public API |
| `/subscribe`, `/subscribe.php` | Subscription requests (JSON) and confirmation links |
| `/manage`, `/manage.php` | Subscription management |
| `/import` | First-run database import |
| `/import-api` | Progress endpoints used by the import page |
| `/download-individual`, `/download-individual.php` | CSV of the harvested individual enterprise names |
| `/getfile`, `/getfile.php` | Scraping proxy of the registry pages |

The historical `.php` names are kept as real routes so that published URLs do
not break: `/api.php` (the API has been published under that path for years and
third-party clients use it), `/getfile.php` (the scraper proxies of the other
hosts are configured with that URL), `/subscribe.php` and `/manage.php` (they
sit inside confirmation and management links of mails that are already in
subscribers' inboxes) and `/download-individual.php` (the published open data
URL). Everything else uses the clean path.

## Deployment

Production runs at <https://jar.lapas.info>.

| | |
| ------ | ------ |
| Server | `dg@lapas.info` (`saskaitos2.lapas.info`) |
| Directory | `/var/www/jar`, a git checkout of the `production` branch |
| Document root | `/var/www/jar/public` |
| PHP-FPM | pool `jar-lapas-info`, runs as `www-data` |
| Database | `writable/persons.db`, ignored by git and kept across deploys |
| Deploy trigger | push to `production`, or `./am deploy` |
| Deploy log | GitHub → Actions → “Deploy to Production” |

`production` is a **deploy switch**, not a branch to work on: `./am deploy`
force-pushes the branch that is checked out locally onto it, and GitHub Actions
(`.github/workflows/deploy.yml`) runs on every push to it and nothing else. A
plain `git push origin production` or the “Run workflow” button does the same.

### What a deploy does

1. GitHub Actions connects over SSH and updates the working tree:
   `git fetch` / `checkout -f production` / `reset --hard origin/production` /
   `git clean -fd`. Ignored files (`.env`, `vendor/`, `writable/`) survive.
2. It then runs `sh bin/deploy-production.sh --no-git`, which
   - installs the runtime dependencies — `composer install --no-dev
     --optimize-autoloader`,
   - creates the missing `writable/` subdirectories,
   - runs the database migrations: `php spark jar:backfill-search-columns` and
     `php spark jar:migrate-docpage-empty --apply --quiet`. Both are idempotent
     — on an up-to-date database they print one line and change nothing — so
     no migration ever has to be applied by hand after a deploy,
   - runs `php spark jar:proxies` (read-only: proves the new code can read
     `.env` and the database),
   - clears the application cache and makes `writable/` group-writable for
     PHP-FPM.
3. Finally it requests <https://jar.lapas.info/> and fails the run unless the
   answer is `200`.

### Repository secrets

The workflow reads four secrets (Settings → Secrets and variables → Actions).
The names match the parking project, so the values can be copied between the
two repositories:

| Secret | Value |
| ------ | ------ |
| `HOST` | `lapas.info` |
| `USERNAME` | `dg` |
| `PORT` | `22` |
| `SSH_PRIVATE_KEY` | private half of the `~dg/.ssh/jar_deploy_ed25519` key on the server |

After `gh auth login`, `./bin/set-github-secrets.sh` writes all four of them
from the command line (it reads the key over ssh).

The repository is public, so the checkout on the server is fetched over https
and needs no deploy key.

### Deploying by hand

```bash
./am deploy                          # locally: push and watch Actions
```

On the server the very same steps run without GitHub Actions:

```bash
ssh dg@lapas.info
cd /var/www/jar
sh bin/deploy-production.sh          # git update first, then install
sh bin/deploy-production.sh --no-git # install the current working tree only
```

### First installation on a new host

```bash
git clone -b production https://github.com/dgvirtual/jar-search-api.git /var/www/jar
cd /var/www/jar
cp env .env                          # then fill in the values
composer install --no-dev --optimize-autoloader
php spark jar:init                   # only when writable/persons.db does not exist yet
sh bin/deploy-production.sh
```

The web server must point at `public/` and the PHP-FPM pool has to be able to
write to `writable/` (see “Step 3” and “Step 4” above).

## The API

The public API answers on `/api` and, for backwards compatibility, on the
historical `/api.php` path. Both serve the same controller, so existing clients
do not have to change anything:

```bash
curl 'https://example.com/api.php?title=uab&addr=vilnius&reg_from=2021-01-21'
curl 'https://example.com/api.php?ids=110005648'
curl 'https://example.com/api.php?extra=forms'
```

Parameters (`ids`, `title`, `addr`, `form`, `status`, `reg_from`, `reg_to`,
`show_l`, `unreg_from`, `unreg_to`, `limit`, `page`, `extra`, `single`,
`debug`) and the JSON envelope are documented in the application itself, in the
"API dokumentacija" block of the search page.

## Keeping data up to date

All scheduled work is a spark command, so the whole schedule lives in code:

`php spark jar:cron` runs hourly and picks the jobs that are due. At 23:00 it
copies the harvested names into `persons` (`jar:scrape update`), refreshes
`writable/individual.csv` (`jar:scrape export` — the file behind
`/download-individual`, exported once a day right after the nightly harvest)
and mails the scraping report (`jar:scrape report sendemail`).

| Command | What it does |
| --------- | -------------- |
| `php spark jar:cron` | Hourly dispatcher: runs the jobs that are due right now |
| `php spark jar:import persons checkifnew` | Imports the daily open data file of a table |
| `php spark jar:journal` | Parses the newest registry journal and notifies subscribers |
| `php spark jar:scrape-batch` | Nightly harvest of individual enterprise names |
| `php spark jar:scrape update` | Copies harvested names into the `persons` table |
| `php spark jar:scrape export` | Writes `writable/individual.csv`, the file served by `/download-individual` |
| `php spark jar:journal-names` | Stores the individual enterprise names the registry journal published (`jar:journal` runs it as well) |
| `php spark jar:journal-index` | Builds the index of every journal the registry has published (since 2017) |
| `php spark jar:journal-backfill` | Imports the names of individual enterprises from the next batch of old journals |
| `php spark jar:journal-export` | Writes the harvested names and the processed journals to CSV files |
| `php spark jar:journal-import` | Applies a journal export from another installation |
| `php spark jar:proxies` | Lists the scraping proxies, their state and how they differ from `.env` |
| `php spark jar:proxies sync` | Copies the `jar.scrapProxies.*` of `.env` into the `settings` table (a scrape run does this by itself) |
| `php spark jar:send-emails` | Sends a batch of queued notifications |
| `php spark jar:prune` | Deletes old journal and notification rows, runs `VACUUM` |
| `php spark jar:backfill-search-columns` | One-off backfill of the folded search columns |
| `php spark jar:migrate-docpage-empty` | One-off: renames the old “Not found” statuses to `docpage empty` |

### Scraping proxies

The individual-enterprise names are read through scraping proxies, because the
registry allows only 100 requests per IP address per day. One of them is this
application itself (`/getfile.php`); the others are copies of the standalone
script [`deploy/getfile.php`](./deploy/getfile.php), which is deployed to the
other hosts by copying the single file (see
[deploy/README.md](./deploy/README.md)).

The proxy list is rebuilt from the `jar.scrapProxies.*` entries of `.env` on
**every** launch of the scraper, so `.env` is the only place where proxies are
declared. On start the scraper fills the `settings` table from that list —
adding new proxies, updating the URLs of the changed ones, dropping the ones
that are no longer configured — and re-enables every proxy. Proxies stay in
that table only to carry the "stopped" flag and the "last used" timestamp
between runs.

A scrape attempt then tries the proxies, least recently used first, until one
of them returns a page the registry actually answered with:

- a proxy that fails (broken endpoint, HTTP 500, timeout, empty or non-HTML
  answer) is logged and skipped, but stays enabled — the harvest continues with
  the next proxy and never runs out of proxies because of one bad entry;
- a proxy whose IP address reached the registry's daily limit (the registry
  says so on the page) is disabled for the rest of this run and the harvest
  moves on to the next one;
- an unexpected page (captcha wall, maintenance) is treated like a failed
  proxy: another proxy is tried, the proxy itself is left enabled.

The next launch enables every proxy again, so a proxy that hit the daily limit
in one run (or yesterday) is tried again in the next one.

`php spark jar:proxies` shows the current list, its state and whether an entry
still matches `.env` (`php spark jar:proxies sync [--prune]` is available for
inspecting or fixing the table by hand, but a scrape run rebuilds it anyway):

```bash
php spark jar:proxies                # what the scraper sees, with flags
```

The nightly batch stops when no person is left, when every proxy hit the daily
limit during the run, or after three attempts in a row in which no proxy
returned a page (the registry is down or blocking us).
`php spark jar:scrape-batch --max 10` caps the number of requests for a manual
test run.

### Which person is checked next

The queue is the `persons` rows whose legal form hides the name (`210, 211,
212, 220, 221, 222, 810, 811, 812`). The next target is the one that has waited
longest (`tikr_data` ascending) with one exception: **liquidated** persons
(`stat_kodas = 10` or a `isreg_data` date) are checked **after** the active
ones, because the registry usually has no documents for them.

An empty document page is stored as the status `docpage empty` (`Įrašų
nerasta`). That is only an **observation** — the page can be empty because the
person was liquidated long before the registry started keeping its documents,
or simply because the registry has none for it. Whether the row is checked
again depends on the person, not on the status:

- **liquidated + `docpage empty`** — the registry will never add a document, so
  the row is left out of the queue for good;
- **active + `docpage empty`** — the row stays in the queue; the registry may
  publish something later.

That rule lives in `IndividualModel::targetCondition()`, so both the queue and
the statistics follow it. `php spark jar:migrate-docpage-empty` is the one-off
rename of the rows that were stored with the older wordings (`Not found`,
`Not found (liquidated)`); `--apply` writes it, without it the command only
lists them.

The registry journal prints the real name of an individual enterprise, so a
person mentioned there does not have to be scraped at all: `jar:journal` stores
those names in `individual` (as status `Success`) right after the journal
entries are written, which takes the person out of the queue. A journal entry
that carries only the legal form name is not a name and is ignored.
`php spark jar:journal-names` runs the same harvest by hand.

### The journal archive

The registry has published one information journal per day since
**January 2017** — over 3 600 of them. Every journal names the individual
enterprises and partnerships it mentions, which is the same name the scraper
would otherwise read from the registry preview page.

`jar:journal-index` walks the registry's publication list (100 journals per
page) and stores every publication — oid, date, number — in
`journal_publications`. The first run indexes the whole archive, later runs stop
at the first page that adds nothing.

`jar:journal-backfill --limit 10` then works through the pending publications
the **newest first**, one batch per run: it downloads the PDF, converts it with
`pdftohtml` and stores the names of the persons that have none yet. The hourly
dispatcher runs both at 3:00 (`jar:cron`), so ten journals per night — with the
~37 individual enterprises a journal carries, the archive can take a large part
of the scrape queue over.

Only **names** are taken from an older journal. The rest of an entry (address,
legal status, a change) describes the day of that journal and would overwrite
newer data, so it is left alone; a name is written only where the person has no
name from any other source. A journal the daily run already stored (its entries
are in the `journal` table) is skipped, and a journal that cannot be read is
marked with the reason instead of blocking the queue.

```bash
php spark jar:journal-index                      # index / refresh the archive
php spark jar:journal-backfill --limit 10        # next ten journals, newest first
```

#### Reading the archive in bulk elsewhere

The registry is far more generous to another IP address, so the archive can be
read on the development machine and carried to production as CSV. The machine
that converts the PDFs needs `pdftohtml` (`sudo apt install poppler-utils`).

```bash
# on the development machine
php spark jar:journal-index
php spark jar:journal-backfill --limit 0         # everything pending, stops when the registry refuses
php spark jar:journal-export                     # writable/journal-export/*.csv
scp writable/journal-export/journal-*.csv dg@lapas.info:/tmp/journal-export/

# on the server
php spark jar:journal-import --dir /tmp/journal-export
```

`--limit 0` works through the whole pending queue and stops by itself when a
download fails: that journal stays pending (a blocked download is not the same
as an unreadable journal), so a later run picks it up. `jar:journal-export`
writes `journal-names.csv` (every harvested name) and `journal-journals.csv`
(the processed journals); `jar:journal-import` stores the names with the same
rule as everything else — a person that already has one is left alone — and
marks the journals as processed there too. Import the same files twice and
nothing changes.

Install the schedule with `crontab -e`, see
[crontab.example](./crontab.example):

```cron
30 * * * * php /var/www/jar/spark jar:cron            >> /var/www/jar/writable/logs/dispatcher.log 2>&1
0 22 * * * php /var/www/jar/spark jar:scrape-batch    >> /var/www/jar/writable/logs/individual-scraper.log 2>&1
*/5 * * * * php /var/www/jar/spark jar:send-emails    >> /var/www/jar/writable/logs/email-sender.log 2>&1
```

Before relying on cron, run one attempt by hand as the same Unix user:

```bash
cd /var/www/jar
php spark jar:scrape
php spark jar:scrape report
```

The first command should print `Scrape result for <code>: Success.` for a
successfully extracted name.

### Subscriber notification delivery

Legal-form subscriptions receive one digest per Registrų centras journal rather
than one e-mail per matching legal person. Individual-person subscriptions are
limited to `jar.subscriptionEmailDailyLimit` separate alerts per recipient per
day; further alerts are grouped into a digest. `jar.emailSendBatchLimit` caps
the messages sent in a single sender run.

## Speeding up search

Searches do not run a PHP `LOWER()`/`REGEXP` callback per row. The `persons`
table keeps two derived columns, filled at import time by `search_fold()` /
`search_normalize()` from `app/Helpers/search_helper.php`:

- `ja_pavadinimas_lc` — the name, lower-cased, matched with `LIKE '%word%'`;
- `adresas_norm` — the address, lower-cased with punctuation turned into
  spaces and padded with spaces, so each search token is matched as a whole
  word with `LIKE '% token %'` (searching `g` does not match `Gedimino`).

The folding covers Lithuanian letters (Ą/Č/Ę/Ė/Į/Š/Ų/Ū/Ž), so `UKMERGĖ` finds
`Ukmergės`. A database created before these columns existed is migrated with:

```bash
php spark jar:backfill-search-columns
```

### SQLite extensions

The SQLite3 ICU extension is used for the `utf8_lithuanian_ci` collation
(ordering). Without it a PHP `strcoll()` collation takes over, which makes some
queries slower but keeps them correct. The ICU binary can be put next to the
application (see `libSqliteIcu.so` in the repository) and enabled with
`jar.sqliteIcuExt`.

Enabling the SQLite3 PCRE extension (`jar.sqlitePcreExt`) is optional and only
matters for custom `REGEXP` queries.

Both are loaded by `App\Database\JarSqlite3\Connection`, the custom driver of
the application database, together with the Lithuanian `LOWER()`/`REGEXP()`
fallbacks and the read-mostly PRAGMA tuning.

## Database health and retention

`jar:prune` keeps the journal for 30 days and sent notifications for one year
(both configurable in `app/Config/Jar.php`), then runs `VACUUM`. Unsent
notifications and the core registry tables (`persons`, `forms`, `statuses`) are
never pruned. `VACUUM` temporarily needs free disk space roughly equal to the
database size.

Ad-hoc checks with the `sqlite3` command line tool:

```bash
sqlite3 -readonly writable/persons.db <<'SQL'
PRAGMA quick_check;
PRAGMA journal_mode;
PRAGMA page_count;
PRAGMA page_size;
PRAGMA freelist_count;
SELECT name, sql FROM sqlite_master
  WHERE type IN ('table', 'index') AND name NOT LIKE 'sqlite_%'
  ORDER BY type, name;
SQL
```

## Tests

```bash
vendor/bin/phpunit
```

The unit tests cover the search helpers and the legal person code validation;
the feature tests run the API against an in-memory SQLite database that uses
the application driver, so the Lithuanian collation behaves like in production.

## Project layout

```
app/Config/            framework and application configuration (Jar, Database, Routes)
app/Controllers/       Search, Api, Subscribe, Manage, Import, Download, Proxy
app/Database/JarSqlite3/  custom SQLite3 driver (extensions, collation, PRAGMAs)
app/Helpers/           search_fold() / search_normalize() / search_tokens()
app/Libraries/         API envelope, subscriptions, notifications, parser, importer, scraper
app/Models/            persons, forms, statuses, individual, journal, settings, subscriptions
app/Views/             Bootstrap 5 views (layout, search page, manage, subscribe, import)
app/Commands/          spark commands (jar:*)
public/                document root: index.php, favicon, assets/
tests/                 phpunit unit and feature tests
writable/              SQLite database, logs, cache, downloaded open data
legacy/                frozen plain-PHP implementation, kept for reference
deploy/                files copied to other hosts (the getfile.php proxy script)
app-manage.sh, am      development launcher (app + Mailpit + notification sender)
docker-compose.yml     Mailpit development service
bin/dev-scheduler.sh   runs the cron line in development
```

## Licence

The code is made available under MIT licence. See file [LICENCE.md](LICENCE.md)
for details.

The open data, which the app imports, is distributed under the
[Creative Commons Attribution 4.0](https://creativecommons.org/licenses/by/4.0/deed.lt)
licence. More info: <https://www.registrucentras.lt/atviri_duomenys/>
