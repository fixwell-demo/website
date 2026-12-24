#!/usr/bin/env bash
# Puts the data back to the fixtures: drops the site's tables, empties uploads, provisions again.
# The site container may keep running; until the run ends it is not installed and turns unhealthy.
set -euo pipefail

wp() { command wp --url="$WP_HOME" --path=/var/www/html "$@"; }

echo 'reset: dropping the tables'
wp db clean --yes
echo 'reset: emptying uploads'
find /var/www/html/wp-content/uploads -mindepth 1 -delete
FIXWELL_IMMUTABLE=1 bash /opt/fixwell/provision/provision.sh
echo 'reset: done'
