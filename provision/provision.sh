#!/usr/bin/env bash
# Turns a fresh WordPress into the pinned, seeded site. Safe to run repeatedly.
# Runs inside the wpcli container: see `make provision`.
set -euo pipefail

dir="$(cd "$(dirname "$0")" && pwd)"

log() { printf 'provision: %s\n' "$1"; }
die() {
    printf 'provision: error: %s\n' "$1" >&2
    exit 1
}

for name in WP_HOME WP_ADMIN_USER WP_ADMIN_PASSWORD WP_ADMIN_EMAIL; do
    [[ -n "${!name:-}" ]] || die "$name is empty; run 'make env' and check .env"
done
[[ "$WP_ADMIN_USER" != admin ]] || die "WP_ADMIN_USER must not be 'admin'"

# The --url keeps WordPress from guessing it from a request that does not exist.
wp() { command wp --url="$WP_HOME" "$@"; }

# ID of the post of this type and slug, in any status; empty if there is none.
# post_name__in, unlike name, also finds drafts without acting as a user.
post_id() { # type, slug, [status]
    wp post list --post_type="$1" --post_name__in="$2" --post_status="${3:-any}" --format=ids
}

log 'waiting for WordPress and the database'
deadline=$((SECONDS + 120))
until [[ -f /var/www/html/wp-config.php ]] && wp db check >/dev/null 2>&1; do
    ((SECONDS < deadline)) || die 'WordPress or the database did not become ready in 120 s'
    sleep 3
done

log 'core install'
if ! wp core is-installed; then
    wp core install --title='Fixwell Home Services' --admin_user="$WP_ADMIN_USER" \
        --admin_password="$WP_ADMIN_PASSWORD" --admin_email="$WP_ADMIN_EMAIL" --skip-email >/dev/null
fi

log 'options'
while IFS='=' read -r option value; do
    wp option update "$option" "$value" >/dev/null
done <<'OPTIONS'
blogdescription=Home repair and maintenance in Northbay
blog_public=0
users_can_register=0
default_comment_status=closed
default_ping_status=closed
timezone_string=UTC
OPTIONS
wp rewrite structure '/%postname%/' >/dev/null

log 'themes and plugins'
for kind in theme plugin; do
    # The manifest is read on fd 3 so that wp cannot consume it from stdin.
    while read -r -u 3 slug version status; do
        if ! wp "$kind" is-installed "$slug" || [[ "$(wp "$kind" get "$slug" --field=version)" != "$version" ]]; then
            wp "$kind" install "$slug" --version="$version" --force >/dev/null
        fi
        case "$status" in
            active)
                wp "$kind" is-active "$slug" || wp "$kind" activate "$slug" >/dev/null
                ;;
            inactive)
                # A theme stops being active only when another one is activated.
                if [[ "$kind" == plugin ]] && wp plugin is-active "$slug"; then
                    wp plugin deactivate "$slug" >/dev/null
                fi
                ;;
            *) die "unknown status '$status' for $slug in ${kind}s.txt" ;;
        esac
    done 3<"$dir/${kind}s.txt"
done

log 'remove default content'
for leftover in post:hello-world:any page:sample-page:any page:privacy-policy:draft; do
    IFS=: read -r type slug status <<<"$leftover"
    id="$(post_id "$type" "$slug" "$status")"
    if [[ -n "$id" ]]; then
        wp post delete "$id" --force >/dev/null
    fi
done
for slug in hello akismet; do
    if wp plugin is-installed "$slug"; then
        wp plugin delete "$slug" >/dev/null
    fi
done
active_theme="$(wp theme list --status=active --field=name)"
for theme in $(wp theme list --field=name); do
    # WordPress ships the Twenty* themes and, from 7.2, Ipsum.
    if [[ ("$theme" == twenty* || "$theme" == ipsum) && "$theme" != "$active_theme" ]]; then
        wp theme delete "$theme" >/dev/null
    fi
done

log 'pages and posts'
author="$(wp user list --role=administrator --field=ID | head -n 1)"
seed() { # type, slug, title, extra wp post create argument
    [[ -z "$(post_id "$1" "$2")" ]] || return 0
    wp post create "$dir/content/$1s/$2.html" --post_type="$1" --post_status=publish \
        --post_name="$2" --post_title="$3" --post_author="$author" "$4" >/dev/null
}
while IFS=$'\t' read -r -u 3 slug title order; do
    seed page "$slug" "$title" --menu_order="$order"
done 3<"$dir/content/pages.tsv"
while IFS=$'\t' read -r -u 3 slug title date; do
    seed post "$slug" "$title" --post_date="$date 09:00:00"
done 3<"$dir/content/posts.tsv"

log 'front page'
home_id="$(post_id page home)"
wp option update page_on_front "$home_id" >/dev/null
wp option update show_on_front page >/dev/null

log 'primary menu'
if [[ -z "$(wp menu list --fields=slug --format=csv | grep -x primary || true)" ]]; then
    wp menu create primary >/dev/null
    while IFS=$'\t' read -r -u 3 slug title _; do
        wp menu item add-post primary "$(post_id page "$slug")" --title="$title" >/dev/null
    done 3<"$dir/content/pages.tsv"
fi
# menu-1 is the header location of Hello Elementor.
if [[ -z "$(wp menu location list --format=csv | grep '^menu-1,' || true)" ]]; then
    die 'the active theme has no menu-1 location'
fi
wp menu location assign primary menu-1 >/dev/null
