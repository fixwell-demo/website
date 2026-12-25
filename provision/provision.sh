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
# FIXWELL_IMMUTABLE=1 (the production image): the files are read-only, so they are only compared.
immutable="${FIXWELL_IMMUTABLE:-}"
mismatch() { die "image does not match the manifest: $1"; }

for name in WP_HOME WP_ADMIN_USER WP_ADMIN_PASSWORD WP_ADMIN_EMAIL; do
    [[ -n "${!name:-}" ]] || die "$name is empty; run 'make env' and check .env"
done
[[ "${WP_ADMIN_USER,,}" != admin ]] || die "WP_ADMIN_USER must not be 'admin'"
# Seeded content is published under this account, whose login is public.
author_login=fixwell-team
[[ "${WP_ADMIN_USER,,}" != "$author_login" ]] || die "WP_ADMIN_USER must not be '$author_login'"

# Pages marked "elementor" in pages.tsv take their content from a template, never from HTML.
elementor_dir="${FIXWELL_ELEMENTOR_DIR:-$dir/elementor}"
while IFS=$'\t' read -r -u 3 slug _ _ kind _ || [[ -n "$slug" ]]; do
    template="$elementor_dir/templates/$slug.json"
    [[ "$kind" != elementor || -f "$template" ]] || die "'$slug' is an Elementor page but $template is missing"
done 3<"$dir/content/pages.tsv"

# The --url keeps WordPress from guessing it from a request that does not exist.
wp() { command wp --url="$WP_HOME" "$@"; }

# ID of the post of this type and slug, in any status; empty if there is none.
# post_name__in, unlike name, also finds drafts without acting as a user.
post_id() { # type, slug, [status]
    wp post list --post_type="$1" --post_name__in="$2" --post_status="${3:-any}" --format=ids
}

log 'waiting for WordPress and the database'
deadline=$((SECONDS + 120))
db_error='wp-config.php does not exist'
# The password reaches the database client through the environment, so its messages do not carry it.
until [[ -f /var/www/html/wp-config.php ]] && db_error="$(wp db check 2>&1)"; do
    ((SECONDS < deadline)) || die "WordPress or the database did not become ready in 120 s: $db_error"
    sleep 3
done

# A start stopped inside the install leaves tables without an installed site, or a site without an
# administrator, and no later run could complete either. Nothing in such a database is worth keeping.
# Only an answer from the database may lead to the reset. Not `wp core is-installed` or `wp user
# list`: WordPress reports "no" and "none" for a query that failed.
ask() { wp db query "$1" --skip-column-names || die 'cannot read the database; not touching it'; }
if [[ "$immutable" == 1 ]]; then
    tables="$(ask 'SHOW TABLES')"
    if [[ -n "$tables" ]]; then
        complete=1
        for table in wp_options wp_users wp_usermeta; do
            grep -qx "$table" <<<"$tables" || complete=0
        done
        if ((complete)); then
            siteurls="$(ask "SELECT COUNT(*) FROM wp_options WHERE option_name = 'siteurl'")"
            administrators="$(ask "SELECT COUNT(*) FROM wp_users u JOIN wp_usermeta m ON m.user_id = u.ID
                WHERE m.meta_key = 'wp_capabilities' AND m.meta_value LIKE '%\"administrator\"%'")"
            ((siteurls > 0 && administrators > 0)) || complete=0
        fi
        if ((!complete)); then
            log 'incomplete installation: starting it again'
            # Not `db clean`: that loads WordPress, which cannot start on a half-installed database.
            wp db reset --yes >/dev/null
        fi
    fi
fi

log 'core install'
if ! wp core is-installed; then
    wp core install --title='Fixwell Home Services' --admin_user="$WP_ADMIN_USER" \
        --admin_password="$WP_ADMIN_PASSWORD" --admin_email="$WP_ADMIN_EMAIL" --skip-email >/dev/null
fi

# Checked before anything else changes: whoever completes the open installer first owns the site.
log 'administrator'
administrators="$(wp user list --role=administrator --field=user_login)"
if [[ "$administrators" != "$WP_ADMIN_USER" ]]; then
    unexpected="$(grep -vxF -- "$WP_ADMIN_USER" <<<"$administrators" | paste -sd ' ' -)" || true
    remedy="run 'make reset'"
    [[ "$immutable" != 1 ]] || remedy="run 'docker compose run --rm -T reset' on the server"
    die "'$WP_ADMIN_USER' must be the only administrator (unexpected: ${unexpected:-none}); $remedy"
fi
# The author archive answers by user ID, and by default it is named after the login.
wp user update "$WP_ADMIN_USER" --user_pass="$WP_ADMIN_PASSWORD" --user_email="$WP_ADMIN_EMAIL" \
    --display_name='Site Administrator' --user_nicename=site-administrator --skip-email >/dev/null

# The image fills only an empty volume, so a new tag or a background update leaves core off the pin.
log 'core version'
core_pin="$(awk '!/^[[:space:]]*#/ && NF { print $1; exit }' "$dir/core.txt")"
[[ -n "$core_pin" ]] || die 'core.txt names no version'
if [[ "$(wp core version)" != "$core_pin" ]]; then
    [[ "$immutable" != 1 ]] || mismatch "core.txt pins WordPress $core_pin, found $(wp core version)"
    # --force also allows a downgrade.
    wp core update --version="$core_pin" --force >/dev/null
fi
# On every run: an update interrupted before this step would otherwise never finish.
wp core update-db >/dev/null

log 'site address'
for option in home siteurl; do
    if [[ "$(wp option get "$option")" != "$WP_HOME" ]]; then
        wp option update "$option" "$WP_HOME" >/dev/null
    fi
done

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
    while read -r -u 3 slug version status || [[ -n "$slug" ]]; do
        installed=''
        if wp "$kind" is-installed "$slug"; then
            installed="$(wp "$kind" get "$slug" --field=version)"
        fi
        if [[ "$installed" != "$version" ]]; then
            [[ "$immutable" != 1 ]] || mismatch "$kind $slug is '${installed:-missing}', ${kind}s.txt pins $version"
            wp "$kind" install "$slug" --version="$version" --force >/dev/null
        fi
        case "$status" in
            parent)
                # Installed at its pin for a child theme; never activated itself.
                [[ "$kind" == theme ]] || die "status 'parent' is for themes only ($slug)"
                ;;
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
# Nothing beyond the manifests either, so the default content step below finds nothing to delete.
if [[ "$immutable" == 1 ]]; then
    plugins="$(wp plugin list --fields=name,status --format=csv |
        awk -F, 'NR > 1 && $2 != "must-use" && $2 != "dropin" { print $1 }')"
    themes="$(wp theme list --field=name)"
    for slug in $plugins; do
        [[ "$slug" == fixwell-connect ]] || grep -q "^$slug " "$dir/plugins.txt" || mismatch "plugin $slug is not in plugins.txt"
    done
    for slug in $themes; do
        [[ "$slug" == fixwell ]] || grep -q "^$slug " "$dir/themes.txt" || mismatch "theme $slug is not in themes.txt"
    done
fi
# The project's own theme, mounted from the repository.
wp theme is-active fixwell || wp theme activate fixwell >/dev/null
# The project's own plugin: not on wordpress.org, so not in plugins.txt. Its autoloader comes from
# Composer: `make deps` in development, the build of the image.
own_plugin=/var/www/html/wp-content/plugins/fixwell-connect
[[ -f "$own_plugin/fixwell-connect.php" ]] || die "the fixwell-connect plugin is missing from $own_plugin"
[[ -f "$own_plugin/vendor/autoload.php" ]] ||
    die "fixwell-connect has no vendor/autoload.php; run 'make deps' (the image build does it in production)"
wp plugin is-active fixwell-connect || wp plugin activate fixwell-connect >/dev/null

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
themes="$(wp theme list --field=name)"
for theme in $themes; do
    # WordPress ships the Twenty* themes and, from 7.2, Ipsum.
    if [[ ("$theme" == twenty* || "$theme" == ipsum) && "$theme" != "$active_theme" ]]; then
        wp theme delete "$theme" >/dev/null
    fi
done

log 'content author'
if ! wp user get "$author_login" --field=ID >/dev/null 2>&1; then
    # Nobody logs in as this account, so the password is thrown away.
    wp user create "$author_login" team@example.com --role=author --display_name='Fixwell Team' \
        --user_pass="$(head -c 32 /dev/urandom | base64)" --porcelain >/dev/null
fi
author="$(wp user get "$author_login" --field=ID)"

log 'pages and posts'
seed() { # type, slug, title, extra wp post create argument, [kind], [excerpt]
    local existing
    existing="$(post_id "$1" "$2")"
    if [[ -n "$existing" ]]; then
        if [[ "$(wp post get "$existing" --field=post_author)" != "$author" ]]; then
            # Saved as the administrator, so that WordPress does not filter HTML out of the content.
            wp post update "$existing" --post_author="$author" --user="$WP_ADMIN_USER" >/dev/null
        fi
        # Written only when it differs, so that a run with nothing to do leaves post_modified alone.
        if [[ -n "${6:-}" && "$(wp post get "$existing" --field=post_excerpt)" != "$6" ]]; then
            wp post update "$existing" --post_excerpt="$6" --user="$WP_ADMIN_USER" >/dev/null
        fi
        if [[ "$4" == --menu_order=* && "$(wp post get "$existing" --field=menu_order)" != "${4#*=}" ]]; then
            wp post update "$existing" "$4" --user="$WP_ADMIN_USER" >/dev/null
        fi
        return 0
    fi
    # An Elementor page gets its content from the elementor step below.
    local -a content=() excerpt=()
    [[ "${5:-}" == elementor ]] || content=("$dir/content/$1s/$2.html")
    [[ -z "${6:-}" ]] || excerpt=(--post_excerpt="$6")
    wp post create "${content[@]}" "${excerpt[@]}" --post_type="$1" --post_status=publish \
        --post_name="$2" --post_title="$3" --post_author="$author" "$4" >/dev/null
}
while IFS=$'\t' read -r -u 3 slug title order kind summary || [[ -n "$slug" ]]; do
    # The summary describes the page on search result cards.
    seed page "$slug" "$title" --menu_order="$order" "$kind" "$summary"
done 3<"$dir/content/pages.tsv"
while IFS=$'\t' read -r -u 3 slug title date || [[ -n "$slug" ]]; do
    seed post "$slug" "$title" --post_date="$date 09:00:00"
done 3<"$dir/content/posts.tsv"

# Before the ownership step: the library templates are created by the administrator.
log 'elementor'
# --user: without one Elementor refuses to save and WordPress filters the content.
wp eval-file "$dir/elementor/apply.php" --user="$WP_ADMIN_USER"

log 'content ownership'
# Plugins publish posts of their own (Elementor's default kit) as the first user, and any
# published post puts its author on the public users route.
types="$(wp post-type list --field=name | paste -sd, -)"
admin_id="$(wp user get "$WP_ADMIN_USER" --field=ID)"
owned="$(wp post list --post_type="$types" --post_status=publish --author="$admin_id" --format=ids)"
if [[ -n "$owned" ]]; then
    read -r -a owned_ids <<<"$owned"
    wp post update "${owned_ids[@]}" --post_author="$author" --user="$WP_ADMIN_USER" >/dev/null
fi

log 'front page and posts page'
home_id="$(post_id page home)"
wp option update page_on_front "$home_id" >/dev/null
wp option update show_on_front page >/dev/null
wp option update page_for_posts "$(post_id page advice)" >/dev/null

# Every menu holds the seeded pages, in the order of pages.tsv.
ensure_menu() { # menu name, theme location
    local menus items current slug title id object_id item_id position
    local page_ids=()
    menus="$(wp menu list --fields=slug --format=csv)"
    if ! grep -qx "$1" <<<"$menus"; then
        wp menu create "$1" >/dev/null
    fi
    # Every page is checked on its own, so a partly built menu is completed.
    items="$(wp menu item list "$1" --fields=object_id,db_id --format=csv)"
    while IFS=$'\t' read -r -u 3 slug title _ || [[ -n "$slug" ]]; do
        id="$(post_id page "$slug")"
        page_ids+=("$id")
        if ! grep -q "^$id," <<<"$items"; then
            wp menu item add-post "$1" "$id" --title="$title" >/dev/null
        fi
    done 3<"$dir/content/pages.tsv"

    # A re-added item lands at the end. Compare the order of our pages only, and write
    # menu_order directly: `menu item update --position` can misplace items after a deletion.
    items="$(wp menu item list "$1" --fields=object_id,db_id --format=csv)"
    current=''
    while IFS=, read -r object_id _; do
        [[ " ${page_ids[*]} " != *" $object_id "* ]] || current+="$object_id "
    done <<<"$items"
    if [[ "$current" != "${page_ids[*]} " ]]; then
        position=0
        for id in "${page_ids[@]}"; do
            position=$((position + 1))
            item_id="$(awk -F, -v id="$id" '$1 == id { print $2; exit }' <<<"$items")"
            wp post update "$item_id" --menu_order="$position" >/dev/null
        done
    fi

    locations="$(wp menu location list --format=csv)"
    grep -q "^$2," <<<"$locations" || die "the active theme has no $2 location"
    wp menu location assign "$1" "$2" >/dev/null
}

log 'menus'
# The header and footer locations are registered by Hello Elementor.
ensure_menu primary menu-1
ensure_menu footer menu-2

# So that the run log is never empty; does nothing when there are inquiries already. Not in the
# image, where the plugin's own receiver is not listening yet: see deploy/entrypoint.sh.
if [[ "$immutable" != 1 ]]; then
    log 'demo inquiries'
    wp fixwell demo seed
fi
