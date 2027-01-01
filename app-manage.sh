#!/usr/bin/env bash
set -euo pipefail

# Lithuanian legal persons search — development launcher.
#
# The CodeIgniter app runs natively with `php spark serve`; Mailpit is the only
# Docker container (it catches every outgoing message: subscription
# confirmations and the cron reports). `./am up` also starts the notification
# sender as a managed background process, because production runs it from cron.
# Runtime files (PIDs, logs) live in .am/ and are ignored.

PROJECT_ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
cd "$PROJECT_ROOT"

PHP_BIN="${PHP_BIN:-php}"
APP_HOST="${APP_HOST:-0.0.0.0}"
APP_PORT="${APP_PORT:-8080}"
APP_URL="${APP_URL:-http://localhost:${APP_PORT}}"
MAILPIT_UI_PORT="${MAILPIT_UI_PORT:-8025}"
MAILPIT_SMTP_PORT="${MAILPIT_SMTP_PORT:-1025}"
MAILPIT_UI_URL="${MAILPIT_UI_URL:-http://localhost:${MAILPIT_UI_PORT}}"
RUN_DIR="${RUN_DIR:-.am}"
PID_FILE="${RUN_DIR}/app.pid"
APP_LOG="${RUN_DIR}/app.log"
SCHEDULER_PID_FILE="${RUN_DIR}/scheduler.pid"
SCHEDULER_LOG="${RUN_DIR}/scheduler.log"
DATABASE_FILE="${DATABASE_FILE:-writable/persons.db}"

export MAILPIT_UI_PORT MAILPIT_SMTP_PORT

usage() {
    cat <<EOF
Usage: ./am <command> [args...]

Development launcher (native PHP app + Mailpit in Docker + notification sender).

Starting the environment also starts the background service that production
runs from cron:

  scheduler  ./bin/dev-scheduler.sh — sends the queued subscriber notifications

Lifecycle:
  up [-d]               Start Mailpit, the app and the notification sender in
                        the background
  down [OPTIONS]        Stop everything and remove the Mailpit container
                        (-v also removes the Mailpit message database)
  restart               Restart the app and the background service
  status                Show app, service and Mailpit status
  logs [app|scheduler|mailpit] [-f]
                        Show one log (default: app) or follow it
  pull                  Pull the latest Mailpit image
  compose <args...>     Run docker compose directly (Mailpit)

Development:
  install               composer install, create .env, create the database
  init-db               Create the SQLite database and import the open data
  spark <args...>       Run a Spark command natively (e.g. ./am spark jar:import forms)
  emails                Send one batch of queued notifications and exit
  cron                  Run the hourly cron dispatcher once
  composer <args...>    Run Composer natively
  php <args...>         Run a raw PHP command natively
  test                  Run PHPUnit
  doctor                Check requirements, .env, database and ports

Deployment:
  deploy                Force-push the current branch to 'production' and
                        trigger the GitHub Actions deploy to
                        https://jar.lapas.info

URLs:
  app     ${APP_URL}
  mailpit ${MAILPIT_UI_URL}  (SMTP 127.0.0.1:${MAILPIT_SMTP_PORT})

Environment overrides: PHP_BIN, APP_HOST, APP_PORT, APP_URL,
MAILPIT_UI_PORT, MAILPIT_SMTP_PORT, MAILPIT_BIND, RUN_DIR, DATABASE_FILE.
EOF
}

die() {
    echo "Error: $*" >&2
    exit 1
}

has_docker() {
    command -v docker >/dev/null 2>&1
}

compose() {
    has_docker || die "Docker is required for Mailpit. Install/start Docker first."

    if docker compose version >/dev/null 2>&1; then
        docker compose "$@"
    elif command -v docker-compose >/dev/null 2>&1; then
        docker-compose "$@"
    else
        die "Docker Compose is required for Mailpit. Install the Compose plugin or docker-compose."
    fi
}

port_open() {
    (exec 3<>"/dev/tcp/127.0.0.1/$1") >/dev/null 2>&1
}

wait_for_url() {
    local url="$1"
    local attempts="${2:-40}"
    local i

    for ((i = 0; i < attempts; i++)); do
        if curl -fsS --max-time 1 "$url" >/dev/null 2>&1; then
            return 0
        fi
        sleep 0.25
    done

    return 1
}

# Settings that point the application at the Mailpit container. The SMTP crypto
# has to be empty: Mailpit speaks plain SMTP.
mailpit_env_block() {
    cat <<'EOF'

#--------------------------------------------------------------------
# LOCAL DEVELOPMENT (created by ./am install)
#--------------------------------------------------------------------
CI_ENVIRONMENT = development
email.protocol = smtp
email.SMTPHost = 127.0.0.1
email.SMTPPort = 1025
email.SMTPUser =
email.SMTPPass =
email.SMTPCrypto =
email.mailType = html
EOF
}

ensure_env() {
    if [ ! -f .env ]; then
        cp env .env
        printf 'app.baseURL = %s/\n' "$APP_URL" >>.env
        mailpit_env_block >>.env
        echo "Created .env from env (development + Mailpit settings)."

        return 0
    fi

    # An .env from an older checkout may not know about Mailpit yet.
    if ! grep -q '^email\.SMTPHost' .env; then
        mailpit_env_block >>.env
        echo "Added the Mailpit mail settings to .env."
    fi

    if ! grep -q '^app\.baseURL' .env; then
        printf 'app.baseURL = %s/\n' "$APP_URL" >>.env
        echo "Set app.baseURL in .env to $APP_URL/."
    fi
}

app_pid() {
    [ -f "$PID_FILE" ] || return 1

    local pid
    local cmd
    pid="$(cat "$PID_FILE" 2>/dev/null || true)"

    [ -n "$pid" ] || return 1
    kill -0 "$pid" 2>/dev/null || return 1

    # Guard against a stale PID file after a reboot: only manage processes
    # that actually look like the CodeIgniter development server.
    cmd="$(ps -p "$pid" -o command= 2>/dev/null || true)"
    case "$cmd" in
        *"spark serve"*|*"php -S"*) ;;
        *) return 1 ;;
    esac

    printf '%s\n' "$pid"
}

file_pid() {
    local pid_file="$1"
    local pid

    [ -f "$pid_file" ] || return 1

    pid="$(cat "$pid_file" 2>/dev/null || true)"
    [ -n "$pid" ] || return 1
    kill -0 "$pid" 2>/dev/null || return 1

    printf '%s\n' "$pid"
}

scheduler_pid() {
    local pid
    local cmd

    pid="$(file_pid "$SCHEDULER_PID_FILE")" || return 1
    cmd="$(ps -p "$pid" -o command= 2>/dev/null || true)"

    case "$cmd" in
        *dev-scheduler*) ;;
        *) return 1 ;;
    esac

    printf '%s\n' "$pid"
}

start_app() {
    local pid

    if pid="$(app_pid)"; then
        echo "App already running (pid $pid) at $APP_URL"
        return 0
    fi

    rm -f "$PID_FILE"
    ensure_env
    command -v curl >/dev/null 2>&1 || die "curl is required for the readiness check."
    [ -f vendor/autoload.php ] || die "Dependencies are not installed. Run ./am install first."

    if [ ! -f "$DATABASE_FILE" ]; then
        echo "Warning: $DATABASE_FILE not found. Run ./am init-db first." >&2
    fi

    if port_open "$APP_PORT"; then
        die "Port $APP_PORT is already in use. Stop the other process or set APP_PORT."
    fi

    mkdir -p "$RUN_DIR"
    echo "Starting app on $APP_URL ..."
    printf '\n--- %s ---\n' "$(date '+%Y-%m-%d %H:%M:%S')" >>"$APP_LOG"

    if command -v setsid >/dev/null 2>&1; then
        setsid "$PHP_BIN" spark serve --host "$APP_HOST" --port "$APP_PORT" >>"$APP_LOG" 2>&1 &
    else
        "$PHP_BIN" spark serve --host "$APP_HOST" --port "$APP_PORT" >>"$APP_LOG" 2>&1 &
    fi
    pid=$!
    echo "$pid" >"$PID_FILE"

    if ! wait_for_url "$APP_URL/"; then
        echo "App did not become ready. Last log lines:" >&2
        tail -n 40 "$APP_LOG" >&2 || true
        stop_app >/dev/null 2>&1 || true
        return 1
    fi

    echo "App ready (pid $pid)."
}

stop_app() {
    local pid
    local i

    if ! pid="$(app_pid)"; then
        rm -f "$PID_FILE"
        echo "App is not running."
        return 0
    fi

    echo "Stopping app (pid $pid) ..."

    if command -v pkill >/dev/null 2>&1; then
        pkill -TERM -P "$pid" 2>/dev/null || true
    fi
    kill -TERM -- "-$pid" 2>/dev/null || kill -TERM "$pid" 2>/dev/null || true

    for ((i = 0; i < 20; i++)); do
        kill -0 "$pid" 2>/dev/null || break
        sleep 0.25
    done

    if kill -0 "$pid" 2>/dev/null; then
        kill -KILL -- "-$pid" 2>/dev/null || kill -KILL "$pid" 2>/dev/null || true
    fi

    rm -f "$PID_FILE"
    echo "App stopped."
}

# ---------------------------------------------------------------------------
# Background service (notification sender)
# ---------------------------------------------------------------------------

start_scheduler() {
    local pid

    if pid="$(scheduler_pid)"; then
        echo "scheduler already running (pid $pid)."
        return 0
    fi

    rm -f "$SCHEDULER_PID_FILE"
    mkdir -p "$RUN_DIR"
    printf '\n--- %s ---\n' "$(date '+%Y-%m-%d %H:%M:%S')" >>"$SCHEDULER_LOG"

    # nohup keeps the service alive after the terminal closes; no supervisor is
    # needed in development.
    nohup ./bin/dev-scheduler.sh >>"$SCHEDULER_LOG" 2>&1 &
    pid=$!
    echo "$pid" >"$SCHEDULER_PID_FILE"
    echo "scheduler started (pid $pid)."
}

stop_scheduler() {
    local pid
    local i

    if ! pid="$(scheduler_pid)"; then
        rm -f "$SCHEDULER_PID_FILE"
        echo "scheduler is not running."
        return 0
    fi

    echo "Stopping scheduler (pid $pid) ..."

    if command -v pkill >/dev/null 2>&1; then
        pkill -TERM -P "$pid" 2>/dev/null || true
    fi
    kill -TERM "$pid" 2>/dev/null || true

    for ((i = 0; i < 20; i++)); do
        kill -0 "$pid" 2>/dev/null || break
        sleep 0.25
    done

    if kill -0 "$pid" 2>/dev/null; then
        kill -KILL "$pid" 2>/dev/null || true
    fi

    rm -f "$SCHEDULER_PID_FILE"
    echo "scheduler stopped."
}

# ---------------------------------------------------------------------------
# Mailpit
# ---------------------------------------------------------------------------

mailpit_up() {
    echo "Starting Mailpit ..."
    compose up -d mailpit

    if ! wait_for_url "$MAILPIT_UI_URL/"; then
        echo "Warning: Mailpit UI is not responding yet. Check ./am logs mailpit" >&2
    fi
}

open_url() {
    local url="$1"

    if command -v xdg-open >/dev/null 2>&1; then
        xdg-open "$url" >/dev/null 2>&1 &
    elif command -v open >/dev/null 2>&1; then
        open "$url" >/dev/null 2>&1 &
    else
        echo "Open $url"
    fi
}

print_urls() {
    echo
    echo "  App:       $APP_URL"
    echo "  Mailpit:   $MAILPIT_UI_URL  (SMTP 127.0.0.1:$MAILPIT_SMTP_PORT)"
    echo "  Scheduler: running (./am logs scheduler)"
}

status() {
    local pid

    if pid="$(app_pid)"; then
        echo "App:       running (pid $pid) at $APP_URL"
    else
        echo "App:       stopped"
    fi

    if pid="$(scheduler_pid)"; then
        echo "Scheduler: running (pid $pid)"
    else
        echo "Scheduler: stopped"
    fi

    echo "Mailpit:   $MAILPIT_UI_URL  (SMTP 127.0.0.1:$MAILPIT_SMTP_PORT)"

    if has_docker; then
        compose ps mailpit || true
    else
        echo "Mailpit:   Docker not available"
    fi
}

logs() {
    local target="app"
    local follow=""

    if [ "${1:-}" = "-f" ]; then
        follow="-f"
    else
        target="${1:-app}"
        [ "$#" -gt 0 ] && shift || true
        [ "${1:-}" = "-f" ] && follow="-f"
    fi

    case "$target" in
        app)
            [ -f "$APP_LOG" ] || die "No app log yet at $APP_LOG."
            tail $follow -n 200 "$APP_LOG"
            ;;
        scheduler|cron)
            [ -f "$SCHEDULER_LOG" ] || die "No scheduler log yet at $SCHEDULER_LOG. Start it with ./am up."
            tail $follow -n 200 "$SCHEDULER_LOG"
            ;;
        mailpit|mail)
            compose logs $follow mailpit
            ;;
        *)
            die "Unknown log target '$target' (use app, scheduler or mailpit)."
            ;;
    esac
}

# ---------------------------------------------------------------------------
# Development helpers
# ---------------------------------------------------------------------------

install_deps() {
    command -v composer >/dev/null 2>&1 || die "Composer is not installed."
    ensure_env
    composer install

    if [ ! -f "$DATABASE_FILE" ]; then
        echo
        echo "The database is missing. Creating it and importing the registry open data ..."
        echo "(this downloads the open data files, so it needs network access)"

        if ! "$PHP_BIN" spark jar:init; then
            echo "Warning: the import did not finish. Run ./am init-db to retry." >&2
        fi
    fi

    echo
    echo "Dependencies are ready. Run ./am up -d to start the app."
}

doctor() {
    local failures=0
    local cmd
    local ext

    echo "Legal persons search development environment"

    if command -v "$PHP_BIN" >/dev/null 2>&1; then
        echo "PHP: $("$PHP_BIN" -v | head -n 1)"
    else
        echo "PHP: not found ($PHP_BIN)"
        failures=$((failures + 1))
    fi

    for ext in intl mbstring sqlite3 curl; do
        if "$PHP_BIN" -m 2>/dev/null | grep -qi "^${ext}$"; then
            echo "  [ok] ext-${ext}"
        else
            echo "  [missing] ext-${ext}"
            failures=$((failures + 1))
        fi
    done

    for cmd in composer curl; do
        if command -v "$cmd" >/dev/null 2>&1; then
            echo "  [ok] $cmd"
        else
            echo "  [missing] $cmd"
            failures=$((failures + 1))
        fi
    done

    if has_docker && (docker compose version >/dev/null 2>&1 || command -v docker-compose >/dev/null 2>&1); then
        echo "  [ok] docker compose"
    else
        echo "  [missing] docker compose"
        failures=$((failures + 1))
    fi

    [ -f .env ] && echo "  [ok] .env" || echo "  [warn] .env missing (./am up creates one)"

    if [ -f .env ] && grep -q '^email\.SMTPHost' .env; then
        echo "  [ok] .env points at Mailpit"
    else
        echo "  [warn] .env has no Mailpit mail settings (./am up adds them)"
    fi

    [ -f "$DATABASE_FILE" ] && echo "  [ok] $DATABASE_FILE" || echo "  [warn] database missing (run ./am init-db)"

    if port_open "$APP_PORT"; then
        echo "  [in use] port $APP_PORT (app may already be running)"
    else
        echo "  [ok] port $APP_PORT free"
    fi

    if port_open "$MAILPIT_UI_PORT"; then
        echo "  [in use] port $MAILPIT_UI_PORT (Mailpit may already be running)"
    else
        echo "  [ok] port $MAILPIT_UI_PORT free"
    fi

    if [ "$failures" -eq 0 ]; then
        echo "Everything looks ready."
    else
        echo "$failures requirement(s) missing."
        return 1
    fi
}

# ---------------------------------------------------------------------------
# Deployment
# ---------------------------------------------------------------------------

# Production is deployed by GitHub Actions (see .github/workflows/deploy.yml):
# the workflow watches the 'production' branch, so "deploying" locally means
# pointing that branch at the current commit and letting the push trigger the
# run. The same procedure as in the parking project.
deploy_to_production() {
    local branch
    local unpushed
    local confirm

    branch="$(git rev-parse --abbrev-ref HEAD)"

    if [ "$branch" = "production" ]; then
        die "'production' is a deploy switch, not a branch to work on. Run the deploy from a real branch."
    fi

    if ! git diff --quiet || ! git diff --cached --quiet; then
        echo "Warning: uncommitted changes will NOT be part of the deploy:" >&2
        git status --short >&2

        if [ ! -t 0 ]; then
            die "Refusing to continue without confirmation (no terminal attached)."
        fi

        read -r -p "Continue anyway? [y/N] " confirm

        case "$confirm" in
            y|Y) ;;
            *) die "Aborted." ;;
        esac
    fi

    git fetch origin

    if git rev-parse --abbrev-ref '@{upstream}' >/dev/null 2>&1; then
        unpushed="$(git rev-list --count '@{upstream}..HEAD')"

        if [ "$unpushed" -gt 0 ]; then
            echo "Warning: $unpushed commit(s) on '$branch' are not pushed to origin yet:" >&2
            git log --oneline '@{upstream}..HEAD' >&2

            if [ ! -t 0 ]; then
                die "Refusing to continue without confirmation (no terminal attached)."
            fi

            read -r -p "Deploy them anyway? [y/N] " confirm

            case "$confirm" in
                y|Y) ;;
                *) die "Aborted." ;;
            esac
        fi
    fi

    echo "Pointing 'production' at '$branch' ($(git rev-parse --short HEAD)) ..."
    git branch -f production HEAD
    git push origin production --force

    echo
    echo "Pushed to 'production'. GitHub Actions is deploying to https://jar.lapas.info"
    echo "Progress: $(git remote get-url origin | sed -e 's#^git@github.com:#https://github.com/#; s#^https://github.com/##; s#\.git$##')/actions"
}

COMMAND="${1:-help}"
[ "$#" -gt 0 ] && shift || true

case "$COMMAND" in
    up)
        for arg in "$@"; do
            case "$arg" in
                -d|--detach) ;;
                *)
                    die "Unknown option for up: $arg (the native app always runs in the background)."
                    ;;
            esac
        done

        ensure_env
        [ -f vendor/autoload.php ] || die "Dependencies are not installed. Run ./am install first."
        mailpit_up
        start_app
        start_scheduler
        print_urls
        ;;
    down)
        stop_scheduler
        stop_app
        if has_docker; then
            compose down "$@" || echo "Warning: could not stop Mailpit." >&2
        else
            echo "Docker is not available; skipped Mailpit."
        fi
        ;;
    restart)
        stop_scheduler
        stop_app
        if has_docker; then
            mailpit_up
        else
            echo "Docker is not available; skipped Mailpit."
        fi
        start_app
        start_scheduler
        print_urls
        ;;
    status|ps)
        status
        ;;
    logs|log)
        logs "$@"
        ;;
    pull)
        compose pull mailpit
        ;;
    compose)
        compose "$@"
        ;;
    mailpit|mail)
        echo "Mailpit UI: $MAILPIT_UI_URL"
        echo "SMTP:       127.0.0.1:$MAILPIT_SMTP_PORT"
        open_url "$MAILPIT_UI_URL"
        ;;
    open|app)
        open_url "$APP_URL"
        ;;
    install)
        install_deps
        ;;
    init-db)
        "$PHP_BIN" spark jar:init "$@"
        ;;
    spark)
        "$PHP_BIN" spark "$@"
        ;;
    emails)
        "$PHP_BIN" spark jar:send-emails "$@"
        ;;
    cron)
        "$PHP_BIN" spark jar:cron "$@"
        ;;
    composer)
        command composer "$@"
        ;;
    php)
        "$PHP_BIN" "$@"
        ;;
    test)
        vendor/bin/phpunit "$@"
        ;;
    doctor)
        doctor
        ;;
    deploy)
        deploy_to_production
        ;;
    help|-h|--help)
        usage
        ;;
    *)
        echo "Unknown command: $COMMAND" >&2
        usage
        exit 1
        ;;
esac
