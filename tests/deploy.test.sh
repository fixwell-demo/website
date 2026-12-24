#!/usr/bin/env bash
# Checks deploy/compose.yml against the server's rules, then starts the production image as its own
# project on http://localhost:8090 and checks the lockdown, a restart, a missing variable, the
# reset and the browser suite. Needs the image (`make image`) and `npm ci`. No secret is printed.
#
# Optional environment:
#   IMAGE_TAG               tag of the image to check (default: local)
#   FIXWELL_DEPLOY_CHECK    path of the server's fixwell-deploy script; its --check is run too
#   EDGE_SUBNET             subnet for the edge network, when it has to be created
#   COMPOSE_LOCAL_OVERRIDE  extra Compose file for this machine (network addresses); it may use
#                           ${FIXWELL_INTERNAL_SUBNET}, which differs for the second project
set -euo pipefail
cd "$(dirname "$0")/.."
repo="$PWD"

export IMAGE_TAG="${IMAGE_TAG:-local}"
unset FIXWELL_INTERNAL_SUBNET
image="ghcr.io/fixwell-demo/website:$IMAGE_TAG"
project=website-deploy
site=http://localhost:8090

tmp="$(mktemp -d)"
env_file="$tmp/main/.env"
created_edge=''
started=''

# The project directory holds the .env, as /opt/fixwell/website does on the server.
compose() { # project, directory, compose arguments...
    local name="$1" directory="$2"
    shift 2
    local files=(-f "$repo/deploy/compose.yml" -f "$repo/deploy/compose.ci.yml")
    [[ -z "${COMPOSE_LOCAL_OVERRIDE:-}" ]] || files+=(-f "$COMPOSE_LOCAL_OVERRIDE")
    docker compose --progress quiet -p "$name" --project-directory "$directory" "${files[@]}" "$@"
}
dc() { compose "$project" "$tmp/main" "$@"; }
dc_neg() { FIXWELL_INTERNAL_SUBNET=10.213.82.0/24 compose "$project-neg" "$tmp/neg" "$@"; }
in_site() { dc exec -T website "$@"; }
wp() { in_site wp --url="$site" "$@"; }

cleanup() {
    if [[ -n "$started" ]]; then
        dc_neg --profile '*' down -v --remove-orphans >/dev/null 2>&1 || true
        dc --profile '*' down -v --remove-orphans >/dev/null 2>&1 || true
    fi
    [[ -z "$created_edge" ]] || docker network rm edge >/dev/null 2>&1 || true
    rm -rf "$tmp"
}
trap cleanup EXIT

failures=0
ok() { printf 'ok   %s\n' "$1"; }
fail() {
    printf 'FAIL %s\n' "$1"
    failures=$((failures + 1))
}
check() { # description, expected, actual
    if [[ "$2" == "$3" ]]; then ok "$1"; else fail "$1 (expected '$2', got '$3')"; fi
}
assert() { # description, command...
    local description="$1"
    shift
    if "$@" >/dev/null 2>&1; then ok "$description"; else fail "$description"; fi
}
refute() { # description, command...
    local description="$1"
    shift
    if "$@" >/dev/null 2>&1; then fail "$description"; else ok "$description"; fi
}
# An HTTP status, or 000 when nothing answers.
status_of() { curl --silent --output /dev/null --max-time 30 --write-out '%{http_code}' "$@" || true; }
value_of() { sed -n "s/^$1=//p" "$env_file"; }
health_of() { docker inspect --format '{{.State.Health.Status}}' "$1" 2>/dev/null || echo gone; }
wait_healthy() { # container
    local deadline=$((SECONDS + 90))
    until [[ "$(health_of "$1")" == healthy ]]; do
        ((SECONDS < deadline)) || return 1
        sleep 2
    done
}
home_has_notice() {
    local body
    body="$(curl --silent --fail --max-time 30 "$site/")" && [[ "$body" == *fixwell-demo-notice* ]]
}

# --- the Compose file against the server's rules ---
mkdir -p "$tmp/static" "$tmp/main" "$tmp/neg"
: >"$tmp/static/.env"
model="$(docker compose -p website --project-directory "$tmp/static" -f deploy/compose.yml \
    --profile '*' config --format json --no-env-resolution 2>/dev/null)"
rule() { # description, jq expression that must be true
    assert "compose: $1" jq -e "$2" <<<"$model"
}
rule 'services are website, db and reset' '.services | keys == ["db", "reset", "website"]'
rule 'only website is on edge' '[.services | to_entries[] | select(.value.networks | has("edge")) | .key] == ["website"]'
rule 'no ports, build, cap_add or privileged' \
    '[.services[] | select(has("ports") or has("build") or has("cap_add") or has("privileged"))] == []'
rule 'only named volumes, no bind mount or Docker socket' \
    '[.services[].volumes // [] | .[] | select(.type != "volume" or (.source | contains("docker.sock")))] == []'
rule 'every service drops all capabilities' '[.services[] | select(.cap_drop != ["ALL"])] == []'
rule 'every service sets no-new-privileges' '[.services[] | select(.security_opt != ["no-new-privileges:true"])] == []'
rule 'every service runs as a non-root user' '[.services[] | select((.user // "") | test("^([1-9][0-9]*)(:[1-9][0-9]*)?$") | not)] == []'
rule 'every service has a memory limit' '[.services[] | select((.mem_limit // 0 | tonumber) <= 0)] == []'
rule 'every service has a read-only root' '[.services[] | select(.read_only != true)] == []'
rule 'website has a health check' '.services.website.healthcheck.test | length > 1'
# shellcheck disable=SC2016 # literal backticks in the router rule
rule 'website has exactly the six labels' '.services.website.labels == {
    "traefik.enable": "true",
    "traefik.docker.network": "edge",
    "traefik.http.routers.website.rule": "Host(`site.fixwelldemo.com`)",
    "traefik.http.routers.website.entrypoints": "websecure",
    "traefik.http.routers.website.tls": "true",
    "traefik.http.services.website.loadbalancer.server.port": "8080"
}'
rule 'no other service has labels' '[.services.db, .services.reset | select(has("labels"))] == []'
rule 'reset runs only with its profile' '.services.reset.profiles == ["reset"]'
rule 'the database gets no env_file' '.services.db | has("env_file") | not'
rule 'volumes are db and uploads' '.volumes | keys == ["db", "uploads"]'
rule 'networks are the external edge and internal' \
    '(.networks | keys == ["edge", "internal"]) and .networks.edge.external == true and (.networks.internal.external != true)'
if [[ -n "${FIXWELL_DEPLOY_CHECK:-}" ]]; then
    if policy="$(bash "$FIXWELL_DEPLOY_CHECK" --check website site.fixwelldemo.com <deploy/compose.yml 2>&1)"; then
        ok "compose: the server's policy check accepts the file"
    else
        fail "compose: the server's policy check accepts the file"
        printf '%s\n' "$policy"
    fi
fi

# --- the image ---
check 'image: runs as 33:33' 33:33 "$(docker image inspect --format '{{.Config.User}}' "$image")"
check 'image: no VOLUME that would keep old code' null "$(docker image inspect --format '{{json .Config.Volumes}}' "$image")"
refute 'image: no traefik label' grep -qi traefik <<<"$(docker image inspect --format '{{json .Config.Labels}}' "$image")"
refute 'image: no secret in its environment or history' grep -qiE '(PASSWORD|SECRET|SALT|TOKEN|_KEY)=' \
    <<<"$(docker image inspect --format '{{json .Config.Env}}' "$image") $(docker history --no-trunc --format '{{.CreatedBy}}' "$image")"
# shellcheck disable=SC2016 # expanded inside the container
assert 'image: no .env, .git, tests or unused page files' docker run --rm --network none --entrypoint bash "$image" -c '
    found="$(find /var/www /opt -name ".env*" -o -name .git -o -name "*.test.sh" -o -name "*.spec.ts" \
        -o -path "*/provision/content/pages/home.html" -o -path "*/provision/content/pages/services.html" \
        -o -path "*/provision/content/pages/about.html" -o -path "*/provision/content/pages/contact.html")" && [[ -z "$found" ]]'

# --- first start on an empty database ---
bin/make-env.sh --production "$env_file" >/dev/null
started=1
if ! docker network inspect edge >/dev/null 2>&1; then
    docker network create ${EDGE_SUBNET:+--subnet "$EDGE_SUBNET"} edge >/dev/null
    created_edge=1
fi
dc --profile '*' down -v --remove-orphans >/dev/null 2>&1
begin=$SECONDS
if dc up -d --wait --wait-timeout 240 >/dev/null 2>&1; then
    ok "start: healthy on an empty database ($((SECONDS - begin)) s)"
else
    fail 'start: healthy on an empty database'
    dc logs --no-color website db
    exit 1
fi
web="$(dc ps -q website)"

# --- what a visitor gets ---
home="$(curl --silent --max-time 30 "$site/")"
check 'http: / answers 200' 200 "$(status_of "$site/")"
assert 'http: / shows the demo notice' grep -q 'fixwell-demo-notice' <<<"$home"
assert 'http: / shows the Home heading' grep -q 'Home repairs done right, the first time' <<<"$home"
for path in wp-admin/install.php wp-admin/setup-config.php xmlrpc.php; do
    check "http: /$path is refused" 403 "$(status_of "$site/$path")"
done
# shellcheck disable=SC2016 # expanded inside the container
in_site sh -c 'echo "<?php echo 6 * 7;" > /var/www/html/wp-content/uploads/probe.php'
check 'http: PHP in uploads is not run' 403 "$(status_of "$site/wp-content/uploads/probe.php")"
in_site rm /var/www/html/wp-content/uploads/probe.php
check 'http: uploads has no listing' 403 "$(status_of "$site/wp-content/uploads/")"
check 'http: /wp-login.php answers 200' 200 "$(status_of "$site/wp-login.php")"
check 'http: a permalink answers 200' 200 "$(status_of "$site/services/")"
headers="$(curl --silent --head --max-time 30 "$site/" | tr -d '\r')"
refute 'http: no X-Powered-By header' grep -qi '^x-powered-by:' <<<"$headers"
check 'http: Server header names no version' 'Server: Apache' "$(grep -i '^server:' <<<"$headers")"
refute 'http: error pages name no version' grep -qE 'Apache/[0-9]|<address>' <<<"$(curl --silent "$site/xmlrpc.php")"
# www.w3.org is an XML namespace and api.w.org a link relation: neither is fetched.
foreign="$(grep -oE '(https?:)?(\\/\\/|//)[A-Za-z0-9.-]+(:[0-9]+)?' <<<"$home" | sed 's/\\//g' |
    grep -vxE '(https?:)?//localhost:8090|http://www\.w3\.org|https://api\.w\.org' | sort -u | paste -sd ' ' -)" || true
check 'http: the home page refers to no other host' '' "$foreign"

# --- the containers ---
# shellcheck disable=SC2016 # expanded inside the container
process_facts='cat /proc/[0-9]*/status 2>/dev/null | awk "/^(Uid|CapEff|NoNewPrivs):/ { print \$1 \$2 }" | sort -u | paste -sd " " -'
check 'website: every process is uid 33, without capabilities or new privileges' \
    'CapEff:0000000000000000 NoNewPrivs:1 Uid:33' "$(in_site sh -c "$process_facts")"
check 'db: every process is uid 999, without capabilities or new privileges' \
    'CapEff:0000000000000000 NoNewPrivs:1 Uid:999' "$(dc exec -T db sh -c "$process_facts")"
check 'website: root file system is read-only' true "$(docker inspect --format '{{.HostConfig.ReadonlyRootfs}}' "$web")"
assert 'website: plugins cannot be written' grep -q 'Read-only file system' \
    <<<"$(in_site touch /var/www/html/wp-content/plugins/probe 2>&1 || true)"
assert 'website: uploads can be written' in_site sh -c \
    'touch /var/www/html/wp-content/uploads/probe && rm /var/www/html/wp-content/uploads/probe'

manifest() { awk '!/^[[:space:]]*#/ && NF { print $1, $2 }' "$@" | sort | paste -sd ';' -; }
installed() { # kind, slug to leave out
    wp "$1" list --fields=name,version,status --format=csv |
        awk -F, -v skip="$2" 'NR > 1 && $1 != skip && $3 != "must-use" && $3 != "dropin" { print $1, $2 }' |
        sort | paste -sd ';' -
}
check 'versions: core' "$(awk '!/^[[:space:]]*#/ && NF { print $1; exit }' provision/core.txt)" "$(wp core version)"
check 'versions: plugins are exactly the manifest' "$(manifest provision/plugins.txt)" "$(installed plugin '')"
check 'versions: themes are exactly the manifest' "$(manifest provision/themes.txt)" "$(installed theme fixwell)"
check 'fixwell is the active theme' fixwell "$(wp theme list --status=active --field=name)"
check 'home address is the one of this stack' "$site" "$(wp option get home)"
administrator_is_configured() { # description
    check "$1: exactly the configured administrator" "$(value_of WP_ADMIN_USER)" \
        "$(wp user list --role=administrator --field=user_login)"
    # The container already holds the password; it is never read or printed here.
    # shellcheck disable=SC2016 # expanded inside the container
    assert "$1: the configured password works" in_site sh -c \
        'wp user check-password "$WP_ADMIN_USER" "$WP_ADMIN_PASSWORD" --url="$WP_HOME"'
}
administrator_is_configured start

# Signed in, so that the dashboard also runs on the read-only file system.
printf '%s' "$(value_of WP_ADMIN_PASSWORD)" >"$tmp/password"
curl --silent --output /dev/null --max-time 60 --cookie-jar "$tmp/cookies" \
    --cookie 'wordpress_test_cookie=WP%20Cookie%20check' \
    --data-urlencode "log=$(value_of WP_ADMIN_USER)" --data-urlencode "pwd@$tmp/password" \
    "$site/wp-login.php" || true
check 'admin: the dashboard loads after signing in' 200 "$(status_of --cookie "$tmp/cookies" "$site/wp-admin/")"

# Elementor writes its CSS again, inside uploads.
assert 'elementor: CSS can be flushed' wp elementor flush-css
status_of "$site/" >/dev/null
assert 'elementor: CSS is written again by a page view' in_site sh -c \
    'ls /var/www/html/wp-content/uploads/elementor/css/post-*.css'

# wp-config fails closed by itself too, when something starts Apache without the entrypoint.
guard="$(dc run -d --no-deps -e WORDPRESS_AUTH_KEY=too-short --entrypoint apache2-foreground website 2>/dev/null | tail -1)"
code=000
for _ in 1 2 3 4 5 6 7 8 9 10; do
    code="$(docker exec "$guard" curl --silent --output /dev/null --write-out '%{http_code}' http://127.0.0.1:8080/ || true)"
    [[ "$code" == 000 ]] || break
    sleep 1
done
check 'wp-config: a short salt answers 500' 500 "$code"
assert 'wp-config: the log names the variable' grep -q 'WORDPRESS_AUTH_KEY is missing or shorter' <<<"$(docker logs "$guard" 2>&1)"
refute 'wp-config: the log does not print the value' grep -q 'too-short' <<<"$(docker logs "$guard" 2>&1)"
docker rm -f "$guard" >/dev/null

# Immutable mode stops when the image and the manifests differ. Tried on edited copies of them.
refused_with() { # description, file, sed expression, expected message
    local output
    # shellcheck disable=SC2016 # expanded inside the container
    if output="$(in_site bash -c 'rm -rf /tmp/drift && cp -r /opt/fixwell/provision /tmp/drift &&
        sed -i "$2" "/tmp/drift/$1" && FIXWELL_IMMUTABLE=1 bash /tmp/drift/provision.sh' _ "$2" "$3" 2>&1)"; then
        fail "$1 (provisioning succeeded)"
    else
        assert "$1" grep -qF "image does not match the manifest: $4" <<<"$output"
    fi
}
refused_with 'mismatch: another core version' core.txt 's/^7.*/1.0/' 'core.txt pins WordPress 1.0'
refused_with 'mismatch: another plugin version' plugins.txt 's/^\(elementor\) [^ ]*/\1 0.0.1/' 'plugin elementor is'
refused_with 'mismatch: a plugin the manifest does not name' plugins.txt '/^woocommerce /d' \
    'plugin woocommerce is not in plugins.txt'
in_site rm -rf /tmp/drift

# --- restart on a provisioned database ---
count_posts() { wp post list --post_type=post,page,elementor_library,nav_menu_item --post_status=any --format=count; }
before="$(count_posts)"
dc restart website >/dev/null 2>&1
begin=$SECONDS
if dc up -d --wait --wait-timeout 180 >/dev/null 2>&1; then
    ok "restart: healthy again ($((SECONDS - begin)) s)"
else
    fail 'restart: healthy again'
fi
check 'restart: post count unchanged' "$before" "$(count_posts)"
assert 'restart: provisioning changed nothing in Elementor' grep -q 'elementor: 0 changes' <<<"$(dc logs website 2>&1)"

# --- reset ---
marker="$(wp post create --post_type=post --post_status=publish --post_title='Marker' --post_name=deploy-marker --porcelain)"
in_site touch /var/www/html/wp-content/uploads/deploy-marker.txt
assert 'reset: the marker post exists' test -n "$marker"
marker_posts() { wp post list --post_type=post --post_name__in=deploy-marker --post_status=any --format=count; }
refute 'reset: refuses to start without a salt' dc run --rm -T -e WORDPRESS_AUTH_KEY= reset
check 'reset: a refused run dropped nothing' 1 "$(marker_posts)"
begin=$SECONDS
if output="$(dc run --rm -T reset 2>&1)"; then
    ok "reset: exits 0 ($((SECONDS - begin)) s)"
else
    fail 'reset: exits 0'
    printf '%s\n' "$output"
fi
check 'reset: the marker post is gone' 0 "$(marker_posts)"
refute 'reset: the marker file is gone' in_site test -e /var/www/html/wp-content/uploads/deploy-marker.txt
assert 'reset: the site is healthy' wait_healthy "$web"
check 'reset: / answers 200' 200 "$(status_of "$site/")"
assert 'reset: / shows the demo notice' home_has_notice
administrator_is_configured reset

# --- the browser suite against the image ---
if WP_HOME="$site" npx playwright test; then
    ok 'browser: the Playwright suite passes'
else
    fail 'browser: the Playwright suite passes'
fi

logs="$(dc logs website 2>&1)"
refute 'logs: no write refused and no PHP error' grep -qE 'Read-only file system|Permission denied|PHP (Warning|Fatal|Parse)' <<<"$logs"
printf '%s\n' "$logs" >"$tmp/logs"
for name in WORDPRESS_DB_PASSWORD WP_ADMIN_PASSWORD WORDPRESS_AUTH_KEY WORDPRESS_NONCE_SALT; do
    printf '%s\n' "$(value_of "$name")" >>"$tmp/secrets"
done
refute 'logs: no secret' grep -qFf "$tmp/secrets" "$tmp/logs"
check 'website: never restarted or out of memory' '0 false' \
    "$(docker inspect --format '{{.RestartCount}} {{.State.OOMKilled}}' "$web")"

# --- a missing variable ---
# Port 8090 is needed, so the first project goes away before this one starts.
dc --profile '*' down -v --remove-orphans >/dev/null 2>&1
grep -v '^WORDPRESS_NONCE_SALT=' "$env_file" >"$tmp/neg/.env"
refute 'missing salt: the stack does not become healthy' dc_neg up -d --wait --wait-timeout 45
neg="$(dc_neg ps -aq website)"
refute 'missing salt: the website is not healthy' test "$(health_of "$neg")" = healthy
refute 'missing salt: nothing answers 200' test "$(status_of "$site/")" = 200
assert 'missing salt: the log names the variable' grep -q 'missing or too short: WORDPRESS_NONCE_SALT' \
    <<<"$(dc_neg logs website 2>&1)"

if ((failures > 0)); then
    echo "$failures check(s) failed"
    exit 1
fi
echo "all checks passed"
