#!/usr/bin/env bash
# Checks bin/make-env.sh in a temporary copy of the repo. Never touches the real .env.
# Failure messages must not echo generated values.
set -euo pipefail

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

mkdir "$tmp/bin"
cp "$repo/.env.example" "$tmp/.env.example"
if [[ -f "$repo/bin/make-env.sh" ]]; then
  cp "$repo/bin/make-env.sh" "$tmp/bin/make-env.sh"
fi

env_file="$tmp/generated.env"
failures=0

check() {
  local name="$1"
  shift
  if "$@"; then
    echo "ok   $name"
  else
    echo "FAIL $name"
    failures=$((failures + 1))
  fi
}

value_of() {
  sed -n "s/^$1=//p" "$env_file"
}

run_script() {
  ENV_FILE="$env_file" bash "$tmp/bin/make-env.sh" >"$1" 2>&1
}

file_mode() {
  # GNU stat first, then BSD (macOS).
  stat -c %a "$1" 2>/dev/null || stat -f %Lp "$1"
}

check "first run exits 0" run_script "$tmp/first.log"
if [[ ! -f "$env_file" ]]; then
  echo "FAIL creates the file"
  exit 1
fi
echo "ok   creates the file"
check "file mode is 600" test "$(file_mode "$env_file")" = 600

secrets=(WORDPRESS_DB_PASSWORD MARIADB_ROOT_PASSWORD WP_ADMIN_PASSWORD FIXWELL_WEBHOOK_SECRET)
for key in "${secrets[@]}"; do
  value="$(value_of "$key")"
  check "$key has at least 32 characters" test "${#value}" -ge 32
done
distinct="$(for key in "${secrets[@]}"; do value_of "$key"; done | sort -u | wc -l)"
check "secrets are all different" test "$distinct" -eq "${#secrets[@]}"

check "database name default" test "$(value_of WORDPRESS_DB_NAME)" = wordpress
check "database user default" test "$(value_of WORDPRESS_DB_USER)" = fixwell_wp
check "admin user default" test "$(value_of WP_ADMIN_USER)" = fixwell-admin
check "admin user is not 'admin'" test "$(value_of WP_ADMIN_USER)" != admin
check "admin email ends @example.com" grep -q '^WP_ADMIN_EMAIL=.*@example\.com$' "$env_file"
check "port default" test "$(value_of WP_PORT)" = 8080
check "home URL default" test "$(value_of WP_HOME)" = http://localhost:8080
check "webhook secret is 48 hex characters" grep -qxE 'FIXWELL_WEBHOOK_SECRET=[0-9a-f]{48}' "$env_file"
for key in ELEMENTOR_PRO_LICENSE FIXWELL_WEBHOOK_URL; do
  check "$key is copied through empty" grep -qx "$key=" "$env_file"
done

before="$(cksum <"$env_file")"
check "second run exits 0" run_script "$tmp/second.log"
check "second run leaves the file unchanged" test "$(cksum <"$env_file")" = "$before"

output_is_clean() {
  local key value
  for key in "${secrets[@]}"; do
    value="$(value_of "$key")"
    [[ -n "$value" ]] || return 1
    if grep -qF -- "$value" "$tmp/first.log" "$tmp/second.log"; then
      return 1
    fi
  done
}
check "output of both runs contains no generated value" output_is_clean

# An existing file gets the variables it lacks, and nothing else in it changes.
env_file="$tmp/older.env"
# As an older checkout would have it: own values, a comment, no final newline, two names short.
printf '%s\n' '# mine' WORDPRESS_DB_NAME=own_name WORDPRESS_DB_USER=own_user \
  WORDPRESS_DB_PASSWORD=own-password-not-real MARIADB_ROOT_PASSWORD=own-root-not-real WP_PORT=9000 \
  WP_HOME=http://localhost:9000 WP_ADMIN_USER=own-admin WP_ADMIN_PASSWORD= >"$env_file"
printf '%s' 'WP_ADMIN_EMAIL=own@example.com' >>"$env_file"
chmod 600 "$env_file"
cp "$env_file" "$tmp/older.before"
check "run on an older file exits 0" run_script "$tmp/older1.log"
check "existing lines are byte-identical" cmp -s "$tmp/older.before" <(head -c "$(wc -c <"$tmp/older.before")" "$env_file")
check "file mode stays 600" test "$(file_mode "$env_file")" = 600
expected="$(sed -n 's/^\([A-Z_]*\)=.*/\1/p' "$tmp/.env.example" | sort)"
names="$(sed -n 's/^\([A-Z_]*\)=.*/\1/p' "$env_file" | sort)"
check "every variable of .env.example is there exactly once" test "$names" = "$expected"
check "the webhook secret is generated" grep -qxE 'FIXWELL_WEBHOOK_SECRET=[0-9a-f]{48}' "$env_file"
check "the receiver is appended empty" grep -qx 'FIXWELL_WEBHOOK_URL=' "$env_file"
check "an empty existing value is left empty" grep -qx 'WP_ADMIN_PASSWORD=' "$env_file"
appended_secret_not_printed() {
  local value
  value="$(value_of FIXWELL_WEBHOOK_SECRET)"
  [[ -n "$value" ]] && ! grep -qF -- "$value" "$tmp"/older*.log && ! grep -qF -- own-password-not-real "$tmp"/older*.log
}
check "nothing secret is printed while appending" appended_secret_not_printed
before="$(cksum <"$env_file")"
check "second run on it exits 0" run_script "$tmp/older2.log"
check "second run on it changes nothing" test "$(cksum <"$env_file")" = "$before"

# Older checkouts hold the webhook secret as an empty line. It stays, and a later line, which is
# the one Compose reads, gives the value.
env_file="$tmp/empty-secret.env"
sed 's/^FIXWELL_WEBHOOK_SECRET=.*/FIXWELL_WEBHOOK_SECRET=/' "$tmp/generated.env" >"$env_file"
cp "$env_file" "$tmp/empty-secret.before"
check "an empty webhook secret run exits 0" run_script "$tmp/empty1.log"
check "the empty line stays where it was" cmp -s "$tmp/empty-secret.before" <(head -c "$(wc -c <"$tmp/empty-secret.before")" "$env_file")
check "a value is appended for it" grep -qxE 'FIXWELL_WEBHOOK_SECRET=[0-9a-f]{48}' <(tail -n 1 "$env_file")
before="$(cksum <"$env_file")"
check "the next run exits 0" run_script "$tmp/empty2.log"
check "and changes nothing" test "$(cksum <"$env_file")" = "$before"

env_file="$tmp/short.env"
grep -v '^MARIADB_ROOT_PASSWORD=' "$tmp/generated.env" >"$env_file"
check "a missing password run exits 0" run_script "$tmp/short.log"
value="$(value_of MARIADB_ROOT_PASSWORD)"
check "a missing password is generated" test "${#value}" -ge 32

# --production writes the .env of the server: exactly these names, secrets generated.
salts=(WORDPRESS_AUTH_KEY WORDPRESS_SECURE_AUTH_KEY WORDPRESS_LOGGED_IN_KEY WORDPRESS_NONCE_KEY
  WORDPRESS_AUTH_SALT WORDPRESS_SECURE_AUTH_SALT WORDPRESS_LOGGED_IN_SALT WORDPRESS_NONCE_SALT)
server_names=(WORDPRESS_DB_NAME WORDPRESS_DB_USER WORDPRESS_DB_PASSWORD
  WP_ADMIN_USER WP_ADMIN_PASSWORD WP_ADMIN_EMAIL "${salts[@]}" FIXWELL_WEBHOOK_SECRET)
env_file="$tmp/server.env"

run_production() { # log prefix, extra arguments...
  local prefix="$1"
  shift
  bash "$tmp/bin/make-env.sh" --production "$@" >"$prefix.out" 2>"$prefix.err"
}

check "production run exits 0" run_production "$tmp/server1" "$env_file"
if [[ ! -f "$env_file" ]]; then
  echo "FAIL production run creates the file"
  exit 1
fi
check "production file mode is 600" test "$(file_mode "$env_file")" = 600
names="$(sed -n 's/^\([A-Z_]*\)=.*/\1/p' "$env_file" | sort)"
check "production file has exactly the server's variables" \
  test "$names" = "$(printf '%s\n' "${server_names[@]}" | sort)"
check "production file has nothing else" test "$(wc -l <"$env_file")" -eq "${#server_names[@]}"
for key in "${salts[@]}"; do
  value="$(value_of "$key")"
  check "$key is 64 URL-safe characters" grep -qxE '[A-Za-z0-9_-]{64}' <<<"$value"
  check "$key is in .env.example, empty" grep -qx "$key=" "$repo/.env.example"
done
production_secrets=(WORDPRESS_DB_PASSWORD WP_ADMIN_PASSWORD FIXWELL_WEBHOOK_SECRET "${salts[@]}")
check "production webhook secret is 48 hex characters" grep -qxE 'FIXWELL_WEBHOOK_SECRET=[0-9a-f]{48}' "$env_file"
for key in WORDPRESS_DB_PASSWORD WP_ADMIN_PASSWORD; do
  value="$(value_of "$key")"
  check "production $key has at least 32 characters" test "${#value}" -ge 32
done
distinct="$(for key in "${production_secrets[@]}"; do value_of "$key"; done | sort -u | wc -l)"
check "production secrets are all different" test "$distinct" -eq "${#production_secrets[@]}"
check "production database name" test "$(value_of WORDPRESS_DB_NAME)" = wordpress
check "production database user" test "$(value_of WORDPRESS_DB_USER)" = fixwell_wp
check "production admin user" test "$(value_of WP_ADMIN_USER)" = fixwell-admin
check "production admin email" test "$(value_of WP_ADMIN_EMAIL)" = admin@example.com
check "production run prints only the path" test "$(cat "$tmp/server1.out" "$tmp/server1.err")" = "$env_file"

before="$(cksum <"$env_file")"
check "second production run exits 0" run_production "$tmp/server2" "$env_file"
check "second production run leaves the file unchanged" test "$(cksum <"$env_file")" = "$before"

production_output_is_clean() {
  local key value
  for key in "${production_secrets[@]}"; do
    value="$(value_of "$key")"
    [[ -n "$value" ]] || return 1
    if grep -qF -- "$value" "$tmp"/server[12].{out,err}; then
      return 1
    fi
  done
}
check "production output contains no generated value" production_output_is_clean

check "default path is .env.production" run_production "$tmp/server3"
check "default path holds the file" test -f "$tmp/.env.production"
check "unknown argument is refused" bash -c '! bash "$1" --nonsense >/dev/null 2>&1' _ "$tmp/bin/make-env.sh"

if ((failures > 0)); then
  echo "$failures check(s) failed"
  exit 1
fi
echo "all checks passed"
