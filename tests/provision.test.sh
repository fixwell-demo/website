#!/usr/bin/env bash
# Asserts the provisioned state of the running stack, then that provisioning is
# idempotent and repairs a drifted plugin version. Needs `make up && make provision`.
set -euo pipefail
cd "$(dirname "$0")/.."

# Quiet progress keeps Compose's container messages out of the assertion list.
wpcli() { docker compose --progress quiet run --rm -T wpcli "$@"; }
wp() { wpcli wp "$@"; }
provision() { wpcli bash /provision/provision.sh; }

failures=0
ok() { printf 'ok   %s\n' "$1"; }
fail() { printf 'FAIL %s\n' "$1"; failures=$((failures + 1)); }
check() { # description, expected, actual
    if [[ "$2" == "$3" ]]; then ok "$1"; else fail "$1 (expected '$2', got '$3')"; fi
}

# One container start for every read-only fact, printed as key=value lines.
collect() {
    wp eval-file - <<'PHP'
<?php
require_once ABSPATH . 'wp-admin/includes/plugin.php';

$fact = static function ( $key, $value ) {
    echo $key, '=', $value, "\n";
};

$fact( 'core_version', get_bloginfo( 'version' ) );

foreach ( get_plugins() as $file => $data ) {
    $slug = '.' === dirname( $file ) ? basename( $file, '.php' ) : dirname( $file );
    $fact( "plugin.$slug.version", $data['Version'] );
    $fact( "plugin.$slug.status", is_plugin_active( $file ) ? 'active' : 'inactive' );
}
foreach ( wp_get_themes() as $slug => $theme ) {
    $fact( "theme.$slug.version", $theme->get( 'Version' ) );
    $fact( "theme.$slug.status", get_stylesheet() === $slug ? 'active' : 'inactive' );
}
foreach ( array( 'blog_public', 'permalink_structure', 'users_can_register', 'default_comment_status', 'show_on_front', 'page_on_front' ) as $option ) {
    $fact( "option.$option", get_option( $option ) );
}

$published = static function ( $type ) {
    return get_posts( array( 'post_type' => $type, 'post_status' => 'publish', 'numberposts' => -1 ) );
};
$pages = $published( 'page' );
$fact( 'page_count', count( $pages ) );
$fact( 'page_slugs', ' ' . implode( ' ', wp_list_pluck( $pages, 'post_name' ) ) . ' ' );
$fact( 'post_count', count( $published( 'post' ) ) );

$home = get_page_by_path( 'home' );
$fact( 'home_id', $home ? $home->ID : 'none' );

global $wpdb;
foreach ( array( 'post' => 'hello-world', 'page' => 'sample-page' ) as $type => $slug ) {
    $fact( "leftover.$slug", $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s AND post_name = %s", $type, $slug ) ) );
}

$fact( 'admin_login_exists', username_exists( 'admin' ) ? 'yes' : 'no' );
$fact( 'administrators', count( get_users( array( 'role' => 'administrator' ) ) ) );

$menu  = wp_get_nav_menu_object( 'primary' );
$items = $menu ? wp_get_nav_menu_items( $menu->term_id ) : array();
$fact( 'menu_items', count( $items ) );
$fact( 'menu_titles', implode( ',', wp_list_pluck( $items, 'title' ) ) );
$locations = get_nav_menu_locations();
$fact( 'menu_in_header', $menu && ( $locations['menu-1'] ?? 0 ) === $menu->term_id ? 'yes' : 'no' );
PHP
}

facts=''
fact() { sed -n "s/^$1=//p" <<<"$facts"; }

if wp core is-installed >/dev/null 2>&1; then ok 'WordPress is installed'; else fail 'WordPress is installed'; fi

facts="$(collect)" || fail 'site facts can be read'

version="$(fact core_version)"
if [[ "$version" == 7.2* ]]; then ok 'core version is 7.2'; else fail "core version is 7.2 (got '$version')"; fi

for kind in plugin theme; do
    while read -r slug want_version want_status || [[ -n "$slug" ]]; do
        check "$kind $slug version" "$want_version" "$(fact "$kind.$slug.version")"
        check "$kind $slug status" "$want_status" "$(fact "$kind.$slug.status")"
    done <"provision/${kind}s.txt"
done
check 'hello-elementor is the active theme' active "$(fact theme.hello-elementor.status)"

check 'search engines are discouraged' 0 "$(fact option.blog_public)"
check 'permalink structure' '/%postname%/' "$(fact option.permalink_structure)"
check 'registration is off' 0 "$(fact option.users_can_register)"
check 'comments are closed by default' closed "$(fact option.default_comment_status)"

for slug in home services about contact; do
    if [[ "$(fact page_slugs)" == *" $slug "* ]]; then ok "page $slug is published"; else fail "page $slug is published"; fi
done
check 'front page shows a page' page "$(fact option.show_on_front)"
home_id="$(fact home_id)"
check 'front page is home' "${home_id:-missing}" "$(fact option.page_on_front)"

check 'three published posts' 3 "$(fact post_count)"
check 'no hello-world post' 0 "$(fact leftover.hello-world)"
check 'no sample page' 0 "$(fact leftover.sample-page)"
for slug in hello akismet; do
    if [[ -n "$facts" && -z "$(fact "plugin.$slug.version")" ]]; then ok "plugin $slug is absent"; else fail "plugin $slug is absent"; fi
done

check 'no user named admin' no "$(fact admin_login_exists)"
check 'exactly one administrator' 1 "$(fact administrators)"
check 'primary menu has 4 items' 4 "$(fact menu_items)"
check 'primary menu is in the header' yes "$(fact menu_in_header)"

# Idempotency
counts() { printf 'pages=%s posts=%s menu_items=%s' "$(fact page_count)" "$(fact post_count)" "$(fact menu_items)"; }
before="$(counts)"
if output="$(provision 2>&1)"; then ok 'second run exits 0'; else fail 'second run exits 0'; printf '%s\n' "$output"; fi
facts="$(collect)" || fail 'site facts can be read after the second run'
# The non-empty guard keeps two failed reads from comparing as equal.
if [[ -n "$(fact page_count)" ]]; then check 'second run creates nothing' "$before" "$(counts)"; else fail 'second run creates nothing'; fi

# Partial menu: an item from the middle, so that re-adding it also has to restore the order.
item="$(wp menu item list primary --fields=db_id,title --format=csv | awk -F, '$2 == "Services" { print $1 }')" || item=''
if [[ -n "$item" ]] && wp menu item delete "$item" >/dev/null; then ok 'a menu item is removed'; else fail 'a menu item is removed'; fi
if output="$(provision 2>&1)"; then ok 'run after menu damage exits 0'; else fail 'run after menu damage exits 0'; printf '%s\n' "$output"; fi
facts="$(collect)" || fail 'site facts can be read after the menu run'
check 'menu is back to 4 items' 4 "$(fact menu_items)"
check 'menu order is restored' 'Home,Services,About,Contact' "$(fact menu_titles)"

# Version drift
drift_version=4.4.3
pinned_version="$(awk '$1 == "elementor" { print $2 }' provision/plugins.txt)"
if output="$(wp plugin install elementor --version="$drift_version" --force 2>&1)"; then
    check 'drift is in place' "$drift_version" "$(wp plugin get elementor --field=version)"
else
    fail 'drift is in place'
    printf '%s\n' "$output"
fi
if output="$(provision 2>&1)"; then ok 'run after drift exits 0'; else fail 'run after drift exits 0'; printf '%s\n' "$output"; fi
facts="$(collect)" || fail 'site facts can be read after the drift run'
check 'drifted plugin is back to the pinned version' "$pinned_version" "$(fact plugin.elementor.version)"
check 'drifted plugin is still active' active "$(fact plugin.elementor.status)"

if ((failures > 0)); then
    printf '%d assertion(s) failed\n' "$failures"
    exit 1
fi
printf 'all assertions passed\n'
