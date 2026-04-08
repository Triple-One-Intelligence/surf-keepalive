#!/usr/bin/env bash
#
# surf-keepalive — generic keep-alive watchdog for a SURF Research Cloud workspace.
#
# Behaviour:
#   1. Polls a JSON status endpoint (intended to be invoked once per minute via cron/systemd).
#   2. Sends Discord notifications when reservations start, end, or are about to expire.
#   3. After FAIL_THRESHOLD consecutive checks reporting alive:false, pauses the workspace
#      via the SURF Research Cloud API.
#
# Configuration is loaded from a .env file (see .env.example) — no secrets are hardcoded.
#
# Dependencies: bash, curl, jq.
#
# Usage:
#   ./check.sh                    # uses ./.env
#   ENV_FILE=/etc/surf-keepalive.env ./check.sh
#
# Suggested cron entry:
#   * * * * * /opt/surf-keepalive/keepalive-sh/check.sh >> /var/log/surf-keepalive.log 2>&1
#
# The status endpoint this script polls is implemented by ../server-php/status.php
# (see the repo root README for the JSON contract).

set -u
export TZ="${TZ:-Europe/Amsterdam}"

# --- Load configuration -----------------------------------------------------
SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
ENV_FILE="${ENV_FILE:-$SCRIPT_DIR/.env}"

if [ -f "$ENV_FILE" ]; then
    set -a
    # shellcheck disable=SC1090
    . "$ENV_FILE"
    set +a
else
    echo "ERROR: configuration file not found: $ENV_FILE" >&2
    echo "Copy .env.example to .env and fill in your values." >&2
    exit 2
fi

: "${STATUS_URL:?STATUS_URL is required}"
: "${DISCORD_WEBHOOK:?DISCORD_WEBHOOK is required}"
: "${SURF_API_BASE:?SURF_API_BASE is required}"
: "${SURF_API_TOKEN:?SURF_API_TOKEN is required}"
: "${SURF_WORKSPACE_ID:?SURF_WORKSPACE_ID is required}"
DASHBOARD_URL="${DASHBOARD_URL:-}"
STATE_DIR="${STATE_DIR:-$SCRIPT_DIR/state}"
LOW_TIME_THRESHOLD="${LOW_TIME_THRESHOLD:-20}"
FAIL_THRESHOLD="${FAIL_THRESHOLD:-2}"
DISCORD_USER_MAP_FILE="${DISCORD_USER_MAP_FILE:-$SCRIPT_DIR/discord_users.json}"

mkdir -p "$STATE_DIR"
FAIL_COUNT_FILE="$STATE_DIR/fail_count"
STATE_FILE="$STATE_DIR/state.json"

[ -f "$FAIL_COUNT_FILE" ] || echo 0 > "$FAIL_COUNT_FILE"
[ -f "$STATE_FILE" ] || echo '{"users":{}}' > "$STATE_FILE"

log() { echo "[$(date '+%Y-%m-%d %H:%M:%S')] $*"; }

# --- Helpers ----------------------------------------------------------------
get_discord_mention() {
    local name="$1" disc_id=""
    if [ -f "$DISCORD_USER_MAP_FILE" ]; then
        disc_id=$(jq -r --arg n "$name" '.[$n] // empty' "$DISCORD_USER_MAP_FILE" 2>/dev/null || true)
    fi
    if [ -n "$disc_id" ]; then
        echo "<@$disc_id>"
    else
        echo "**$name**"
    fi
}

format_remaining() {
    local mins="$1" hours remainder
    hours=$((mins / 60)); remainder=$((mins % 60))
    if [ "$hours" -gt 0 ] && [ "$remainder" -gt 0 ]; then echo "${hours}h ${remainder}m"
    elif [ "$hours" -gt 0 ]; then echo "${hours}h"
    else echo "${remainder}m"; fi
}

format_end_time() {
    date -d "$1" '+%H:%M' 2>/dev/null || echo "$1"
}

send_discord_embed() {
    local title="$1" description="$2" color="$3" content="$4" payload
    local components='[]'
    if [ -n "$DASHBOARD_URL" ]; then
        components=$(jq -n --arg url "$DASHBOARD_URL" '[{type:1,components:[{type:2,style:5,label:"Open Dashboard",url:$url}]}]')
    fi
    payload=$(jq -n \
        --arg content "$content" --arg title "$title" --arg desc "$description" \
        --argjson color "$color" --argjson components "$components" \
        '{content:$content, embeds:[{title:$title, description:$desc, color:$color}], components:$components}')
    curl -s -H "Content-Type: application/json" -d "$payload" "$DISCORD_WEBHOOK" > /dev/null 2>&1
}

pause_workspace() {
    local result http_code body
    result=$(curl -s -w "\n%{http_code}" -X POST \
        "${SURF_API_BASE}/workspaces/${SURF_WORKSPACE_ID}/actions/pause/" \
        -H "Authorization: ${SURF_API_TOKEN}" \
        -H "Content-Type: application/json" \
        -d '{}')
    http_code=$(echo "$result" | tail -1)
    body=$(echo "$result" | sed '$d')
    log "SURF pause API response: HTTP $http_code — $body"
}

# --- Main check -------------------------------------------------------------
log "Checking status..."

RESPONSE=$(curl -s --max-time 10 "$STATUS_URL")
CURL_EXIT=$?

if [ $CURL_EXIT -ne 0 ] || [ -z "$RESPONSE" ]; then
    FAIL_COUNT=$(cat "$FAIL_COUNT_FILE"); FAIL_COUNT=$((FAIL_COUNT + 1))
    echo "$FAIL_COUNT" > "$FAIL_COUNT_FILE"
    log "ERROR: failed to reach status endpoint (curl exit: $CURL_EXIT). Fail count: $FAIL_COUNT/$FAIL_THRESHOLD"
    exit 1
fi

ALIVE=$(echo "$RESPONSE" | jq -r '.alive')
PREV_STATE=$(cat "$STATE_FILE")

if [ "$ALIVE" = "true" ]; then
    echo 0 > "$FAIL_COUNT_FILE"
    RESERVATION_COUNT=$(echo "$RESPONSE" | jq '.reservations | length')
    log "Alive: $RESERVATION_COUNT active reservation(s)."

    CURRENT_USERS=$(echo "$RESPONSE" | jq -r '.reservations[].reserved_by')
    PREV_USERS=$(echo "$PREV_STATE" | jq -r '.users | keys[]')

    NEW_USERS=()
    while IFS= read -r user; do
        [ -z "$user" ] && continue
        if ! echo "$PREV_STATE" | jq -e --arg u "$user" '.users[$u]' > /dev/null 2>&1; then
            NEW_USERS+=("$user")
        fi
    done <<< "$CURRENT_USERS"

    DEPARTED_USERS=()
    while IFS= read -r user; do
        [ -z "$user" ] && continue
        if ! echo "$RESPONSE" | jq -e --arg u "$user" '.reservations[] | select(.reserved_by == $u)' > /dev/null 2>&1; then
            DEPARTED_USERS+=("$user")
        fi
    done <<< "$PREV_USERS"

    for user in "${DEPARTED_USERS[@]}"; do
        log "Reservation ended for $user."
        MENTION=$(get_discord_mention "$user")
        send_discord_embed "Reservation Ended" "$user's reservation has ended." 9807270 "$MENTION your reservation has ended."
    done

    for user in "${NEW_USERS[@]}"; do
        log "New reservation: $user"
        MENTION=$(get_discord_mention "$user")
        USER_RES=$(echo "$RESPONSE" | jq --arg u "$user" '.reservations[] | select(.reserved_by == $u)')
        END_TIME=$(echo "$USER_RES" | jq -r '.end_time')
        REMAINING=$(echo "$USER_RES" | jq -r '.remaining_minutes')
        REMAINING_FMT=$(format_remaining "$REMAINING")
        END_TIME_FMT=$(format_end_time "$END_TIME")

        OTHERS=""
        while IFS= read -r other; do
            [ -z "$other" ] && continue
            [ "$other" = "$user" ] && continue
            OTHER_END=$(echo "$RESPONSE" | jq -r --arg u "$other" '.reservations[] | select(.reserved_by == $u) | .end_time')
            OTHER_END_FMT=$(format_end_time "$OTHER_END")
            if [ -n "$OTHERS" ]; then OTHERS="$OTHERS, **$other** (until $OTHER_END_FMT)"
            else OTHERS="**$other** (until $OTHER_END_FMT)"; fi
        done <<< "$CURRENT_USERS"

        DESC="Reserved by $user until $END_TIME_FMT ($REMAINING_FMT remaining)"
        [ -n "$OTHERS" ] && DESC="$DESC\n\nAlso on the server: $OTHERS"
        send_discord_embed "Reservation Started" "$DESC" 3066993 "$MENTION your reservation is now active!"
    done

    NEW_STATE='{"users":{}}'
    while IFS= read -r user; do
        [ -z "$user" ] && continue
        USER_RES=$(echo "$RESPONSE" | jq --arg u "$user" '.reservations[] | select(.reserved_by == $u)')
        REMAINING=$(echo "$USER_RES" | jq -r '.remaining_minutes')
        END_TIME=$(echo "$USER_RES" | jq -r '.end_time')
        REMAINING_FMT=$(format_remaining "$REMAINING")
        END_TIME_FMT=$(format_end_time "$END_TIME")

        PREV_WARNED=$(echo "$PREV_STATE" | jq -r --arg u "$user" '.users[$u].low_time_warned // false')
        LOW_TIME_WARNED="$PREV_WARNED"

        for nu in "${NEW_USERS[@]}"; do
            [ "$nu" = "$user" ] && LOW_TIME_WARNED="false" && break
        done

        if [ "$REMAINING" -le "$LOW_TIME_THRESHOLD" ] 2>/dev/null && [ "$LOW_TIME_WARNED" = "false" ]; then
            log "Low time warning for $user: $REMAINING_FMT remaining."
            MENTION=$(get_discord_mention "$user")
            send_discord_embed "Low Time Warning" \
                "Only **$REMAINING_FMT** remaining! Reservation ends at $END_TIME_FMT." \
                15105570 \
                "$MENTION your reservation has less than ${LOW_TIME_THRESHOLD}m left! Extend it or the server will pause."
            LOW_TIME_WARNED="true"
        fi

        NEW_STATE=$(echo "$NEW_STATE" | jq --arg u "$user" --argjson w "$LOW_TIME_WARNED" '.users[$u] = {low_time_warned: $w}')
    done <<< "$CURRENT_USERS"

    echo "$NEW_STATE" > "$STATE_FILE"

else
    FAIL_COUNT=$(cat "$FAIL_COUNT_FILE"); FAIL_COUNT=$((FAIL_COUNT + 1))
    echo "$FAIL_COUNT" > "$FAIL_COUNT_FILE"
    MESSAGE=$(echo "$RESPONSE" | jq -r '.message // "No active reservation"')
    log "Not alive: $MESSAGE. Fail count: $FAIL_COUNT/$FAIL_THRESHOLD"

    if [ "$FAIL_COUNT" -ge "$FAIL_THRESHOLD" ]; then
        log "Threshold reached. Pausing workspace via SURF API."
        LAST_USERS=$(echo "$PREV_STATE" | jq -r '.users | keys[]')
        SHUTDOWN_MSG="No active reservation. Pausing server via SURF API."
        MENTIONS=""
        while IFS= read -r user; do
            [ -z "$user" ] && continue
            M=$(get_discord_mention "$user")
            if [ -n "$MENTIONS" ]; then MENTIONS="$MENTIONS $M"; else MENTIONS="$M"; fi
        done <<< "$LAST_USERS"
        [ -n "$MENTIONS" ] && SHUTDOWN_MSG="All reservations have ended. Pausing server via SURF API."
        send_discord_embed "Server Pausing" "$SHUTDOWN_MSG" 15158332 "$MENTIONS"
        sleep 2
        pause_workspace
        echo '{"users":{}}' > "$STATE_FILE"
    fi
fi
