#!/bin/sh
#
# Applies a deployment to the production copy of the app.
#
# Run on the server, from any directory:
#
#   sh /var/www/jar/bin/deploy-production.sh            # git update + install
#   sh /var/www/jar/bin/deploy-production.sh --no-git   # install only
#
# GitHub Actions does the git part itself and then calls this script with
# --no-git. The initial installation runs the same script by hand.
#
# POSIX sh on purpose: appleboy/ssh-action runs the remote command with /bin/sh.

set -eu

APP_DIR="${APP_DIR:-/var/www/jar}"
BRANCH="${BRANCH:-production}"

SKIP_GIT=0

for arg in "$@"; do
    case "$arg" in
        --no-git) SKIP_GIT=1 ;;
        *)
            echo "Unknown option: $arg" >&2
            echo "Usage: $0 [--no-git]" >&2
            exit 1
            ;;
    esac
done

say() {
    printf '\n>>> %s\n' "$*"
}

cd "$APP_DIR"

if [ "$SKIP_GIT" -eq 0 ]; then
    say "Updating the working tree from origin/$BRANCH"
    git config --global --add safe.directory "$APP_DIR" 2>/dev/null || true
    # The repository is public: the checkout is fetched over https, so the
    # deploy account needs no SSH key for git.
    git fetch --prune origin "$BRANCH"
    git checkout -f "$BRANCH" 2>/dev/null || git checkout -B "$BRANCH" --track "origin/$BRANCH"
    git reset --hard "origin/$BRANCH"
    # Only untracked, non-ignored files are removed: .env, vendor/ and
    # writable/ (the SQLite database) are ignored by git and survive.
    git clean -fd
fi

say "Deploying $(git rev-parse --short HEAD) - $(git log -1 --pretty=%s)"

say "Installing composer dependencies (--no-dev)"
composer install --no-dev --optimize-autoloader --no-interaction --no-progress --prefer-dist

# A fresh clone has none of these (git only tracks the index.html placeholders),
# and the framework expects them to exist and to be writable.
say "Preparing writable/"
mkdir -p writable/cache writable/logs writable/session writable/uploads writable/debugbar

# Database upgrades, run on every deploy so that no migration has to be applied
# by hand: both commands are idempotent and do nothing on an up-to-date
# database. jar:backfill-search-columns adds and fills the folded search
# columns, jar:migrate-docpage-empty settles the status wording of the rows
# where the registry document page is empty.
say "Running the database migrations"
php spark jar:backfill-search-columns
php spark jar:migrate-docpage-empty --apply --quiet

# The database of an existing installation is upgraded by the application
# itself (the schema is created by `php spark jar:init` on a fresh host only),
# so the deploy just proves that the new code can read it.
say "Checking the database and the scraping proxies"
php spark jar:proxies

say "Clearing application caches"
php spark cache:clear || true

# PHP-FPM runs as www-data and must be able to write sessions, cache, logs and
# writable/persons.db. Files owned by somebody else cannot be chmod-ed, hence
# the -user filter.
find writable -user "$(id -un)" -exec chmod g+rw {} + 2>/dev/null || true
find writable -user "$(id -un)" -type d -exec chmod g+rwx {} + 2>/dev/null || true

# A database file copied in from another machine (or created by root) is often
# mode 0640: PHP-FPM can read it but every write fails with SQLite's "attempt to
# write a readonly database", which surfaces as a 500 on the next search.
if [ -e writable/persons.db ]; then
    db_mode="$(stat -c '%a' writable/persons.db)"

    if [ "$((0${db_mode} & 020))" -eq 0 ]; then
        printf '\n!!! writable/persons.db is not group-writable (mode %s).\n' "$db_mode" >&2
        printf '    PHP-FPM (www-data) cannot write it: SQLite will answer "attempt to write a readonly database".\n' >&2
        printf '    Fix with: chmod g+rw writable/persons.db\n\n' >&2
    fi
fi

say "Deploy finished: $(git rev-parse --short HEAD)"
