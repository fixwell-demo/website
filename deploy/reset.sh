#!/usr/bin/env bash
# Puts the data back to the fixtures: empties the database and uploads, provisions again.
# The site container may keep running; until the run ends it is not installed and turns unhealthy.
set -euo pipefail

# shellcheck source=deploy/lock.sh
. "${0%/*}/lock.sh"

wp() { command wp --url="$WP_HOME" --path=/var/www/html "$@"; }

# One run of every step. A failed step never skips provisioning: the site must come back up.
failed=''
attempt() {
    failed=''
    # The database is the site's own. Not `db clean`, which fails on a half-installed one.
    echo 'reset: emptying the database'
    wp db reset --yes || failed='emptying the database'
    echo 'reset: emptying uploads'
    # A request served meanwhile can write into a directory being removed: once more, then go on.
    local empty=(find /var/www/html/wp-content/uploads -mindepth 1 ! -path "$lock_file" -delete)
    "${empty[@]}" || "${empty[@]}" ||
        echo 'reset: warning: uploads were not completely emptied' >&2
    FIXWELL_IMMUTABLE=1 bash /opt/fixwell/provision/provision.sh || failed='provisioning'
    wp core is-installed || failed="${failed:-the installation check}"
    [[ -z "$failed" ]]
}

# Held from before anything is dropped until the script ends.
take_provision_lock reset
if ! attempt; then
    echo "reset: $failed failed; trying once more" >&2
    if ! attempt; then
        echo "reset: error: $failed failed" >&2
        exit 1
    fi
fi
# The website container's Apache answers the built-in receiver. A failure leaves the site restored.
wp fixwell demo seed || echo 'reset: warning: the demo inquiries were not seeded' >&2
echo 'reset: done'
