#!/usr/bin/env bash
# Asserts the provisioned state of the running stack, then that provisioning is
# idempotent and repairs drift (versions, address, admin account, menu). Needs `make up && make provision`.
# A provisioning run is the slow part, so independent damages are repaired by shared runs.
set -euo pipefail
cd "$(dirname "$0")/.."

# Quiet progress keeps Compose's container messages out of the assertion list.
# The stack is already up, and --no-deps skips waiting on its health checks at every start.
wpcli() { docker compose --progress quiet run --rm -T --no-deps wpcli "$@"; }
wp() { wpcli wp "$@"; }
provision() { wpcli bash /provision/provision.sh; }
# The pages whose Elementor template is committed in provision/elementor/templates.
template_slugs=(home services about contact)
file_hash() {
    if command -v sha256sum >/dev/null 2>&1; then sha256sum "$1"; else shasum -a 256 "$1"; fi | awk '{ print $1 }'
}
# Runs inside the container, where the expected password already is, so it is never read or printed here.
admin_password_matches() {
    # shellcheck disable=SC2016 # the container's shell expands these
    wpcli bash -c 'wp user check-password "$WP_ADMIN_USER" "$WP_ADMIN_PASSWORD" --url="$WP_HOME"' >/dev/null 2>&1
}

failures=0
ok() { printf 'ok   %s\n' "$1"; }
fail() { printf 'FAIL %s\n' "$1"; failures=$((failures + 1)); }
check() { # description, expected, actual
    if [[ "$2" == "$3" ]]; then ok "$1"; else fail "$1 (expected '$2', got '$3')"; fi
}
# Every provisioning run goes through here, to be counted. Not in a subshell: sets output and status.
runs=0
run() { # command
    runs=$((runs + 1))
    status=0
    output="$("$@" 2>&1)" || status=$?
}
# One run repairs several damages, and each of them asserts its exit status.
exits_zero() { # description...
    local description
    for description in "$@"; do
        if ((status == 0)); then ok "$description"; else fail "$description"; fi
    done
    ((status == 0)) || printf '%s\n' "$output"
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

$inquiries = get_posts( array( 'post_type' => 'fixwell_inquiry', 'post_status' => 'any', 'numberposts' => -1, 'fields' => 'ids' ) );
$fact( 'inquiry_count', count( $inquiries ) );
$runs = (array) get_option( 'fixwell_connect_runs', array() );
$fact( 'run_count', count( $runs ) );
$fact( 'run_results', implode( ' ', array_column( $runs, 'result' ) ) );

foreach ( get_plugins() as $file => $data ) {
    $slug = '.' === dirname( $file ) ? basename( $file, '.php' ) : dirname( $file );
    $fact( "plugin.$slug.version", $data['Version'] );
    $fact( "plugin.$slug.status", is_plugin_active( $file ) ? 'active' : 'inactive' );
}
foreach ( wp_get_themes() as $slug => $theme ) {
    $fact( "theme.$slug.version", $theme->get( 'Version' ) );
    $status = get_template() === $slug ? 'parent' : 'inactive';
    $fact( "theme.$slug.status", get_stylesheet() === $slug ? 'active' : $status );
}
$fact( 'stylesheet', get_stylesheet() );
$fact( 'template', get_template() );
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
$foreign = 0;
foreach ( array_merge( $pages, $published( 'post' ) ) as $item ) {
    $foreign += 'fixwell-team' === get_the_author_meta( 'user_login', $item->post_author ) ? 0 : 1;
}
$fact( 'foreign_authored', $foreign );
$fact( 'user_count', count( get_users() ) );

$home = get_page_by_path( 'home' );
$fact( 'home_id', $home ? $home->ID : 'none' );
$advice = get_page_by_path( 'advice' );
$fact( 'advice_id', $advice ? $advice->ID : 'none' );
$fact( 'option.page_for_posts', get_option( 'page_for_posts' ) );

global $wpdb;
foreach ( array( 'post' => 'hello-world', 'page' => 'sample-page' ) as $type => $slug ) {
    $fact( "leftover.$slug", $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type = %s AND post_name = %s", $type, $slug ) ) );
}

$fact( 'admin_login_exists', username_exists( 'admin' ) ? 'yes' : 'no' );
$fact( 'administrators', count( get_users( array( 'role' => 'administrator' ) ) ) );

foreach ( array( 'home', 'services', 'about', 'contact' ) as $slug ) {
    $page = get_page_by_path( $slug );
    $id   = $page ? $page->ID : 0;
    $fact( "elementor.$slug.edit_mode", get_post_meta( $id, '_elementor_edit_mode', true ) );
    $fact( "elementor.$slug.page_template", get_post_meta( $id, '_wp_page_template', true ) );
    $fact( "elementor.$slug.hash", get_post_meta( $id, '_fixwell_template_hash', true ) );
    $fact( "elementor.$slug.modified", $page ? $page->post_modified_gmt : '' );
}
foreach ( array( 'home', 'services', 'about', 'contact' ) as $slug ) {
    $copies = get_posts(
        array(
            'post_type'   => 'elementor_library',
            'post_status' => array_keys( get_post_stati() ),
            'numberposts' => -1,
            'orderby'     => 'ID',
            'order'       => 'ASC',
            'meta_key'    => '_fixwell_template_slug',
            'meta_value'  => $slug,
        )
    );
    $states = array_map(
        static function ( $item ) {
            return "$item->ID:$item->post_status";
        },
        $copies
    );
    $fact( "library.$slug", implode( ' ', $states ) );
}
$library = get_posts(
    array(
        'post_type'   => 'elementor_library',
        'post_status' => 'any',
        'numberposts' => -1,
        'meta_key'    => '_fixwell_template_slug',
    )
);
$fact( 'library_count', count( $library ) );
$slugs = array_map(
    static function ( $item ) {
        return get_post_meta( $item->ID, '_fixwell_template_slug', true );
    },
    $library
);
sort( $slugs );
$fact( 'library_slugs', implode( ' ', $slugs ) );
$kit_id = (int) get_option( 'elementor_active_kit' );
$kit    = get_post_meta( $kit_id, '_elementor_page_settings', true );
foreach ( (array) ( $kit['system_colors'] ?? array() ) as $color ) {
    $fact( 'kit.color.' . $color['_id'], $color['color'] );
}
$fact( 'kit.container_width', $kit['container_width']['size'] ?? '' );
$fact( 'google_fonts', class_exists( '\Elementor\Fonts' ) && ! \Elementor\Fonts::is_google_fonts_enabled() ? 'disabled' : 'enabled' );

foreach ( array( 'home', 'services', 'about', 'advice', 'contact' ) as $slug ) {
    $page = get_page_by_path( $slug );
    $fact( "excerpt.$slug", $page ? $page->post_excerpt : '' );
    $fact( "menu_order.$slug", $page ? $page->menu_order : '' );
}

$locations = get_nav_menu_locations();
foreach ( array( 'primary' => 'menu-1', 'footer' => 'menu-2' ) as $name => $location ) {
    $menu  = wp_get_nav_menu_object( $name );
    $items = $menu ? wp_get_nav_menu_items( $menu->term_id ) : array();
    $fact( "menu.$name.items", count( $items ) );
    $fact( "menu.$name.titles", implode( ',', wp_list_pluck( $items, 'title' ) ) );
    $fact( "menu.$name.assigned", $menu && ( $locations[ $location ] ?? 0 ) === $menu->term_id ? 'yes' : 'no' );
}
PHP
}

facts=''
fact() { sed -n "s/^$1=//p" <<<"$facts"; }

# The mock receiver of the development stack, which stands in for the automation project.
mock_port="$(sed -n 's/^MOCK_RECEIVER_PORT=//p' .env)"
mock="http://127.0.0.1:${mock_port:-8081}"
accepted_events() { curl --silent --fail --max-time 10 "$mock/received" | jq '.events | length'; }

if wp core is-installed >/dev/null 2>&1; then ok 'WordPress is installed'; else fail 'WordPress is installed'; fi

facts="$(collect)" || fail 'site facts can be read'

core_pin="$(awk '!/^[[:space:]]*#/ && NF { print $1; exit }' provision/core.txt)" || core_pin=''
check 'core version is the pinned one' "${core_pin:-missing}" "$(wp core version)"
# A release x.y.0 is tagged with the .0 but reports itself without it.
image_version="$(sed -n 's/^ *image: wordpress:\([0-9.]*\)-php.*/\1/p' compose.yml)"
check 'image tag and provision/core.txt name the same version' "${core_pin:-missing}" "${image_version%.0}"

for kind in plugin theme; do
    while read -r slug want_version want_status || [[ -n "$slug" ]]; do
        check "$kind $slug version" "$want_version" "$(fact "$kind.$slug.version")"
        check "$kind $slug status" "$want_status" "$(fact "$kind.$slug.status")"
    done <"provision/${kind}s.txt"
done
check 'fixwell is the active theme' fixwell "$(fact stylesheet)"
check 'fixwell-connect is active' active "$(fact plugin.fixwell-connect.status)"
for command in seed reset; do
    if wp cli has-command "fixwell demo $command" >/dev/null 2>&1; then ok "wp fixwell demo $command exists"; else fail "wp fixwell demo $command exists"; fi
done
check 'its parent is hello-elementor' hello-elementor "$(fact template)"
style_version="$(sed -n 's/^Version: *//p' wp-content/themes/fixwell/style.css 2>/dev/null)" || style_version=''
check 'fixwell version is the one in style.css' "${style_version:-missing}" "$(fact theme.fixwell.version)"

check 'search engines are discouraged' 0 "$(fact option.blog_public)"
check 'permalink structure' '/%postname%/' "$(fact option.permalink_structure)"
check 'registration is off' 0 "$(fact option.users_can_register)"
check 'comments are closed by default' closed "$(fact option.default_comment_status)"

for slug in home services about advice contact; do
    if [[ "$(fact page_slugs)" == *" $slug "* ]]; then ok "page $slug is published"; else fail "page $slug is published"; fi
done
check 'front page shows a page' page "$(fact option.show_on_front)"
home_id="$(fact home_id)"
check 'front page is home' "${home_id:-missing}" "$(fact option.page_on_front)"
advice_id="$(fact advice_id)"
check 'posts page is advice' "${advice_id:-missing}" "$(fact option.page_for_posts)"

check 'three published posts' 3 "$(fact post_count)"
check 'no hello-world post' 0 "$(fact leftover.hello-world)"
check 'no sample page' 0 "$(fact leftover.sample-page)"
for slug in hello akismet; do
    if [[ -n "$facts" && -z "$(fact "plugin.$slug.version")" ]]; then ok "plugin $slug is absent"; else fail "plugin $slug is absent"; fi
done

check 'no user named admin' no "$(fact admin_login_exists)"
check 'exactly one administrator' 1 "$(fact administrators)"
menu_order='Home,Services,About,Advice,Contact'
for menu in primary footer; do
    check "$menu menu has 5 items" 5 "$(fact "menu.$menu.items")"
    check "$menu menu is in order" "$menu_order" "$(fact "menu.$menu.titles")"
    check "$menu menu is in its location" yes "$(fact "menu.$menu.assigned")"
done
check 'published pages and posts are authored by fixwell-team' 0 "$(fact foreign_authored)"

home_url="$(wp option get home)"
admin_login="$(wp user list --role=administrator --field=user_login)"
users_json="$(curl --silent --show-error --fail --location "$home_url/wp-json/wp/v2/users")" || users_json=''
# The route lists every user who owns published content: only the content author may be there.
user_slugs="$(grep -o '"slug":"[^"]*"' <<<"$users_json" | sort -u | paste -sd ' ' -)" || user_slugs=''
check 'anonymous REST users route lists only the content author' '"slug":"fixwell-team"' "$user_slugs"
# An archive answers by ID even with nothing published, so its name must not be the login either.
admin_id="$(wp user get "$admin_login" --field=ID)"
for path in "/?author=$admin_id" "/author/$admin_login/"; do
    # No --fail: a 404 page is a good answer, as long as it does not name the login.
    page="$(curl --silent --show-error --location "$home_url$path")" || page=''
    if [[ -n "$admin_login" && "$page" == *'</html>'* && "$page" != *"$admin_login"* ]]; then
        ok "$path does not show the administrator login"
    else
        fail "$path does not show the administrator login"
    fi
done

# Page summaries, shown on search result cards.
check_summaries() {
    local slug summary
    while IFS=$'\t' read -r slug _ _ _ summary || [[ -n "$slug" ]]; do
        check "$slug page has its summary$1" "${summary:-missing}" "$(fact "excerpt.$slug")"
    done <provision/content/pages.tsv
}
check_summaries ''

# Elementor pages and kit
for slug in "${template_slugs[@]}"; do
    file="provision/elementor/templates/$slug.json"
    want_hash="$([[ -f "$file" ]] && file_hash "$file")" || want_hash=''
    check "$slug is built with Elementor" builder "$(fact "elementor.$slug.edit_mode")"
    check "$slug uses the full-width template" elementor_header_footer "$(fact "elementor.$slug.page_template")"
    check "$slug carries the hash of its template file" "${want_hash:-missing}" "$(fact "elementor.$slug.hash")"
done
check 'one library template per page' 4 "$(fact library_count)"
check 'library templates belong to the four pages' 'about contact home services' "$(fact library_slugs)"
check 'kit primary colour' '#0B6E6E' "$(fact kit.color.primary)"
check 'kit container width' 1140 "$(fact kit.container_width)"
check 'Google Fonts are disabled' disabled "$(fact google_fonts)"

for slug in "${template_slugs[@]}"; do
    # wp-admin's template import accepts library types only.
    check "$slug template file is importable as a page" 1 "$(grep -c '^    "type": "page"$' "provision/elementor/templates/$slug.json")"
done

# A failed export prints nothing to stdout, so it differs too.
for slug in "${template_slugs[@]}"; do
    if diff <(wp eval-file /provision/elementor/export.php "$slug") "provision/elementor/templates/$slug.json"; then
        ok "exporting $slug reproduces its template file"
    else
        fail "exporting $slug reproduces its template file"
    fi
done

modified() {
    local slug
    for slug in "${template_slugs[@]}"; do
        printf '%s=%s ' "$slug" "$(fact "elementor.$slug.modified")"
    done
}

# Idempotency
modified_before="$(modified)"
# post_modified has a resolution of one second.
sleep 1
counts() { printf 'pages=%s posts=%s menu_items=%s/%s users=%s inquiries=%s runs=%s' "$(fact page_count)" "$(fact post_count)" "$(fact menu.primary.items)" "$(fact menu.footer.items)" "$(fact user_count)" "$(fact inquiry_count)" "$(fact run_count)"; }
before="$(counts)"
events_before="$(accepted_events)" || events_before=''
run provision
exits_zero 'second run exits 0'
facts="$(collect)" || fail 'site facts can be read after the second run'
# The non-empty guard keeps two failed reads from comparing as equal.
if [[ -n "$(fact page_count)" ]]; then check 'second run creates nothing' "$before" "$(counts)"; else fail 'second run creates nothing'; fi
if [[ "$output" == *'elementor: 0 changes'* ]]; then ok 'second run changes nothing in Elementor'; else fail 'second run changes nothing in Elementor'; printf '%s\n' "$output"; fi
if [[ -n "$(fact elementor.home.modified)" ]]; then check 'second run does not save the pages again' "$modified_before" "$(modified)"; else fail 'second run does not save the pages again'; fi
check 'second run adds no library template' 4 "$(fact library_count)"
check 'second run sends nothing' "${events_before:-missing}" "$(accepted_events)"

# First shared repair run: the damages that need the network (plugin, theme and core reinstall),
# and the ones that would clash with the second run: a deleted hash (the page is saved again,
# while a stale hash asserts the same page is not) and a trashed library template (restored
# here, then duplicated there). No summary is drifted here, so only the re-apply can save home.

# Emptied, so that the repair run has to seed the demo data again.
if wp fixwell demo reset --yes >/dev/null && curl --silent --fail --max-time 10 --request DELETE "$mock/received" >/dev/null; then
    ok 'the demo data and the mock receiver are emptied'
else
    fail 'the demo data and the mock receiver are emptied'
fi

# A page without its hash is applied again.
home_modified="$(fact elementor.home.modified)"
home_hash="$(fact elementor.home.hash)"
if wp post meta delete "$(fact home_id)" _fixwell_template_hash >/dev/null; then ok 'the home template hash is removed'; else fail 'the home template hash is removed'; fi

# One library template per page, whatever happened to it.
original="$(fact library.about)"
original_id="${original%%:*}"
if wp eval "wp_trash_post( $original_id );" >/dev/null; then ok 'the about library template is trashed'; else fail 'the about library template is trashed'; fi

# Partial menu: an item from the middle, so that re-adding it also has to restore the order.
for menu in primary footer; do
    item="$(wp menu item list "$menu" --fields=db_id,title --format=csv | awk -F, '$2 == "Services" { print $1 }')" || item=''
    if [[ -n "$item" ]] && wp menu item delete "$item" >/dev/null; then ok "a $menu menu item is removed"; else fail "a $menu menu item is removed"; fi
done

# Version drift
drift_version=4.4.3
pinned_version="$(awk '$1 == "elementor" { print $2 }' provision/plugins.txt)"
if output="$(wp plugin install elementor --version="$drift_version" --force 2>&1)"; then
    check 'drift is in place' "$drift_version" "$(wp plugin get elementor --field=version)"
else
    fail 'drift is in place'
    printf '%s\n' "$output"
fi

# Parent theme drift: the child must stay active while the parent is put back.
parent_pin="$(awk '$1 == "hello-elementor" { print $2 }' provision/themes.txt)"
if output="$(wp theme install hello-elementor --version=3.5.1 --force 2>&1)"; then
    check 'parent drift is in place' 3.5.1 "$(wp theme get hello-elementor --field=version)"
else
    fail 'parent drift is in place'
    printf '%s\n' "$output"
fi

# Core drift: provisioning compares the version core reports, so changing that is enough.
# Last, so that the installs above do not run against a core that reports the wrong version.
# shellcheck disable=SC2016 # sed must see the dollar signs
if wpcli sed -i 's/^\$wp_version = .*/$wp_version = '"'7.1.5'"';/' wp-includes/version.php && [[ "$(wp core version)" == 7.1.5 ]]; then
    ok 'core drift is in place'
else
    fail 'core drift is in place'
fi

sleep 1
run provision
exits_zero 'run after removing the hash exits 0' 'run with a trashed library template exits 0' \
    'run after menu damage exits 0' 'run after drift exits 0' 'run after parent drift exits 0' \
    'run after core drift exits 0'
facts="$(collect)" || fail 'site facts can be read after the first repair run'
check 'the hash is back' "${home_hash:-missing}" "$(fact elementor.home.hash)"
if [[ -n "$home_modified" && "$(fact elementor.home.modified)" > "$home_modified" ]]; then ok 'the home page was saved again'; else fail 'the home page was saved again'; fi
check 're-applying adds no library template' 4 "$(fact library_count)"
check 'the trashed template is restored and nothing is added' "$original_id:publish" "$(fact library.about)"
for menu in primary footer; do
    check "$menu menu is back to 5 items" 5 "$(fact "menu.$menu.items")"
    check "$menu menu order is restored" "$menu_order" "$(fact "menu.$menu.titles")"
done
check 'drifted plugin is back to the pinned version' "$pinned_version" "$(fact plugin.elementor.version)"
check 'drifted plugin is still active' active "$(fact plugin.elementor.status)"
check 'drifted parent theme is back to the pinned version' "$parent_pin" "$(fact theme.hello-elementor.version)"
check 'fixwell is still the active theme' fixwell "$(fact stylesheet)"
check 'core is back to the pinned version' "${core_pin:-missing}" "$(wp core version)"

# The demo data that run seeded, and what the public sees of it.
check 'three demo inquiries are stored' 3 "$(fact inquiry_count)"
check 'the run log has three ok runs' 'ok ok ok' "$(fact run_results)"
received="$(curl --silent --fail --max-time 10 "$mock/received")" || received=''
# The receiver accepts nothing that is not signed with the shared secret.
check 'the mock receiver accepted three signed events' '3 0' "$(jq -r '[
    ([.events[] | select(.event.type == "inquiry.created"
        and (.headers["x-fixwell-signature"] | test("^sha256=[0-9a-f]{64}$")))] | length),
    (.refused | length)] | join(" ")' <<<"$received")"
runs_json="$(curl --silent --fail --max-time 30 "$home_url/wp-json/fixwell/v1/runs")" || runs_json=''
if jq -e '.skill == "wordpress-external-integration" and keys == ["runs", "skill"] and (.runs | length == 3) and
    all(.runs[]; keys == ["at", "duration_ms", "input", "output", "result"] and .result == "ok")' \
    <<<"$runs_json" >/dev/null; then
    ok 'GET /wp-json/fixwell/v1/runs answers in the hub shape'
else
    fail 'GET /wp-json/fixwell/v1/runs answers in the hub shape'
fi
unmasked=''
for value in 'Ines D.' 'Marlon T.' 'Petra V.' ines@ marlon@ petra@ 555-0142 555-0177 'NB1 4QF' 'NB3 9LD' \
    dripping sockets 'washing machine'; do
    [[ "$runs_json" != *"$value"* ]] || unmasked+="[$value]"
done
check 'the runs show no name, address, phone number or message' '' "$unmasked"

contact="$(curl --silent --fail --max-time 30 "$home_url/contact/")" || contact=''
for part in 'class="fx-form"' 'name="fixwell_nonce"' \
    for=\"fixwell-{name,email,phone,service,preferred_date,postcode,message,consent}\"; do
    if [[ "$contact" == *"$part"* ]]; then ok "contact page holds $part"; else fail "contact page holds $part"; fi
done
# Elementor caches what it renders; the form's token must not be cached, or every form would expire.
render_token() { grep -o 'name="fixwell_rendered" value="[^"]*"' <<<"$1"; }
sleep 1
again="$(curl --silent --fail --max-time 30 "$home_url/contact/")" || again=''
if [[ -n "$(render_token "$contact")" && -n "$(render_token "$again")" && "$(render_token "$contact")" != "$(render_token "$again")" ]]; then
    ok 'every view of the contact page renders the form anew'
else
    fail 'every view of the contact page renders the form anew'
fi

# An invalid template stops provisioning. The broken copy lives in the container only.
# shellcheck disable=SC2016 # the container's shell expands these
run wpcli bash -c 'set -e; d="$(mktemp -d)"; cp -r /provision/elementor/. "$d"; printf "{ \"content\": [" >"$d/templates/services.json"; FIXWELL_ELEMENTOR_DIR="$d" bash /provision/provision.sh'
if ((status == 0)); then
    fail 'an invalid template makes provisioning exit non-zero'
else
    ok 'an invalid template makes provisioning exit non-zero'
fi
if [[ "$output" == *services.json* ]]; then ok 'the error names the invalid template'; else fail 'the error names the invalid template'; printf '%s\n' "$output"; fi

# A widget Elementor does not know would be dropped by save(), so it is rejected before any write.
facts="$(collect)" || fail 'site facts can be read before the unknown-widget run'
home_modified="$(fact elementor.home.modified)"
home_hash="$(fact elementor.home.hash)"
# post_modified has a resolution of one second.
sleep 1
# shellcheck disable=SC2016 # the container's shell expands these
run wpcli bash -c 'set -e; d="$(mktemp -d)"; cp -r /provision/elementor/. "$d"; f="$d/templates/home.json"; sed -i "s/\"widgetType\": \"icon-list\"/\"widgetType\": \"fixwell-unknown\"/" "$f"; echo "broken-hash=$(sha256sum "$f" | cut -d " " -f 1)"; FIXWELL_ELEMENTOR_DIR="$d" bash /provision/provision.sh'
if ((status == 0)); then
    fail 'a template with an unknown widget makes provisioning exit non-zero'
else
    ok 'a template with an unknown widget makes provisioning exit non-zero'
fi
if [[ "$output" == *home.json* && "$output" == *fixwell-unknown* ]]; then ok 'the error names the file and the unknown widget'; else fail 'the error names the file and the unknown widget'; printf '%s\n' "$output"; fi
broken_hash="$(sed -n 's/^broken-hash=//p' <<<"$output")"
facts="$(collect)" || fail 'site facts can be read after the unknown-widget run'
if [[ -n "$broken_hash" && "$(fact elementor.home.hash)" != "$broken_hash" ]]; then ok 'the incomplete page is not recorded as applied'; else fail 'the incomplete page is not recorded as applied'; fi
check 'the home page keeps its recorded hash' "${home_hash:-missing}" "$(fact elementor.home.hash)"
check 'the home page is not written' "${home_modified:-missing}" "$(fact elementor.home.modified)"
if diff <(wp eval-file /provision/elementor/export.php home) provision/elementor/templates/home.json >/dev/null; then ok 'the home page is untouched'; else fail 'the home page is untouched'; fi

# Validation cannot foresee everything save() may drop, so what was stored is read back. Here a
# hook drops an element on the way in. This calls apply.php alone, not a provisioning run.
about_export="$(wp eval-file /provision/elementor/export.php about)" || about_export=''
about_modified="$(fact elementor.about.modified)"
if wp post meta delete "$(wp post list --post_type=page --post_name__in=about --post_status=publish --format=ids)" _fixwell_template_hash >/dev/null; then ok 'the about template hash is removed'; else fail 'the about template hash is removed'; fi
sleep 1
status=0
# shellcheck disable=SC2016 # PHP variables
output="$(wp --exec='WP_CLI::add_wp_hook( "elementor/document/save/data", function ( $data ) { if ( ! empty( $data["elements"] ) ) { array_pop( $data["elements"] ); } return $data; } );' \
    eval-file /provision/elementor/apply.php --user="$admin_login" 2>&1)" || status=$?
if ((status == 0)); then fail 'an incompletely stored page makes apply.php exit non-zero'; else ok 'an incompletely stored page makes apply.php exit non-zero'; fi
if [[ "$output" == *'about.json was not stored completely'* ]]; then ok 'the error names the incompletely stored template'; else fail 'the error names the incompletely stored template'; printf '%s\n' "$output"; fi
facts="$(collect)" || fail 'site facts can be read after the incomplete save'
if [[ -n "$about_export" && "$(wp eval-file /provision/elementor/export.php about)" == "$about_export" ]]; then ok 'the about page is restored'; else fail 'the about page is restored'; fi
check 'the restored page keeps its post_modified' "${about_modified:-missing}" "$(fact elementor.about.modified)"
if [[ -n "$facts" && -z "$(fact elementor.about.hash)" ]]; then ok 'the incomplete save is not recorded'; else fail 'the incomplete save is not recorded'; fi

run provision
exits_zero 'run from the committed templates afterwards exits 0'
facts="$(collect)" || fail 'site facts can be read after the restoring run'
check 'the home page carries the committed hash again' "$(file_hash provision/elementor/templates/home.json)" "$(fact elementor.home.hash)"
check 'the about page is applied again' "$(file_hash provision/elementor/templates/about.json)" "$(fact elementor.about.hash)"
if diff <(wp eval-file /provision/elementor/export.php home) provision/elementor/templates/home.json >/dev/null; then ok 'the home page is complete again'; else fail 'the home page is complete again'; fi

# An Elementor page without its template must not be seeded from HTML instead.
# shellcheck disable=SC2016 # the container's shell expands these
run wpcli bash -c 'set -e; d="$(mktemp -d)"; cp -r /provision/elementor/. "$d"; rm "$d/templates/contact.json"; FIXWELL_ELEMENTOR_DIR="$d" bash /provision/provision.sh'
if ((status == 0)); then
    fail 'a missing page template makes provisioning exit non-zero'
else
    ok 'a missing page template makes provisioning exit non-zero'
fi
if [[ "$output" == *contact.json* ]]; then ok 'the error names the missing template'; else fail 'the error names the missing template'; printf '%s\n' "$output"; fi

# Second shared repair run. None of these repairs may save the home page: its stale hash asserts
# that post_modified stays, so the summaries drift on two other pages.

# The same content under another recorded hash, as after an export of an editor change:
# only the hash is refreshed.
facts="$(collect)" || fail 'site facts can be read before the stale-hash run'
home_modified="$(fact elementor.home.modified)"
home_hash="$(fact elementor.home.hash)"
if wp post meta update "$(fact home_id)" _fixwell_template_hash stale >/dev/null; then ok 'the home template hash is stale'; else fail 'the home template hash is stale'; fi

if copy_id="$(wp post create --post_type=elementor_library --post_title=Copy --post_status=publish --porcelain)" && wp post meta add "$copy_id" _fixwell_template_slug about >/dev/null; then ok 'a second about library template is in place'; else fail 'a second about library template is in place'; fi
# Only templates this script marked are its own: one a person made, even under the same title, stays.
if hand_made_id="$(wp post create --post_type=elementor_library --post_title='Fixwell – About' --post_status=publish --porcelain)"; then ok 'a hand-made template with the same title is in place'; else fail 'a hand-made template with the same title is in place'; fi

# A changed summary is put back.
services_id="$(wp post list --post_type=page --post_name__in=services --post_status=publish --format=ids)"
if wp post update "$(fact advice_id)" --post_excerpt='changed' --user="$admin_login" >/dev/null &&
    wp post update "$services_id" --post_excerpt='changed' --user="$admin_login" >/dev/null; then
    ok 'summary drift is in place'
else
    fail 'summary drift is in place'
fi

# Page order drift, as on a site seeded before the Advice page took Contact's place.
contact_id="$(wp post list --post_type=page --post_name__in=contact --post_status=publish --format=ids)"
if wp post update "$contact_id" --menu_order=4 --user="$admin_login" >/dev/null; then
    ok 'page order drift is in place'
else
    fail 'page order drift is in place'
fi

# Author drift
about_id="$(wp post list --post_type=page --post_name__in=about --post_status=publish --format=ids)"
if wp post update "$about_id" --post_author="$(wp user get "$admin_login" --field=ID)" --user="$admin_login" >/dev/null; then
    ok 'author drift is in place'
else
    fail 'author drift is in place'
fi

# Admin password drift
if wp user update "$admin_login" --user_pass="drifted-$RANDOM$RANDOM" --skip-email >/dev/null && ! admin_password_matches; then
    ok 'password drift is in place'
else
    fail 'password drift is in place'
fi

# Site address drift. Last, so that the commands above run against the right address.
want_home="$(wpcli printenv WP_HOME)"
if wp option update home http://localhost:9999 >/dev/null && wp option update siteurl http://localhost:9999 >/dev/null; then
    ok 'address drift is in place'
else
    fail 'address drift is in place'
fi

sleep 1
run provision
exits_zero 'run with a stale hash exits 0' 'run with a duplicate library template exits 0' \
    'run after summary drift exits 0' 'run after author drift exits 0' \
    'run after password drift exits 0' 'run after address drift exits 0' \
    'run after page order drift exits 0'
facts="$(collect)" || fail 'site facts can be read after the second repair run'
check 'the stale hash is refreshed' "${home_hash:-missing}" "$(fact elementor.home.hash)"
check 'equal content is not saved again' "${home_modified:-missing}" "$(fact elementor.home.modified)"
check 'the duplicate is removed' "$original_id:publish" "$(fact library.about)"
check 'the hand-made template is left alone' publish "$(wp post get "${hand_made_id:-0}" --field=post_status 2>/dev/null)"
if wp post delete "${hand_made_id:-0}" --force >/dev/null; then ok 'the hand-made template is cleaned up'; else fail 'the hand-made template is cleaned up'; fi
check_summaries ' again'
while IFS=$'\t' read -r slug _ order _ || [[ -n "$slug" ]]; do
    check "$slug page has its menu order" "$order" "$(fact "menu_order.$slug")"
done <provision/content/pages.tsv
check 'seeded page is back to fixwell-team' 0 "$(fact foreign_authored)"
check 'home is back to WP_HOME' "$want_home" "$(wp option get home)"
check 'siteurl is back to WP_HOME' "$want_home" "$(wp option get siteurl)"
if admin_password_matches; then ok 'admin password is the one from the environment'; else fail 'admin password is the one from the environment'; fi
# Compared after the last run, which is the next one to get past the administrator check.
modified_before="$(modified)"
sleep 1

# An administrator that provisioning did not create
# Left behind, it would make every later provisioning run fail.
trap 'wp user delete intruder --yes >/dev/null 2>&1 || true' EXIT
if wp user create intruder intruder@example.com --role=administrator --porcelain >/dev/null; then
    ok 'a second administrator is in place'
else
    fail 'a second administrator is in place'
fi
run provision
if ((status == 0)); then fail 'run with a second administrator exits non-zero'; else ok 'run with a second administrator exits non-zero'; fi
if [[ "$output" == *intruder* ]]; then ok 'the error names the unexpected administrator'; else fail 'the error names the unexpected administrator'; printf '%s\n' "$output"; fi
if wp user delete intruder --yes >/dev/null; then ok 'the second administrator is removed'; else fail 'the second administrator is removed'; fi
trap - EXIT

# The last run, on the repaired site, is also the check that a follow-up changes nothing.
run provision
exits_zero 'run after removing it exits 0' 'run with correct summaries exits 0'
if ((status == 0)) && [[ "$output" == *'elementor: 0 changes'* ]]; then ok 'the run after that changes nothing in Elementor'; else fail 'the run after that changes nothing in Elementor'; printf '%s\n' "$output"; fi
facts="$(collect)" || fail 'site facts can be read after the last run'
if [[ -n "$(fact elementor.home.modified)" ]]; then check 'correct summaries do not save the pages again' "$modified_before" "$(modified)"; else fail 'correct summaries do not save the pages again'; fi
if [[ -n "$(fact elementor.about.modified)" ]]; then check 'the run after that does not save the pages again' "$modified_before" "$(modified)"; else fail 'the run after that does not save the pages again'; fi

printf 'provisioning runs: %d, elapsed: %d s\n' "$runs" "$SECONDS"
if ((failures > 0)); then
    printf '%d assertion(s) failed\n' "$failures"
    exit 1
fi
printf 'all assertions passed\n'
