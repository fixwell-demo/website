#!/usr/bin/env bash
# Checks deploy/compose.yml against the server's rules, then starts the production image as its own
# project on http://localhost:8090 and checks the lockdown, traffic, repair of a broken install, a
# restart, the reset and the browser suite; then an incomplete .env, an interrupted database
# initialisation and the https settings of the server, each as a further project. Needs the image
# (`make image`) and `npm ci`. No secret is printed.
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
    local files=(-f "$repo/deploy/compose.yml")
    [[ -n "${without_ci:-}" ]] || files+=(-f "$repo/deploy/compose.ci.yml")
    [[ -z "${COMPOSE_LOCAL_OVERRIDE:-}" ]] || files+=(-f "$COMPOSE_LOCAL_OVERRIDE")
    docker compose --progress quiet -p "$name" --project-directory "$directory" "${files[@]}" "$@"
}
dc() { compose "$project" "$tmp/main" "$@"; }
dc_neg() { FIXWELL_INTERNAL_SUBNET=10.213.82.0/24 compose "$project-neg" "$tmp/neg" "$@"; }
# The database alone, and the stack exactly as the server runs it (https, no published port).
dc_db() { FIXWELL_INTERNAL_SUBNET=10.213.83.0/24 compose "$project-db" "$tmp/db" "$@"; }
dc_https() { without_ci=1 FIXWELL_INTERNAL_SUBNET=10.213.83.0/24 compose "$project-https" "$tmp/https" "$@"; }
in_site() { dc exec -T website "$@"; }
wp() { in_site wp --url="$site" "$@"; }

cleanup() {
    if [[ -n "$started" ]]; then
        local stack
        for stack in dc_https dc_db dc_neg dc; do
            "$stack" --profile '*' down -v --remove-orphans >/dev/null 2>&1 || true
        done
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
wait_until() { # command...
    local deadline=$((SECONDS + ${wait_seconds:-60}))
    until "$@" >/dev/null 2>&1; do
        ((SECONDS < deadline)) || return 1
        sleep 1
    done
}
# Read anew at every call, so it can be waited for.
website_logged() { grep -qF "$1" <<<"$(dc logs website 2>&1)"; }
runs_json() { curl --silent --fail --max-time 30 "$site/wp-json/fixwell/v1/runs"; }
# "<count> <result> …" of the public run log, e.g. "3 ok ok ok".
run_results() { runs_json | jq -r '[(.runs | length), .runs[].result] | map(tostring) | join(" ")'; }
runs_are() { [[ "$(run_results)" == "$1" ]]; }
# Fills and sends the contact form as a browser would; prints where it is redirected to.
submit_inquiry() { # phone, message
    local page
    page="$(curl --silent --fail --max-time 30 "$site/contact/")" || return 1
    hidden() { sed -n "s/.*name=\"$1\" value=\"\([^\"]*\)\".*/\1/p" <<<"$page" | head -n 1; }
    # What arrives sooner than a person could fill the form is dropped.
    sleep 3
    curl --silent --output /dev/null --max-time 30 --write-out '%{redirect_url}' \
        --data-urlencode action=fixwell_inquiry \
        --data-urlencode "fixwell_nonce=$(hidden fixwell_nonce)" \
        --data-urlencode "fixwell_rendered=$(hidden fixwell_rendered)" \
        --data-urlencode "page_url=$(hidden page_url)" \
        --data-urlencode 'name=Ines D.' --data-urlencode 'email=ines@example.com' \
        --data-urlencode "phone=$1" --data-urlencode service=plumbing \
        --data-urlencode "message=$2" --data-urlencode consent=yes \
        "$site/wp-admin/admin-post.php"
}
wait_healthy() { # container
    local deadline=$((SECONDS + 90))
    until [[ "$(health_of "$1")" == healthy ]]; do
        ((SECONDS < deadline)) || return 1
        sleep 2
    done
}
# Every value of the generated env file, and a password the database might print, are blanked out.
mask() {
    awk -v envfile="$env_file" '
        BEGIN {
            while ((getline line < envfile) > 0) {
                value = substr(line, index(line, "=") + 1)
                if (value != "") values[value] = 1
            }
        }
        {
            for (value in values)
                while ((at = index($0, value)))
                    $0 = substr($0, 1, at - 1) "***" substr($0, at + length(value))
            sub(/GENERATED ROOT PASSWORD:.*/, "GENERATED ROOT PASSWORD: ***")
            print
        }'
}
# What a failed start needs, with nothing secret in it: this output lands in a public CI log.
diagnose() { # compose function
    local container
    for container in $("$1" ps -aq 2>/dev/null); do
        docker inspect --format '{{.Name}}: status={{.State.Status}} exit={{.State.ExitCode}} oom={{.State.OOMKilled}} restarts={{.RestartCount}}{{if .State.Health}} health={{.State.Health.Status}}{{range .State.Health.Log}} [{{.ExitCode}}] {{.Output}}{{end}}{{end}}' "$container" | mask
        docker logs "$container" 2>&1 | tail -n 60 | mask
    done
}
# The passwords and salts, one per line, for grep -f.
write_secrets() {
    local name
    for name in WORDPRESS_DB_PASSWORD WP_ADMIN_PASSWORD \
        WORDPRESS_{AUTH,SECURE_AUTH,LOGGED_IN,NONCE}_{KEY,SALT} FIXWELL_WEBHOOK_SECRET; do
        value_of "$name"
    done >"$tmp/secrets"
}
logs_are_clean() { # description, text
    printf '%s\n' "$2" >"$tmp/logs"
    refute "$1: no secret" grep -qFf "$tmp/secrets" "$tmp/logs"
    refute "$1: no generated root password" grep -q 'GENERATED ROOT PASSWORD' "$tmp/logs"
}
home_has_notice() {
    local body
    body="$(curl --silent --fail --max-time 30 "$site/")" && [[ "$body" == *fixwell-demo-notice* ]]
}

# --- the Compose file against the server's rules ---
mkdir -p "$tmp/static" "$tmp/main" "$tmp/neg" "$tmp/db" "$tmp/https"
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
rule 'events go to the built-in receiver unless .env names another' \
    '.services.website.environment.FIXWELL_WEBHOOK_URL == "http://127.0.0.1:8080/wp-json/fixwell/v1/demo-receiver"
    and .services.reset.environment.FIXWELL_WEBHOOK_URL == "http://website:8080/wp-json/fixwell/v1/demo-receiver"'
rule 'the webhook secret is not in the file' \
    '[.services[].environment // {} | keys[] | select(. == "FIXWELL_WEBHOOK_SECRET")] == []'
rule 'the server raises no submission limit' \
    '[.services[].environment // {} | keys[] | select(startswith("FIXWELL_LIMIT_"))] == []'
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
# shellcheck disable=SC2016 # expanded inside the container
assert 'image: the plugin has its autoloader, and no tests or PHPUnit' docker run --rm --network none --entrypoint bash "$image" -c '
    plugin=/var/www/html/wp-content/plugins/fixwell-connect
    [[ -f "$plugin/vendor/autoload.php" && ! -e "$plugin/tests" && ! -e "$plugin/phpunit.xml.dist" ]] &&
        found="$(find /var/www /opt -iname "*phpunit*")" && [[ -z "$found" ]]'

# --- first start on an empty database ---
bin/make-env.sh --production "$env_file" >/dev/null
write_secrets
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
    diagnose dc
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
# Other spellings of the refused addresses, and other names PHP code goes by.
for path in wp-admin/install.php/x 'wp-admin/%69nstall.php' //wp-admin/install.php //xmlrpc.php; do
    check "http: /$path is refused" 403 "$(status_of --path-as-is "$site/$path")"
done
for name in probe.phtml probe.phar probe.php.jpg; do
    # shellcheck disable=SC2016 # expanded inside the container
    in_site sh -c 'echo "<?php echo \"fixwell-\" . \"ran\";" > "/var/www/html/wp-content/uploads/$1"' _ "$name"
    refute "http: $name in uploads is not run" grep -q 'fixwell-ran' <<<"$(curl --silent --max-time 30 "$site/wp-content/uploads/$name")"
    in_site rm "/var/www/html/wp-content/uploads/$name"
done
for path in readme.html wp-content/plugins/elementor/readme.txt; do
    assert "http: /$path exists" in_site test -f "/var/www/html/$path"
    check "http: /$path is refused" 403 "$(status_of "$site/$path")"
done
headers="$(curl --silent --head --max-time 30 "$site/" | tr -d '\r')"
refute 'http: no X-Powered-By header' grep -qi '^x-powered-by:' <<<"$headers"
check 'http: Server header names no version' 'Server: Apache' "$(grep -i '^server:' <<<"$headers")"
refute 'http: error pages name no version' grep -qE 'Apache/[0-9]|<address>' <<<"$(curl --silent "$site/xmlrpc.php")"
# www.w3.org is an XML namespace and api.w.org a link relation: neither is fetched.
foreign="$(grep -oE '(https?:)?(\\/\\/|//)[A-Za-z0-9.-]+(:[0-9]+)?' <<<"$home" | sed 's/\\//g' |
    grep -vxE '(https?:)?//localhost:8090|http://www\.w3\.org|https://api\.w\.org' | sort -u | paste -sd ' ' -)" || true
check 'http: the home page refers to no other host' '' "$foreign"

# --- the plugin ---
# The inquiries are seeded in the background, once the site serves.
assert 'runs: three demo deliveries through the built-in receiver' wait_until runs_are '3 ok ok ok'
assert 'runs: the start says that it seeded' wait_until website_logged \
    'entrypoint: demo seed: Success: Three inquiries stored'
assert 'cron: the start says that it runs what is due' wait_until website_logged \
    'entrypoint: scheduled tasks: running every 60 s'
check "cron: WordPress's own scheduler is off" true "$(wp eval 'echo DISABLE_WP_CRON ? "true" : "false";')"
runs="$(runs_json)" || runs=''
assert 'runs: the shape the hub reads' jq -e '.skill == "wordpress-external-integration" and keys == ["runs", "skill"]
    and all(.runs[]; keys == ["at", "duration_ms", "input", "output", "result"])' <<<"$runs"
assert 'runs: readable from the hub' grep -qi '^access-control-allow-origin: https://fixwelldemo.com' \
    <<<"$(curl --silent --head --request GET --header 'Origin: https://elsewhere.example' "$site/wp-json/fixwell/v1/runs" | tr -d '\r')"
printf '%s\n' "$runs" >"$tmp/runs"
refute 'runs: no secret' grep -qFf "$tmp/secrets" "$tmp/runs"
refute 'runs: no unmasked seed value' grep -qE \
    'Ines D\.|Marlon T\.|Petra V\.|(ines|marlon|petra)@|555-01(42|77)|NB1 4QF|NB3 9LD|dripping|sockets|washing machine' "$tmp/runs"
check 'receiver: an unsigned event is refused' 401 \
    "$(status_of --header 'Content-Type: application/json' --data '{}' "$site/wp-json/fixwell/v1/demo-receiver")"
location="$(submit_inquiry 555-0199 'Sent by the image test.')" || location=''
assert 'form: a submission is accepted' grep -q 'fixwell_inquiry=sent' <<<"$location"
check 'form: it is delivered' '4 ok ok ok ok' "$(run_results)"
assert 'form: the new run is that submission' jq -e '.runs[0].input | contains("phone=***99")' <<<"$(runs_json)"
check 'form: it is stored' 4 "$(wp post list --post_type=fixwell_inquiry --post_status=any --format=count)"

# --- the containers ---
# shellcheck disable=SC2016 # expanded inside the container
process_facts='cat /proc/[0-9]*/status 2>/dev/null | awk "/^(Uid|CapEff|NoNewPrivs):/ { print \$1 \$2 }" | sort -u | paste -sd " " -'
check 'website: every process is uid 33, without capabilities or new privileges' \
    'CapEff:0000000000000000 NoNewPrivs:1 Uid:33' "$(in_site sh -c "$process_facts")"
check 'db: every process is uid 999, without capabilities or new privileges' \
    'CapEff:0000000000000000 NoNewPrivs:1 Uid:999' "$(dc exec -T db sh -c "$process_facts")"
environment="$(in_site sh -c 'tr "\000" "\n" </proc/1/environ' | cut -d= -f1)"
assert 'website: the environment of Apache is readable' grep -qx WORDPRESS_DB_NAME <<<"$environment"
refute 'website: Apache does not hold the administrator variables' grep -q '^WP_ADMIN_' <<<"$environment"
# The health check as configured, with a curl that reports what it is handed.
mapfile -t probe < <(docker inspect --format '{{json .Config.Healthcheck.Test}}' "$web" | jq -r '.[1:][]')
# shellcheck disable=SC2016 # expanded inside the container
check 'website: the health check works without the administrator variables' 'admin=0' "$(in_site bash -c '
    curl() { echo "admin=$(env | grep -c "^WP_ADMIN_")" >&2; command curl "$@"; }
    export -f curl
    "$@"' _ "${probe[@]}" 2>&1)"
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
# The project's own plugin is in the repository, like the child theme, and not in the manifest.
check 'versions: plugins are exactly the manifest' "$(manifest provision/plugins.txt)" "$(installed plugin fixwell-connect)"
assert 'fixwell-connect is active' wp plugin is-active fixwell-connect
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

# --- ordinary concurrent traffic ---
# Twenty clients holding a connection and fetching a file each second, ten loading pages.
load() {
    node - "$site" <<'JS'
const http = require('node:http');
const base = process.argv[2];
const end = Date.now() + 30000;
let good = 0;
const bad = [];
const get = (path, agent) =>
  new Promise((resolve) => {
    const failed = (error) => {
      bad.push(`${error.code || error.message} ${path}`);
      resolve();
    };
    const request = http.get(base + path, { agent, timeout: 60000 }, (response) => {
      response.resume();
      response.on('error', failed);
      response.on('end', () => {
        if (response.statusCode === 200) good += 1;
        else bad.push(`${response.statusCode} ${path}`);
        resolve();
      });
    });
    request.on('timeout', () => request.destroy(new Error('timeout')));
    request.on('error', failed);
  });
const keeping = async () => {
  const agent = new http.Agent({ keepAlive: true, maxSockets: 1 });
  while (Date.now() < end) {
    await get('/wp-includes/css/dist/block-library/style.min.css', agent);
    await new Promise((resolve) => setTimeout(resolve, 1000));
  }
  agent.destroy();
};
const loading = async (path) => {
  while (Date.now() < end) await get(path, false);
};
const pages = ['/', '/services/', '/about/'];
Promise.all([
  ...Array.from({ length: 20 }, keeping),
  ...Array.from({ length: 10 }, (_, index) => loading(pages[index % 3])),
]).then(() => {
  console.log(`load: ${good} answered, ${bad.length} failed ${bad.slice(0, 3).join(', ')}`);
  process.exitCode = bad.length ? 1 : 0;
});
JS
}
load >"$tmp/load" 2>&1 &
load_pid=$!
statuses=''
streak=0
while kill -0 "$load_pid" 2>/dev/null; do
    sleep 3
    sample="$(docker inspect --format '{{.State.Health.Status}} {{.State.Health.FailingStreak}}' "$web")"
    statuses+="${sample% *}"$'\n'
    ((${sample#* } <= streak)) || streak="${sample#* }"
done
if wait "$load_pid"; then ok 'traffic: every request answered 200'; else fail 'traffic: every request answered 200'; fi
cat "$tmp/load"
check 'traffic: the health status stayed healthy' healthy "$(printf '%s' "$statuses" | sort -u | paste -sd ' ' -)"
printf 'load: most health probes failed in a row: %s\n' "$streak"
sleep 10
check 'traffic: healthy after a calm period' healthy "$(health_of "$web")"

# --- what is due is delivered without anyone's help ---
# Deliveries whose first attempt fails: this one command is given a receiver that is not there. The
# runner has the built-in one. Made after the load, which keeps every worker busy and could make the
# retry time out.
assert 'cron: three deliveries to a closed port' dc exec -T -e FIXWELL_WEBHOOK_URL=http://127.0.0.1:9 \
    website wp --url="$site" fixwell demo seed --force
# "<result> <result> …" of the runs of one attempt.
results_of() { runs_json | jq -r --arg n "attempt $1/3" '[.runs[] | select(.input | endswith($n)) | .result] | join(" ")'; }
retried() { [[ "$(results_of 2)" == 'ok ok ok' ]]; }
# With WordPress's scheduler off, no page view can have made these.
wait_seconds=150 wait_until retried || true
check 'cron: the failed first attempts' 'error error error' \
    "$(runs_json | jq -r '[.runs[] | select(.output == "connection failed") | .result] | join(" ")')"
check 'cron: each is retried after a minute and delivered' 'ok ok ok' "$(results_of 2)"
check 'cron: the delivery command finds nothing left' 'Success: Attempted 0 deliveries.' \
    "$(wp fixwell deliver 2>&1)"
# The runner's own child, between two runs: its variables and open files.
runner_waits() {
    # shellcheck disable=SC2016 # expanded inside the container
    runner="$(in_site bash -c 'for process in /proc/[0-9]*; do
            [[ "$(tr "\000" " " <"$process/cmdline")" == "sleep 60 " ]] || continue
            echo found
            tr "\000" "\n" <"$process/environ" | cut -d= -f1
            ls -l "$process/fd"
        done 2>/dev/null')" && grep -qx found <<<"$runner"
}
runner=''
assert 'cron: the runner waits between two runs' wait_until runner_waits
refute 'cron: it has no administrator variable' grep -q '^WP_ADMIN_' <<<"$runner"
refute 'cron: it does not hold the provisioning lock' grep -q 'fixwell-provision.lock' <<<"$runner"
refute 'cron: no run has failed' website_logged 'entrypoint: scheduled tasks failed'

# --- a broken installation heals at the next start ---
provision_again() { in_site bash /opt/fixwell/provision/provision.sh 2>&1; }
# Stopped inside `wp core install`: tables, but no installed site.
wp db query "DELETE FROM wp_options WHERE option_name = 'siteurl'; DROP TABLE wp_links" >/dev/null
assert 'repair: provisioning recovers a half-installed database' provision_again
check 'repair: / answers 200 after it' 200 "$(status_of "$site/")"
administrator_is_configured 'repair of a half install'
# Stopped later: an installed site whose user never became an administrator.
wp user set-role "$(value_of WP_ADMIN_USER)" subscriber >/dev/null 2>&1 || true
assert 'repair: provisioning recovers a site without an administrator' provision_again
administrator_is_configured 'repair of a missing administrator'
wp user create intruder intruder@example.com --role=administrator --porcelain >/dev/null 2>&1 || true
if output="$(provision_again)"; then
    fail 'repair: a second administrator still stops the start'
else
    ok 'repair: a second administrator still stops the start'
fi
assert 'repair: the message names the server command' grep -q 'docker compose run --rm -T reset' <<<"$output"
wp user delete intruder --yes >/dev/null 2>&1 || true

# A database that fails while the state of the site is decided must not lead to a reset.
marker_posts() { wp post list --post_type=post --post_name__in=deploy-marker --post_status=any --format=count; }
new_marker() { wp post create --post_type=post --post_status=publish --post_title='Marker' --post_name=deploy-marker --porcelain; }
# Provisioning with a shell function in place of `command`, through which the script calls WP-CLI.
provision_with() { # function definition
    in_site bash -c "rm -f /tmp/db-gone; $1; export -f command; FIXWELL_IMMUTABLE=1 bash /opt/fixwell/provision/provision.sh" 2>&1
}
kept="$(new_marker)" || true
check 'unreachable: the marker post exists' 1 "$(marker_posts)"
# Gone right after the list of tables was read.
# shellcheck disable=SC2016 # expanded inside the container
if output="$(provision_with 'command() {
    if [[ -e /tmp/db-gone ]]; then WORDPRESS_DB_HOST=127.0.0.1:1 builtin command "$@"; return; fi
    builtin command "$@" || return
    [[ "$*" != *"SHOW TABLES"* ]] || : >/tmp/db-gone
}')"; then
    fail 'unreachable: provisioning stops'
else
    ok 'unreachable: provisioning stops'
fi
assert 'unreachable: the message says the database is left alone' grep -q 'cannot read the database; not touching it' <<<"$output"
check 'unreachable: nothing was reset' 1 "$(marker_posts)"
# WordPress swallows a failed query: "not installed", and no users, while the database has both.
# shellcheck disable=SC2016 # expanded inside the container
output="$(provision_with 'command() {
    case "$*" in
        *"core is-installed"*) return 1 ;;
        *"user list"*) return 0 ;;
    esac
    builtin command "$@"
}')" || true
refute 'swallowed error: the installation is not called incomplete' grep -q 'incomplete installation' <<<"$output"
check 'swallowed error: nothing was reset' 1 "$(marker_posts)"
in_site rm -f /tmp/db-gone
wp post delete "$kept" --force >/dev/null || true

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
before="$(count_posts)" || true
dc restart website >/dev/null 2>&1 || true
begin=$SECONDS
if dc up -d --wait --wait-timeout 180 >/dev/null 2>&1; then
    ok "restart: healthy again ($((SECONDS - begin)) s)"
else
    fail 'restart: healthy again'
fi
check 'restart: post count unchanged' "$before" "$(count_posts)"
assert 'restart: provisioning changed nothing in Elementor' grep -q 'elementor: 0 changes' <<<"$(dc logs website 2>&1)"

# --- reset ---
marker="$(wp post create --post_type=post --post_status=publish --post_title='Marker' --post_name=deploy-marker --porcelain)" || true
in_site touch /var/www/html/wp-content/uploads/deploy-marker.txt || true
assert 'reset: the marker post exists' test -n "$marker"
refute 'reset: refuses to start without a salt' dc run --rm -T -e WORDPRESS_AUTH_KEY= reset
check 'reset: a refused run dropped nothing' 1 "$(marker_posts)"
begin=$SECONDS
if output="$(dc run --rm -T reset 2>&1)"; then
    ok "reset: exits 0 ($((SECONDS - begin)) s)"
else
    fail 'reset: exits 0'
    printf '%s\n' "$output" | mask
fi
reset_log="$output"
refute 'reset: an idle site holds no provisioning lock' grep -q 'waiting for the provisioning lock' <<<"$output"
check 'reset: the marker post is gone' 0 "$(marker_posts)"
refute 'reset: the marker file is gone' in_site test -e /var/www/html/wp-content/uploads/deploy-marker.txt
assert 'reset: the site is healthy' wait_healthy "$web"
check 'reset: / answers 200' 200 "$(status_of "$site/")"
assert 'reset: / shows the demo notice' home_has_notice
administrator_is_configured reset
assert 'reset: it seeded the demo inquiries' grep -q 'Three inquiries stored' <<<"$output"
check 'reset: the demo runs are there again, delivered by the website' '3 ok ok ok' "$(run_results)"

# A step fails in the middle of a reset: the cleanup of uploads, and the first provisioning run.
injected() { # shell functions that stand in for commands of reset.sh
    dc run --rm -T --entrypoint bash reset -c "$1; exec /opt/fixwell/deploy/reset.sh" 2>&1
}
if output="$(injected 'find() { command find "$@"; return 1; }
    bash() { [[ -e /tmp/failed-once ]] || { : >/tmp/failed-once; return 1; }; command bash "$@"; }
    export -f find bash')"; then
    ok 'reset: recovers from a failing cleanup and provisioning run'
else
    fail 'reset: recovers from a failing cleanup and provisioning run'
fi
reset_log+="$output"
assert 'reset: the site is healthy after it' wait_healthy "$web"
check 'reset: / answers 200 after it' 200 "$(status_of "$site/")"
if output="$(injected 'bash() { return 1; }; export -f bash')"; then
    fail 'reset: a reset that cannot provision exits non-zero'
else
    ok 'reset: a reset that cannot provision exits non-zero'
fi
assert 'reset: it names the step' grep -q 'reset: error: .*provisioning' <<<"$output"
reset_log+="$output"
dc run --rm -T reset >/dev/null 2>&1 || true
assert 'reset: the next reset restores the site' wait_healthy "$web"

# --- one provisioning run at a time ---
lock=/var/www/html/wp-content/uploads/.fixwell-provision.lock
slugs() { wp post list --post_type=page,post --post_status=any --field=post_name | sort | paste -sd ' ' -; }
seeded_slugs="$(slugs)"
seeded_count="$(count_posts)"
seeded_once() { # description
    local menu
    assert "$1: the site is healthy" wait_healthy "$web"
    check "$1: every page and post exactly once" "$seeded_slugs" "$(slugs)"
    for menu in primary footer; do
        check "$1: the $menu menu has five items" 5 "$(wp menu item list "$menu" --format=count)"
    done
    check "$1: nothing seeded twice" "$seeded_count" "$(count_posts)"
    check "$1: three demo inquiries" 3 "$(wp post list --post_type=fixwell_inquiry --post_status=any --format=count)"
    administrator_is_configured "$1"
}
assert 'lock: the file is still there after the resets' in_site test -f "$lock"
check 'lock: it cannot be fetched' 403 "$(status_of "$site/wp-content/uploads/.fixwell-provision.lock")"
inode="$(in_site stat -c %i "$lock" 2>/dev/null)" || true

# Held by someone else: visitors and the health check carry on, a reset gives up without a change.
new_marker >/dev/null || true
# Held until released below, so a slow machine cannot run out of time between the checks.
# shellcheck disable=SC2016 # expanded inside the container
in_site flock "$lock" bash -c 'for _ in $(seq 300); do [[ -e /tmp/fixwell-release ]] && exit 0; sleep 1; done' &
holder=$!
assert 'lock: it can be held' wait_until in_site bash -c '! flock -n "$1" true' _ "$lock"
check 'lock held: / answers 200' 200 "$(status_of "$site/")"
assert 'lock held: the health check passes' in_site /opt/fixwell/deploy/healthcheck.sh
if output="$(dc run --rm -T -e FIXWELL_LOCK_WAIT=2 reset 2>&1)"; then
    fail 'lock held: a reset gives up when the wait runs out'
else
    ok 'lock held: a reset gives up when the wait runs out'
fi
reset_log+="$output"
assert 'lock held: the error names the lock' grep -qF "error: the provisioning lock $lock was still held" <<<"$output"
check 'lock held: the refused reset changed nothing' 1 "$(marker_posts)"
in_site touch /tmp/fixwell-release || true
wait "$holder" || true
in_site rm -f /tmp/fixwell-release || true

# A reset that is slow just after it emptied the database, and a restart of the site meanwhile.
# shellcheck disable=SC2016 # expanded inside the container
injected 'bash() {
    echo "test: holding"
    sleep 30
    echo "test: tables=$(command wp --url="$WP_HOME" --path=/var/www/html db query "SHOW TABLES" --skip-column-names | wc -l)"
    command bash "$@"
}
export -f bash' >"$tmp/reset.out" &
reset_pid=$!
assert 'reset first: the reset is under way' wait_until grep -q 'test: holding' "$tmp/reset.out"
since="$(date -u +%Y-%m-%dT%H:%M:%SZ)"
dc restart website >/dev/null 2>&1 || true
if wait "$reset_pid"; then ok 'reset first: the reset exits 0'; else fail 'reset first: the reset exits 0'; fi
reset_log+="$(cat "$tmp/reset.out")"
assert 'reset first: the restarted site left the database alone meanwhile' grep -qx 'test: tables=0' "$tmp/reset.out"
assert 'reset first: the restarted site waited for the lock' grep -q 'entrypoint: waiting for the provisioning lock' \
    <<<"$(docker logs --since "$since" "$web" 2>&1)"
seeded_once 'reset first'

# The other way round: a slow start of the site (a second container of the same service, on the
# same volume and database), and a reset meanwhile.
new_marker >/dev/null || true
# shellcheck disable=SC2016 # expanded inside the container
starter="$(dc run -d --no-deps --entrypoint bash website -c 'bash() {
    echo "test: holding"
    sleep 30
    echo "test: marker=$(command wp --url="$WP_HOME" --path=/var/www/html post list --post_type=post --post_name__in=deploy-marker --post_status=any --format=count)"
    command bash "$@"
}
export -f bash
exec /opt/fixwell/deploy/entrypoint.sh apache2-foreground' 2>/dev/null | tail -1)"
starter_says() { grep -q "$1" <<<"$(docker logs "$starter" 2>&1)"; }
assert 'start first: the start is under way' wait_until starter_says 'test: holding'
if output="$(dc run --rm -T reset 2>&1)"; then ok 'start first: the reset exits 0'; else fail 'start first: the reset exits 0'; fi
reset_log+="$output"
assert 'start first: the reset left the database alone meanwhile' starter_says '^test: marker=1$'
assert 'start first: the reset waited for the lock' grep -q 'reset: waiting for the provisioning lock' <<<"$output"
logs_are_clean 'logs of the second starter' "$(docker logs "$starter" 2>&1)"
docker rm -f "$starter" >/dev/null || true
check 'start first: the marker post is gone' 0 "$(marker_posts)"
seeded_once 'start first'

# Both at the same moment, as after a reboot at the time of the nightly reset.
for order in 'reset, restart' 'restart, reset'; do
    if [[ "$order" == reset* ]]; then
        dc run --rm -T reset >"$tmp/reset.out" 2>&1 &
        reset_pid=$!
        dc restart website >/dev/null 2>&1 &
        restart_pid=$!
    else
        dc restart website >/dev/null 2>&1 &
        restart_pid=$!
        dc run --rm -T reset >"$tmp/reset.out" 2>&1 &
        reset_pid=$!
    fi
    if wait "$reset_pid"; then ok "at once ($order): the reset exits 0"; else
        fail "at once ($order): the reset exits 0"
        mask <"$tmp/reset.out"
    fi
    assert "at once ($order): the restart succeeds" wait "$restart_pid"
    reset_log+="$(cat "$tmp/reset.out")"
    seeded_once "at once ($order)"
done
check 'lock: the resets kept the same file' "$inode" "$(in_site stat -c %i "$lock" 2>/dev/null)"

# --- the browser suite against the image ---
# Without a mock receiver: the suite reads the public run log instead.
if env -u MOCK_RECEIVER_URL WP_HOME="$site" npx playwright test; then
    ok 'browser: the Playwright suite passes'
else
    fail 'browser: the Playwright suite passes'
fi

logs="$(dc logs website 2>&1)"
refute 'logs: no write refused and no PHP error' grep -qE 'Read-only file system|Permission denied|PHP (Warning|Fatal|Parse)' <<<"$logs"
logs_are_clean 'logs of website' "$logs"
logs_are_clean 'logs of db' "$(dc logs db 2>&1)"
logs_are_clean 'output of reset' "$reset_log"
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
dc_neg --profile '*' down -v --remove-orphans >/dev/null 2>&1

# --- an empty .env, as the server creates it, then a filled one on the same volume ---
: >"$tmp/neg/.env"
refute 'empty env: the stack does not become healthy' dc_neg up -d --wait --wait-timeout 30
refute 'empty env: the database is not healthy' test "$(health_of "$(dc_neg ps -aq db)")" = healthy
refute 'empty env: no database was initialised' grep -qx mysql \
    <<<"$(docker run --rm --network none -v "$project-neg_db:/volume:ro" --entrypoint ls mariadb:11.8.10 -A /volume)"
assert 'empty env: the log names the variables' grep -q 'MARIADB_PASSWORD' <<<"$(dc_neg logs db 2>&1)"
cp "$env_file" "$tmp/neg/.env"
if dc_neg up -d --wait --wait-timeout 240 >/dev/null 2>&1; then
    ok 'empty env: healthy once the file is filled'
else
    fail 'empty env: healthy once the file is filled'
    diagnose dc_neg
fi
check 'empty env: / answers 200 once filled' 200 "$(status_of "$site/")"
logs_are_clean 'logs of the filled stack' "$(dc_neg logs 2>&1)"
dc_neg --profile '*' down -v --remove-orphans >/dev/null 2>&1

# --- no webhook secret: the site runs, nothing is sent ---
grep -v '^FIXWELL_WEBHOOK_SECRET=' "$env_file" >"$tmp/neg/.env"
if dc_neg up -d --wait --wait-timeout 240 >/dev/null 2>&1; then
    ok 'no secret: healthy'
else
    fail 'no secret: healthy'
    diagnose dc_neg
fi
assert 'no secret: the demo inquiries are recorded' wait_until runs_are '3 error error error'
check 'no secret: every run says why' 'skipped: no secret configured' \
    "$(runs_json | jq -r '[.runs[].output] | unique | join("; ")')"
dc_neg --profile '*' down -v --remove-orphans >/dev/null 2>&1

# --- the database: an interrupted first initialisation ---
cp "$env_file" "$tmp/db/.env"
dc_db up -d db >/dev/null 2>&1 || true
db="$(dc_db ps -q db)"
# Killed as soon as the system tables' directory appears, long before users are created.
docker exec "$db" bash -c 'for _ in $(seq 3000); do [[ -d /var/lib/mysql/mysql ]] && exit 0; sleep 0.01; done; exit 1' || true
docker kill "$db" >/dev/null || true
refute 'database: killed before its initialisation ended' grep -q 'init process done' <<<"$(docker logs "$db" 2>&1)"
# Runs inside the database container, which has the password already.
# shellcheck disable=SC2016 # expanded inside the container
as_application() { docker exec "$db" sh -c 'MYSQL_PWD="$MARIADB_PASSWORD" mariadb -h127.0.0.1 -u"$MARIADB_USER" "$MARIADB_DATABASE" -N -e "$1"' _ "$1"; }
if dc_db up -d --wait --wait-timeout 90 db >/dev/null 2>&1; then
    ok 'database: healthy on the start after the interruption'
else
    fail 'database: healthy on the start after the interruption'
    diagnose dc_db
fi
assert 'database: the application user works' as_application 'SELECT 1'
as_application 'CREATE TABLE marker (id INT); INSERT INTO marker VALUES (42)' || true
dc_db restart db >/dev/null 2>&1 || true
assert 'database: healthy after a restart' dc_db up -d --wait --wait-timeout 90 db
assert 'database: a new container starts on the volume' dc_db up -d --wait --wait-timeout 90 --force-recreate db
db="$(dc_db ps -q db)"
check 'database: the data survived both' 42 "$(as_application 'SELECT id FROM marker' 2>/dev/null)"
logs_are_clean 'logs of the database' "$(docker logs "$db" 2>&1)"
dc_db stop db >/dev/null 2>&1 || true
# Without the grant tables, to read them without any password.
# shellcheck disable=SC2016 # expanded inside the container
roots="$(dc_db run --rm --no-deps -T --entrypoint bash db -c '
    mariadbd --skip-grant-tables --skip-networking >/tmp/server.log 2>&1 &
    for _ in $(seq 60); do mariadb -e "SELECT 1" >/dev/null 2>&1 && break; sleep 1; done
    mariadb -N -e "SELECT CONCAT(User, \"@\", Host) FROM mysql.user WHERE User = \"root\""
    kill %1; wait' 2>/dev/null | tr '\n' ' ')" || true
check 'database: no root account is reachable over the network' 'root@localhost ' "$roots"
dc_db --profile '*' down -v --remove-orphans >/dev/null 2>&1

# --- the settings the server runs with: https, no published port ---
cp "$env_file" "$tmp/https/.env"
if dc_https up -d --wait --wait-timeout 240 >/dev/null 2>&1; then
    ok 'https: healthy'
else
    fail 'https: healthy'
    diagnose dc_https
fi
# Asked from inside, as the proxy would. The container has the administrator's login already.
# shellcheck disable=SC2016 # expanded inside the container
facts="$(dc_https exec -T website bash -c '
    ask() { curl --silent --output /tmp/body --dump-header /tmp/head --write-out "%{http_code}" --header "Host: site.fixwelldemo.com" "$@"; }
    proxied() { ask --header "X-Forwarded-Proto: https" "$@"; }
    location() { tr -d "\r" </tmp/head | sed -n "s/^[Ll]ocation: //p"; }
    echo "home=$(proxied http://127.0.0.1:8080/) $(location)"
    grep -q fixwell-demo-notice /tmp/body && echo notice=yes
    echo "login=$(proxied http://127.0.0.1:8080/wp-login.php)"
    code="$(printf %s "$WP_ADMIN_PASSWORD" | proxied --cookie "wordpress_test_cookie=WP%20Cookie%20check" \
        --data-urlencode "log=$WP_ADMIN_USER" --data-urlencode pwd@- http://127.0.0.1:8080/wp-login.php)"
    echo "signed-in=$code $(location)"
    grep -qi "^set-cookie: wordpress_sec_" /tmp/head && echo auth-cookie=yes
    echo "insecure-cookies=$(grep -i "^set-cookie:" /tmp/head | grep -vci "; secure")"
    echo "plain=$(ask http://127.0.0.1:8080/wp-login.php) $(location)"
    rm /tmp/body /tmp/head
')" || true
fact() { sed -n "s/^$1=//p" <<<"$facts"; }
check 'https: / answers 200 without a redirect' '200 ' "$(fact home)"
check 'https: / shows the demo notice' yes "$(fact notice)"
check 'https: /wp-login.php answers 200' 200 "$(fact login)"
check 'https: signing in leads to the https dashboard' '302 https://site.fixwelldemo.com/wp-admin/' "$(fact signed-in)"
check 'https: the authentication cookie is set' yes "$(fact auth-cookie)"
check 'https: every cookie is Secure' 0 "$(fact insecure-cookies)"
assert 'https: a plain request is sent to https' grep -qE '^30[12] https://site\.fixwelldemo\.com/wp-login\.php' <<<"$(fact plain)"

# --- the visitor's address, behind the proxy ---
# Asked from a container on edge, where the reverse proxy is. No limit is raised in this stack: five
# submissions an hour per address.
# shellcheck disable=SC2016 # expanded inside the container
client="$(docker run --rm --network edge --entrypoint bash "$image" -c '
    base="http://$1:8080"
    ask() { curl --silent --max-time 30 --header "Host: site.fixwelldemo.com" --header "X-Forwarded-Proto: https" "$@"; }
    page="$(ask "$base/contact/")"
    hidden() { sed -n "s/.*name=\"$1\" value=\"\([^\"]*\)\".*/\1/p" <<<"$page" | head -n 1; }
    sleep 3
    send() { # address the proxy would report
        ask --output /dev/null --write-out "%{redirect_url}" --header "CF-Connecting-IP: $1" \
            --data-urlencode action=fixwell_inquiry \
            --data-urlencode "fixwell_nonce=$(hidden fixwell_nonce)" \
            --data-urlencode "fixwell_rendered=$(hidden fixwell_rendered)" \
            --data-urlencode "name=Ines D." --data-urlencode "email=ines@example.com" \
            --data-urlencode service=plumbing --data-urlencode "message=Sent by the image test." \
            --data-urlencode consent=yes "$base/wp-admin/admin-post.php" |
            grep -o "fixwell_inquiry=[a-z_]*" | cut -d= -f2
    }
    for attempt in 1 2 3 4 5 6; do echo "first$attempt=$(send 203.0.113.7)"; done
    echo "other=$(send 203.0.113.8)"
    ask --output /dev/null --header "CF-Connecting-IP: 203.0.113.9" "$base/?probe=proxied"
    ask --output /dev/null --header "X-Forwarded-For: 203.0.113.50" "$base/?probe=direct"
    echo "peer=$(hostname -i)"
    echo "runs=$(ask "$base/wp-json/fixwell/v1/runs")"
' _ "$project-https-website-1")" || client=''
said() { sed -n "s/^$1=//p" <<<"$client"; }
check 'client address: five submissions from one address are accepted' 'sent sent sent sent sent' \
    "$(said 'first[1-5]' | paste -sd ' ' -)"
check 'client address: the sixth reaches the limit' client_limit "$(said first6)"
check 'client address: another address is not held back' sent "$(said other)"
access="$(dc_https logs --no-log-prefix website 2>/dev/null)"
assert 'client address: the header of the proxy is what PHP sees' grep -qE '^203\.0\.113\.9 .*probe=proxied' <<<"$access"
assert 'client address: without it, the peer; X-Forwarded-For counts for nothing' \
    grep -qE "^$(said peer | sed 's/\./\\./g') .*probe=direct" <<<"$access"
assert 'https: every delivery reached the built-in receiver' jq -e \
    '(.runs | length) == 9 and all(.runs[]; .result == "ok")' <<<"$(said runs)"
logs_are_clean 'logs of the https stack' "$(dc_https logs 2>&1)"

if ((failures > 0)); then
    echo "$failures check(s) failed"
    exit 1
fi
echo "all checks passed"
