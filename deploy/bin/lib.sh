# shellcheck shell=bash
#
# Shared by the scripts in bin/. Sourced, never run.
#
# The deploy directory (/srv/vendra on servers) holds:
#   compose.yaml, Caddyfile, .env      the stack and its configuration
#   state/release.env                  which image tag each part runs
#   state/caddy/upstream               which colour Caddy sends traffic to
#   state/releases.log                 one line per deploy, rollback, drill

set -Eeuo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
STATE="$ROOT/state"
RELEASE_ENV="$STATE/release.env"
LOG="$STATE/releases.log"

mkdir -p "$STATE/caddy/sites"
touch "$RELEASE_ENV" "$LOG"

log() {
    printf '%s %s\n' "$(date -u +%H:%M:%S)" "$*" >&2
}

die() {
    log "ERROR: $*"
    exit 1
}

# docker compose with the stack's configuration and the current release.
compose() {
    docker compose --project-directory "$ROOT" -f "$ROOT/compose.yaml" \
        --env-file "$ROOT/.env" --env-file "$RELEASE_ENV" "$@"
}

# A value from .env, without sourcing it (values may hold shell syntax).
env_value() {
    sed -n "s/^$1=//p" "$ROOT/.env" | tail -n 1 | sed -e 's/^"\(.*\)"$/\1/' -e "s/^'\(.*\)'$/\1/"
}

release_value() {
    sed -n "s/^$1=//p" "$RELEASE_ENV" | tail -n 1
}

# Rewrites one KEY=value in state/release.env, atomically.
release_set() {
    local key="$1" value="$2" tmp
    tmp="$(mktemp "$STATE/release.XXXXXX")"
    grep -v "^$key=" "$RELEASE_ENV" > "$tmp" || true
    printf '%s=%s\n' "$key" "$value" >> "$tmp"
    mv "$tmp" "$RELEASE_ENV"
}

other_colour() {
    case "$1" in
        blue) echo green ;;
        green) echo blue ;;
        *) echo blue ;;
    esac
}

record() {
    printf '%s\t%s\n' "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$*" >> "$LOG"
}

# One deploy, rollback or drill at a time on a host.
hold_lock() {
    exec 9> "$STATE/.lock"
    flock -n 9 || die "another deploy is running on this host"
}

# Polls a command until it succeeds or the timeout (seconds) passes.
wait_for() {
    local timeout="$1" description="$2" started
    shift 2
    started="$(date +%s)"

    until "$@" > /dev/null 2>&1; do
        if (( $(date +%s) - started >= timeout )); then
            log "gave up waiting for $description after ${timeout}s"
            return 1
        fi
        sleep 2
    done

    log "$description: ok after $(( $(date +%s) - started ))s"
}
