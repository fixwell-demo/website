#!/usr/bin/env bash
# Puts the data back to the fixtures: empties the database and uploads, provisions again.
# The site container may keep running; until the run ends it is not installed and turns unhealthy.
set -euo pipefail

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
    local uploads=/var/www/html/wp-content/uploads
    find "$uploads" -mindepth 1 -delete || find "$uploads" -mindepth 1 -delete ||
        echo 'reset: warning: uploads were not completely emptied' >&2
    FIXWELL_IMMUTABLE=1 bash /opt/fixwell/provision/provision.sh || failed='provisioning'
    wp core is-installed || failed="${failed:-the installation check}"
    [[ -z "$failed" ]]
}

if ! attempt; then
    echo "reset: $failed failed; trying once more" >&2
    if ! attempt; then
        echo "reset: error: $failed failed" >&2
        exit 1
    fi
fi
echo 'reset: done'
