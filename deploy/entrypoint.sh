#!/usr/bin/env bash
# Starting the site or resetting it needs the whole environment; the site is provisioned before
# Apache serves anything, and tasks that need a served site run behind it. Any other command runs
# as given.
set -euo pipefail

# shellcheck source=deploy/lock.sh
. "${0%/*}/lock.sh"

require_environment() {
    local name missing=()
    for name in WP_HOME WORDPRESS_DB_HOST WORDPRESS_DB_NAME WORDPRESS_DB_USER WORDPRESS_DB_PASSWORD \
        WP_ADMIN_USER WP_ADMIN_PASSWORD WP_ADMIN_EMAIL; do
        [[ -n "${!name:-}" ]] || missing+=("$name")
    done
    # Names only: a value must never reach the log.
    for name in AUTH_KEY SECURE_AUTH_KEY LOGGED_IN_KEY NONCE_KEY \
        AUTH_SALT SECURE_AUTH_SALT LOGGED_IN_SALT NONCE_SALT; do
        name="WORDPRESS_$name"
        local value="${!name:-}"
        ((${#value} >= 32)) || missing+=("$name")
    done
    if ((${#missing[@]})); then
        printf 'entrypoint: error: missing or too short: %s\n' "${missing[*]}" >&2
        exit 1
    fi
}

# Gives the run log something to show. Only once Apache serves, so that the plugin's own receiver
# can answer. Says one line, and whatever happens the site carries on.
seed_demo_when_healthy() {
    local deadline=$((SECONDS + 180)) output
    until /opt/fixwell/deploy/healthcheck.sh; do
        if ((SECONDS >= deadline)); then
            echo 'entrypoint: demo seed skipped: the site was not healthy after 180 s' >&2
            return
        fi
        sleep 2
    done
    if output="$(wp --url="$WP_HOME" --path=/var/www/html fixwell demo seed 2>&1)"; then
        echo "entrypoint: demo seed: ${output##*$'\n'}"
    else
        echo "entrypoint: demo seed failed: ${output##*$'\n'}" >&2
    fi
}

# One scheduled task. The time limit keeps a hung one from stopping every later round.
run_task() { # wp arguments
    local output status=0
    output="$(timeout 300 wp --url="$WP_HOME" --path=/var/www/html "$@" 2>&1)" || status=$?
    ((status)) || return 0
    # 124 is timeout's own status.
    if ((status == 124)); then output='timed out after 300 s'; fi
    echo "entrypoint: scheduled tasks failed: wp $1 $2 (status $status): ${output##*$'\n'}" >&2
}

# WordPress's own scheduler is off (wp-config.php): it asks for the site at its public address,
# which the container cannot rely on. This makes the delivery attempts that are due and runs
# WordPress's scheduled events, for as long as the container does.
run_scheduled_tasks() {
    until /opt/fixwell/deploy/healthcheck.sh; do
        sleep 10
    done
    echo 'entrypoint: scheduled tasks: running every 60 s'
    while true; do
        sleep 60
        run_task fixwell deliver
        run_task cron event run --due-now
    done
}

# One after the other, so that only one WP-CLI process runs beside Apache.
after_start() {
    seed_demo_when_healthy
    run_scheduled_tasks
}

case "${1:-}" in
    apache2-foreground)
        require_environment
        # Before the state of the site is looked at: a reset may be half-way through.
        take_provision_lock entrypoint
        FIXWELL_IMMUTABLE=1 bash /opt/fixwell/provision/provision.sh
        # Apache must not inherit the lock.
        exec 9>&-
        # Keeps them out of the environment of Apache and PHP. The container's configuration still
        # holds them, so anything else started in it gets them; the health check drops them itself.
        unset WP_ADMIN_USER WP_ADMIN_PASSWORD WP_ADMIN_EMAIL
        # In a subshell, so that Apache does not get a child it knows nothing about.
        (after_start &)
        ;;
    # Checked before the reset drops anything.
    */reset.sh) require_environment ;;
esac
exec "$@"
