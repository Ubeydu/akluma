#!/bin/bash
set -euo pipefail

# =============================================================================
# Verified Fly deploy with automatic rollback (issue #449)
#
# Deploys the app in place, exactly as `flyctl deploy` does today, then checks
# the public site. If the site is broken after the deploy, redeploys the image
# that was running before, also in place. No machine is ever created.
#
# Usage:
#   ./scripts/fly-deploy-verified.sh <app> <config-file> <public-base-url>
#   ./scripts/fly-deploy-verified.sh akluma-staging fly.staging.toml https://akluma-staging.fly.dev
#
# Exit codes:
#   0  deploy succeeded and the site answers, or flyctl timed out on a machine
#      that is now serving the new image and answering (raise wait_timeout)
#   1  deploy failed: either nothing was touched (the build broke) or the new
#      image was unhealthy and the previous image is back
#   2  precondition failed; nothing was deployed
#
# Requires flyctl (logged in, or FLY_API_TOKEN set), jq and curl.
# Both GitHub workflows call this script, so the path drilled on staging is the
# path production runs. The rollback recipe is in dev-notes/deploy-rollback-flyio.md.
# =============================================================================

if [ "$#" -ne 3 ]; then
    echo "Usage: $0 <app> <config-file> <public-base-url>" >&2
    exit 2
fi

APP="$1"
CONFIG="$2"
BASE_URL="${3%/}"

# Site-check budgets, in seconds. After a deploy flyctl accepted, the site is
# expected to answer at once, so 90s is generous. After a deploy flyctl
# rejected, it has already spent wait_timeout watching the check fail, so a
# short confirmation is enough before rolling back; every second here is
# downtime. Each probe gives up after PROBE_TIMEOUT seconds, because the Fly
# proxy holds requests open instead of answering when the only machine is
# failing its check (observed on staging, 2026-09-16).
VERIFY_DEADLINE="${VERIFY_DEADLINE:-90}"
VERIFY_DEADLINE_AFTER_FAILURE="${VERIFY_DEADLINE_AFTER_FAILURE:-30}"
PROBE_TIMEOUT=5
PROBE_DELAY=5

# flyctl's self-update can hang for minutes (observed 2026-09-16 on the Homebrew
# install). The deploy must never wait on it.
export FLY_NO_UPDATE_CHECK=1

log() {
    printf '%s %s\n' "$(date -u '+%Y-%m-%dT%H:%M:%SZ')" "$*"
}

# Image reference of the app process group's machine, the unit the rollback redeploys.
app_image() {
    flyctl machine list -a "$APP" --json \
        | jq -r '[.[] | select(.config.metadata.fly_process_group == "app")][0].config.image'
}

# HTTP status after following redirects, or 000 when the request fails or hangs.
http_code() {
    local code
    code=$(curl -s -L -o /dev/null -w '%{http_code}' --max-time "$PROBE_TIMEOUT" "$1" 2>/dev/null) || true
    echo "${code:-000}"
}

site_healthy_once() {
    local up home
    up=$(http_code "$BASE_URL/up")
    home=$(http_code "$BASE_URL/")
    log "verify: /up=$up /=$home"
    [ "$up" = "200" ] && [ "$home" = "200" ]
}

# Polls until the site answers or the budget (seconds, first argument) is spent.
verify_site() {
    local deadline
    deadline=$(( $(date +%s) + $1 ))
    while true; do
        if site_healthy_once; then
            return 0
        fi
        if [ "$(date +%s)" -ge "$deadline" ]; then
            return 1
        fi
        sleep "$PROBE_DELAY"
    done
}

PREVIOUS_IMAGE=$(app_image) || PREVIOUS_IMAGE=""
if [ -z "$PREVIOUS_IMAGE" ] || [ "$PREVIOUS_IMAGE" = "null" ]; then
    log "could not read the app machine's current image; refusing to deploy without a rollback target"
    exit 2
fi
log "previous app image: $PREVIOUS_IMAGE"

DEPLOY_OK=1
log "deploying $APP from $CONFIG"
# --no-cache makes every build install the newest PHP from the ondrej PPA. The
# PHP install step never changes, so a cached build could ship an unpatched
# PHP while reporting success (#872).
if ! flyctl deploy -c "$CONFIG" --remote-only --no-cache; then
    DEPLOY_OK=0
    log "flyctl deploy exited non-zero"
fi

# If Fly's API fails here, treat the image as changed so the rollback stays reachable.
CURRENT_IMAGE=$(app_image) || CURRENT_IMAGE="unknown"
log "app image now: $CURRENT_IMAGE"

if [ "$DEPLOY_OK" = 1 ] || [ "$CURRENT_IMAGE" = "$PREVIOUS_IMAGE" ]; then
    VERIFY_BUDGET="$VERIFY_DEADLINE"
else
    VERIFY_BUDGET="$VERIFY_DEADLINE_AFTER_FAILURE"
fi

if verify_site "$VERIFY_BUDGET"; then
    if [ "$DEPLOY_OK" = 1 ]; then
        log "deploy succeeded and the site is healthy"
        exit 0
    fi
    if [ "$CURRENT_IMAGE" = "$PREVIOUS_IMAGE" ]; then
        log "deploy failed before the app machine was touched; the site is healthy on the previous image; nothing to roll back"
        exit 1
    fi
    log "WARNING: flyctl reported failure, but the new image is serving and healthy; raise [deploy] wait_timeout in $CONFIG"
    exit 0
fi

if [ "$CURRENT_IMAGE" = "$PREVIOUS_IMAGE" ]; then
    log "site unhealthy, but the app machine still runs the previous image; this is not caused by the deploy; not rolling back"
    exit 1
fi

log "site unhealthy on the new image; rolling back to $PREVIOUS_IMAGE"
if ! flyctl deploy -c "$CONFIG" --image "$PREVIOUS_IMAGE"; then
    log "rollback deploy exited non-zero"
fi

if verify_site "$VERIFY_DEADLINE"; then
    log "ROLLED BACK to $PREVIOUS_IMAGE; the deploy has failed"
    exit 1
fi

log "ROLLBACK FAILED: the site is still unhealthy on $PREVIOUS_IMAGE; manual action needed"
exit 1
