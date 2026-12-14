#!/bin/bash
set -euo pipefail

# =============================================================================
# Parallel Session Manager for Akluma
#
# Creates git worktrees with isolated Sail stacks on unique ports,
# so you can run multiple Claude Code sessions simultaneously.
#
# Usage:
#   ./scripts/parallel-session.sh create <branch-name> [issue-number[,issue-number...]]
#   ./scripts/parallel-session.sh destroy <branch-name> [--force]
#   ./scripts/parallel-session.sh track <issue-number>   (from inside a worktree)
#   ./scripts/parallel-session.sh list
#
# .parallel-meta keeps the worktree's issues as a comma-separated ISSUE_NUMBER list.
# The first number is the worktree's handle.
#
# Main repo stays on defaults (:80, :3306, :5173).
# Parallel sessions use offset ports (:8081/:3307/:5174, :8082/:3308/:5175, ...).
#
# Prerequisites: tmux (brew install tmux)
# create and destroy start Docker Desktop if it is not running.
# macOS only (uses sed -i '' syntax).
# =============================================================================

SCRIPT_DIR="$(cd "$(dirname "$0")" && pwd)"
PROJECT_DIR="$(dirname "$SCRIPT_DIR")"
PARENT_DIR="$(dirname "$PROJECT_DIR")"

# Worktree offset base ports
BASE_APP_PORT=8080
BASE_DB_PORT=3306
BASE_VITE_PORT=5173
BASE_REVERB_PORT=6100

# The GitHub project board whose Status a new session moves to "In Progress"
BOARD_OWNER="Ubeydu"
BOARD_NUMBER=2

# --- Helpers -----------------------------------------------------------------

usage() {
    cat <<EOF
Parallel Session Manager for Akluma

Usage: $0 {create|destroy|track|list} [branch-name] [issue-number]

Commands:
  create <branch> [issues] Create a worktree + Sail stack for a parallel session.
                           [issues] is one issue number or a comma-separated list (656,683).
  destroy <branch> [--force]
                           Stop containers, remove volumes, and remove the worktree.
                           Refuses unless a PR from <branch> is merged; --force skips that check.
  track <issue>            From inside a worktree: add an issue to its list and set it
                           to In Progress on the project board.
  list                     Show active parallel sessions with ports and status

Examples:
  $0 create feature/add-export-376 376
  $0 create fix/classic-and-copy-656-683 656,683
  $0 track 685
  $0 destroy feature/add-export-376
  $0 list

Prerequisites:
  tmux (brew install tmux)
EOF
    exit 1
}

worktree_dir() {
    local branch="$1"
    local slug="${branch#feature/}"
    slug="${slug#fix/}"
    slug="${slug#chore/}"
    slug="${slug#hotfix/}"
    echo "$PARENT_DIR/akluma-wt-$slug"
}

worktree_slug() {
    local branch="$1"
    local slug="${branch#feature/}"
    slug="${slug#fix/}"
    slug="${slug#chore/}"
    slug="${slug#hotfix/}"
    echo "$slug"
}

# Writes KEY=value as a line of its own at the end of the file, dropping any earlier line
# for the key, then reads the file back and stops the script unless exactly that one line
# is there. On 2026-11-10 an .env with no final newline had APP_PORT glued onto its last
# line, and Sail fell back to port 80.
set_env_var() {
    local key="$1" value="$2" file="$3"
    local rest
    rest=$(mktemp)
    grep -v "^${key}=" "$file" > "$rest" 2>/dev/null || true
    if [ -s "$rest" ] && [ -n "$(tail -c1 "$rest")" ]; then
        echo >> "$rest"
    fi
    echo "${key}=${value}" >> "$rest"
    cat "$rest" > "$file"
    rm "$rest"

    if [ "$(grep -c "^${key}=" "$file")" != "1" ] || ! grep -qxF -- "${key}=${value}" "$file"; then
        echo "Error: could not write ${key} to $file. Stopping before anything is started with a wrong value."
        exit 1
    fi
}

ensure_docker() {
    docker info &>/dev/null && return
    echo "Docker is not running. Starting Docker Desktop..."
    open -a Docker
    local waited=0
    until docker info &>/dev/null; do
        if [ "$waited" -ge 120 ]; then
            echo "Error: Docker did not start within 120 seconds. Nothing was changed."
            exit 1
        fi
        sleep 2
        waited=$((waited + 2))
    done
    echo "Docker is running."
}

# Puts the issue on the Akluma project board (adding it if it is not there yet) and sets
# its Status to "In Progress". A GitHub failure only prints a warning: the session itself
# never depends on the board.
mark_issue_in_progress() {
    local issue_number="$1"
    local issue_url project_id status_field_id in_progress_id item_id

    if ! issue_url=$(cd "$PROJECT_DIR" && gh issue view "$issue_number" --json url --jq .url 2>/dev/null) \
        || ! project_id=$(gh project view "$BOARD_NUMBER" --owner "$BOARD_OWNER" --format json --jq .id 2>/dev/null) \
        || ! status_field_id=$(gh project field-list "$BOARD_NUMBER" --owner "$BOARD_OWNER" --format json \
            --jq '.fields[] | select(.name == "Status") | .id' 2>/dev/null) \
        || ! in_progress_id=$(gh project field-list "$BOARD_NUMBER" --owner "$BOARD_OWNER" --format json \
            --jq '.fields[] | select(.name == "Status") | .options[] | select(.name == "In Progress") | .id' 2>/dev/null) \
        || ! item_id=$(gh project item-add "$BOARD_NUMBER" --owner "$BOARD_OWNER" --url "$issue_url" --format json --jq .id 2>/dev/null) \
        || [ -z "$status_field_id" ] || [ -z "$in_progress_id" ] || [ -z "$item_id" ] \
        || ! gh project item-edit --id "$item_id" --project-id "$project_id" \
            --field-id "$status_field_id" --single-select-option-id "$in_progress_id" &>/dev/null; then
        echo "Warning: could not set issue #$issue_number to In Progress on the project board. Set it by hand."
        return 0
    fi

    echo "Issue #$issue_number set to In Progress on the project board."
}

# True when something on this machine already listens on the port, such as another
# project's Docker container. Uses bash's /dev/tcp, so no extra tool is needed.
port_in_use() {
    (exec 3<>"/dev/tcp/127.0.0.1/$1") 2>/dev/null
}

# The lowest slot that no other worktree holds and whose four ports are all free. A
# stopped worktree keeps its slot through its .env, even though its ports look free.
next_offset() {
    local used_offsets=()

    for dir in "$PARENT_DIR"/akluma-wt-*; do
        [ -d "$dir" ] || continue
        if [ -f "$dir/.env" ]; then
            local port
            port=$(grep "^APP_PORT=" "$dir/.env" 2>/dev/null | cut -d= -f2) || true
            if [ -n "$port" ]; then
                used_offsets+=("$((port - BASE_APP_PORT))")
            fi
        fi
    done

    local offset=1
    while true; do
        local in_use=false
        for used in "${used_offsets[@]+"${used_offsets[@]}"}"; do
            if [ "$used" = "$offset" ]; then
                in_use=true
                break
            fi
        done
        if [ "$in_use" = false ]; then
            local port busy_port=""
            for port in $((BASE_APP_PORT + offset)) $((BASE_DB_PORT + offset)) \
                $((BASE_VITE_PORT + offset)) $((BASE_REVERB_PORT + offset)); do
                if port_in_use "$port"; then
                    busy_port="$port"
                    break
                fi
            done
            if [ -z "$busy_port" ]; then
                echo "$offset"
                return
            fi
            echo "Slot $offset skipped: port $busy_port is already in use on this machine." >&2
        fi
        offset=$((offset + 1))
    done
}

# --- Commands ----------------------------------------------------------------

cmd_create() {
    local branch="${1:?Error: branch name required. Example: $0 create feature/my-branch}"
    local issue_number="${2:-}"
    local wt_dir
    wt_dir=$(worktree_dir "$branch")
    local slug
    slug=$(worktree_slug "$branch")
    local tmux_session="vite-wt-$slug"

    if [ -n "$issue_number" ] && ! [[ "$issue_number" =~ ^[0-9]+(,[0-9]+)*$ ]]; then
        echo "Error: issues must be one number or a comma-separated list such as 656,683. Got: $issue_number"
        exit 1
    fi

    if [ -d "$wt_dir" ]; then
        echo "Error: $wt_dir already exists. Run '$0 destroy $branch' first."
        exit 1
    fi

    if ! command -v tmux &>/dev/null; then
        echo "Error: tmux is required but not installed."
        echo "Install it with: brew install tmux"
        exit 1
    fi

    ensure_docker

    local offset
    offset=$(next_offset)
    local app_port=$((BASE_APP_PORT + offset))
    local db_port=$((BASE_DB_PORT + offset))
    local vite_port=$((BASE_VITE_PORT + offset))
    local reverb_port=$((BASE_REVERB_PORT + offset))

    echo "Creating worktree at $wt_dir ..."
    if git show-ref --verify --quiet "refs/heads/$branch" 2>/dev/null; then
        git worktree add "$wt_dir" "$branch"
    else
        echo "Branch '$branch' doesn't exist yet — creating from origin/dev."
        git -C "$PROJECT_DIR" fetch origin dev || {
            echo "Error: could not fetch origin/dev. A worktree branched from a stale local dev starts behind, so none was created."
            exit 1
        }
        git worktree add --no-track -b "$branch" "$wt_dir" origin/dev
    fi

    if [ ! -f "$PROJECT_DIR/.env" ]; then
        echo "Error: .env not found in main repo ($PROJECT_DIR). Create it first."
        exit 1
    fi
    cp "$PROJECT_DIR/.env" "$wt_dir/.env"
    set_env_var "APP_PORT" "$app_port" "$wt_dir/.env"
    set_env_var "APP_URL" "http://localhost:${app_port}" "$wt_dir/.env"
    set_env_var "FORWARD_DB_PORT" "$db_port" "$wt_dir/.env"
    set_env_var "VITE_PORT" "$vite_port" "$wt_dir/.env"
    set_env_var "FORWARD_REVERB_PORT" "$reverb_port" "$wt_dir/.env"
    set_env_var "VITE_REVERB_PORT" "$reverb_port" "$wt_dir/.env"
    set_env_var "SESSION_COOKIE" "akluma_session_${app_port}" "$wt_dir/.env"

    {
        echo "BRANCH=$branch"
        echo "TMUX_SESSION=$tmux_session"
        [ -n "$issue_number" ] && echo "ISSUE_NUMBER=$issue_number"
    } > "$wt_dir/.parallel-meta"

    echo "Installing Composer dependencies..."
    (cd "$wt_dir" && composer install --no-interaction --quiet) || {
        echo "Error: composer install failed."
        exit 1
    }

    echo "Starting Sail containers..."
    (cd "$wt_dir" && ./vendor/bin/sail up -d)

    echo "Waiting for MySQL to be ready..."
    local db_password
    db_password=$(grep "^DB_PASSWORD=" "$wt_dir/.env" | cut -d= -f2)
    local retries=0
    while true; do
        retries=$((retries + 1))
        if [ "$retries" -ge 90 ]; then
            echo "Warning: Timed out after 90 seconds. You may need to seed manually."
            break
        fi
        if (cd "$wt_dir" && docker compose exec -T mysql mysqladmin ping -h 127.0.0.1 -u sail -p"$db_password" --silent &>/dev/null); then
            break
        fi
        sleep 1
    done

    if [ "$retries" -lt 90 ]; then
        echo "Seeding database..."
        (cd "$wt_dir" && ./vendor/bin/sail artisan migrate:fresh --seed --no-interaction) || {
            echo "Warning: Database seeding failed. You can retry manually:"
            echo "  cd $wt_dir && ./vendor/bin/sail artisan migrate:fresh --seed"
        }
    fi

    echo "Installing npm dependencies..."
    local npm_log
    npm_log=$(mktemp)
    if (cd "$wt_dir" && npm install --no-audit --no-fund >"$npm_log" 2>&1); then
        tail -1 "$npm_log"
    else
        tail -20 "$npm_log"
        echo "Warning: npm install failed, so Vite cannot start. You can retry manually:"
        echo "  cd $wt_dir && npm install && tmux new-session -d -s $tmux_session 'npm run dev'"
    fi
    rm -f "$npm_log"

    echo "Starting Vite dev server in tmux session '$tmux_session'..."
    tmux new-session -d -s "$tmux_session" "cd '$wt_dir' && npm run dev"
    sleep 3
    if ! tmux has-session -t "$tmux_session" 2>/dev/null; then
        echo "Warning: Vite exited right after starting. Pages will fail with a missing Vite manifest."
        echo "  Retry with: cd $wt_dir && npm run dev"
    fi

    if [ -n "$issue_number" ]; then
        local issue
        for issue in ${issue_number//,/ }; do
            mark_issue_in_progress "$issue"
        done
    fi

    echo ""
    echo "========================================="
    echo "  Session ready!"
    echo "========================================="
    echo "  Directory:  $wt_dir"
    echo "  App:        http://localhost:${app_port}"
    echo "  MySQL:      localhost:${db_port}"
    echo "  Vite:       http://localhost:${vite_port}"
    echo "  Reverb:     ws://localhost:${reverb_port}"
    echo "  Tmux:       tmux attach -t $tmux_session"
    echo "========================================="
    echo ""
    echo "Open $wt_dir in VS Code and start a Claude Code session."
}

cmd_destroy() {
    local branch="${1:?Error: branch name required. Example: $0 destroy feature/my-branch}"
    local force="${2:-}"
    local wt_dir
    wt_dir=$(worktree_dir "$branch")

    if [ ! -d "$wt_dir" ]; then
        echo "Error: $wt_dir does not exist."
        echo "Run '$0 list' to see active sessions."
        exit 1
    fi

    if [ "$force" != "--force" ]; then
        local merged_count
        if ! merged_count=$(cd "$PROJECT_DIR" && gh pr list --head "$branch" --state merged --json number --jq 'length' 2>/dev/null); then
            echo "Warning: could not ask GitHub whether a PR from '$branch' is merged (is gh installed and signed in?)."
            echo "Nothing was destroyed. Re-run with --force to destroy anyway: $0 destroy $branch --force"
            exit 2
        fi
        if [ "$merged_count" = "0" ]; then
            echo "Warning: no merged PR found for '$branch'. Destroying now would remove the worktree and any work not yet merged."
            echo "Nothing was destroyed. Re-run with --force to destroy anyway: $0 destroy $branch --force"
            exit 2
        fi
    fi

    ensure_docker

    # Kill tmux session if running
    local tmux_session=""
    if [ -f "$wt_dir/.parallel-meta" ]; then
        tmux_session=$(grep "^TMUX_SESSION=" "$wt_dir/.parallel-meta" 2>/dev/null | cut -d= -f2) || true
    fi
    if [ -n "$tmux_session" ]; then
        tmux kill-session -t "$tmux_session" 2>/dev/null || true
    fi

    echo "Stopping Sail containers and removing volumes..."
    (cd "$wt_dir" && ./vendor/bin/sail down -v) 2>/dev/null || true

    # Remove metadata before worktree removal
    [ -f "$wt_dir/.parallel-meta" ] && rm "$wt_dir/.parallel-meta"

    echo "Removing worktree..."
    git worktree remove "$wt_dir" --force

    echo ""
    echo "Session destroyed. Branch '$branch' still exists — delete it via git if you no longer need it."
}

cmd_track() {
    local issue_number="${1:?Error: issue number required. Example: $0 track 685}"
    local meta="$PROJECT_DIR/.parallel-meta"

    if ! [[ "$issue_number" =~ ^[0-9]+$ ]]; then
        echo "Error: track takes one issue number. Got: $issue_number"
        exit 1
    fi

    if [ ! -f "$meta" ]; then
        echo "Error: $meta not found. Run track from inside a worktree, not the main repo. Nothing was changed."
        exit 1
    fi

    local issues
    issues=$(grep "^ISSUE_NUMBER=" "$meta" 2>/dev/null | cut -d= -f2) || issues=""

    if [[ ",$issues," == *",$issue_number,"* ]]; then
        echo "Issue #$issue_number is already tracked in this worktree ($issues)."
        return 0
    fi

    set_env_var "ISSUE_NUMBER" "${issues:+$issues,}$issue_number" "$meta"
    echo "Issue #$issue_number added to this worktree's issues: ${issues:+$issues,}$issue_number"

    mark_issue_in_progress "$issue_number"
}

cmd_list() {
    echo ""
    echo "Parallel sessions:"
    echo ""

    local found=false
    for dir in "$PARENT_DIR"/akluma-wt-*; do
        [ -d "$dir" ] || continue
        found=true

        local app_port="?" db_port="?" vite_port="?" reverb_port="?"
        if [ -f "$dir/.env" ]; then
            app_port=$(grep "^APP_PORT=" "$dir/.env" 2>/dev/null | cut -d= -f2) || app_port="?"
            db_port=$(grep "^FORWARD_DB_PORT=" "$dir/.env" 2>/dev/null | cut -d= -f2) || db_port="?"
            vite_port=$(grep "^VITE_PORT=" "$dir/.env" 2>/dev/null | cut -d= -f2) || vite_port="?"
            reverb_port=$(grep "^FORWARD_REVERB_PORT=" "$dir/.env" 2>/dev/null | cut -d= -f2) || reverb_port="?"
        fi

        local branch="unknown" issue="" tmux_session=""
        if [ -f "$dir/.parallel-meta" ]; then
            branch=$(grep "^BRANCH=" "$dir/.parallel-meta" 2>/dev/null | cut -d= -f2) || branch="unknown"
            issue=$(grep "^ISSUE_NUMBER=" "$dir/.parallel-meta" 2>/dev/null | cut -d= -f2) || issue=""
            tmux_session=$(grep "^TMUX_SESSION=" "$dir/.parallel-meta" 2>/dev/null | cut -d= -f2) || tmux_session=""
        fi

        # Check container status
        local sail_status="stopped"
        if (cd "$dir" && docker compose ps --status running --quiet 2>/dev/null | head -1 | grep -q .); then
            sail_status="running"
        fi

        # Check tmux status
        local vite_status="stopped"
        if [ -n "$tmux_session" ] && tmux has-session -t "$tmux_session" 2>/dev/null; then
            vite_status="running"
        fi

        local issue_label=""
        [ -n "$issue" ] && issue_label=" #${issue//,/ #}"

        echo "  $(basename "$dir")"
        echo "    Branch:  $branch${issue_label}"
        echo "    App:     http://localhost:${app_port}  [${sail_status}]"
        echo "    MySQL:   localhost:${db_port}"
        echo "    Vite:    http://localhost:${vite_port}  [${vite_status}]"
        echo "    Reverb:  ws://localhost:${reverb_port:-?}"
        echo "    Tmux:    tmux attach -t ${tmux_session:-n/a}"
        echo "    Path:    $dir"
        echo ""
    done

    if [ "$found" = false ]; then
        echo "  (none)"
        echo ""
    fi

    echo "Main repo: http://localhost:80 ($(basename "$PROJECT_DIR"))"
    echo ""
}

# --- Main --------------------------------------------------------------------

case "${1:-}" in
    create)  cmd_create "${2:-}" "${3:-}" ;;
    destroy) cmd_destroy "${2:-}" "${3:-}" ;;
    track)   cmd_track "${2:-}" ;;
    list)    cmd_list ;;
    *)       usage ;;
esac
