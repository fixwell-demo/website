#!/usr/bin/env bash
# Starting the site or resetting it needs the whole environment; the site is provisioned before
# Apache serves anything. Any other command runs as given.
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
        (seed_demo_when_healthy &)
        ;;
    # Checked before the reset drops anything.
    */reset.sh) require_environment ;;
esac
exec "$@"
