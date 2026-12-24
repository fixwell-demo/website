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

secrets=(WORDPRESS_DB_PASSWORD MARIADB_ROOT_PASSWORD WP_ADMIN_PASSWORD)
for key in "${secrets[@]}"; do
  value="$(value_of "$key")"
  check "$key has at least 32 characters" test "${#value}" -ge 32
done
distinct="$(for key in "${secrets[@]}"; do value_of "$key"; done | sort -u | wc -l)"
check "secrets are all different" test "$distinct" -eq 3

check "database name default" test "$(value_of WORDPRESS_DB_NAME)" = wordpress
check "database user default" test "$(value_of WORDPRESS_DB_USER)" = fixwell_wp
check "admin user default" test "$(value_of WP_ADMIN_USER)" = fixwell-admin
check "admin user is not 'admin'" test "$(value_of WP_ADMIN_USER)" != admin
check "admin email ends @example.com" grep -q '^WP_ADMIN_EMAIL=.*@example\.com$' "$env_file"
check "port default" test "$(value_of WP_PORT)" = 8080
check "home URL default" test "$(value_of WP_HOME)" = http://localhost:8080
for key in ELEMENTOR_PRO_LICENSE FIXWELL_WEBHOOK_URL FIXWELL_WEBHOOK_SECRET; do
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

if ((failures > 0)); then
  echo "$failures check(s) failed"
  exit 1
fi
echo "all checks passed"
