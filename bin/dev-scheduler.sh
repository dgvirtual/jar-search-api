#!/usr/bin/env bash
# bin/dev-scheduler.sh — runs the production cron line in development.
#
# Production executes this from crontab (see crontab.example):
#
#   */5 * * * * php spark jar:send-emails
#   30  * * * * php spark jar:cron
#
# Development has no cron, so "./am up" runs this script as a managed background
# process. By default it only sends the queued subscriber notifications: that is
# the job that makes subscriptions work locally, and it is cheap. The hourly
# dispatcher (jar:cron) also starts the nightly open data import and the journal
# scraping, which is rarely what you want while developing, so add it explicitly
# when needed:
#
#   SCHEDULE_COMMANDS="jar:send-emails jar:cron" ./am up
#   # or in .env:  schedule.commands = jar:send-emails jar:cron
#
# The interval is configurable: SCHEDULE_INTERVAL (seconds), default 60.

set -uo pipefail

REPO_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
cd "$REPO_ROOT"

PHP_BIN="${PHP_BIN:-php}"
INTERVAL="${SCHEDULE_INTERVAL:-60}"
COMMANDS="${SCHEDULE_COMMANDS:-jar:send-emails}"

read_env() {
    local key="$1"

    [ -f "$REPO_ROOT/.env" ] || return 0
    grep -E "^${key}[[:space:]]*=" "$REPO_ROOT/.env" | head -1 | cut -d= -f2- | tr -d '[:space:]' || true
}

ENV_INTERVAL="$(read_env 'schedule\.interval')"
[ -n "$ENV_INTERVAL" ] && INTERVAL="$ENV_INTERVAL"

ENV_COMMANDS="$(read_env 'schedule\.commands')"
if [ -n "$ENV_COMMANDS" ]; then
    COMMANDS="$ENV_COMMANDS"
fi

trap 'exit 0' TERM INT

while :; do
    echo "--- $(date '+%Y-%m-%d %H:%M:%S') ---"

    # shellcheck disable=SC2086 # the command list is intentionally split
    for command in $COMMANDS; do
        if ! "$PHP_BIN" spark "$command"; then
            echo "Command failed: $command"
        fi
    done

    sleep "$INTERVAL" &
    wait $!
done
