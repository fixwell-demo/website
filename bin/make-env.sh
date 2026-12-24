#!/usr/bin/env bash
# Writes a local .env from .env.example with random secrets. Never overwrites.
# Secret values are never printed.
#
# make-env.sh --production [path]: writes the variables of the server's .env instead (default
# .env.production) and prints only the path. The server's other settings are in deploy/compose.yml.
set -euo pipefail

if ! command -v openssl >/dev/null 2>&1; then
  echo "make-env: openssl is required to generate secrets; install it and retry." >&2
  exit 1
fi

repo="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
example="$repo/.env.example"
env_file="${ENV_FILE:-$repo/.env}"
production=''
case "${1:-}" in
  '') ;;
  --production)
    production=1
    env_file="${2:-$repo/.env.production}"
    ;;
  *)
    echo "usage: make-env.sh [--production [path]]" >&2
    exit 64
    ;;
esac

if [[ -e "$env_file" ]]; then
  echo "make-env: $env_file already exists, leaving it unchanged."
  exit 0
fi

# Restrict permissions before the file exists, so it is never readable by others.
umask 077

# Assigned one by one so that a failing openssl stops the script.
db_password="$(openssl rand -hex 24)"
db_root_password="$(openssl rand -hex 24)"
admin_password="$(openssl rand -hex 24)"

salt() {
  # 48 bytes are 64 base64 characters without padding; made URL-safe.
  openssl rand -base64 48 | tr -d '\n' | tr '+/' '-_'
}

# Build beside the target and rename: a partial file would never be regenerated.
partial="$(mktemp "$env_file.XXXXXX")"
trap 'rm -f "$partial"' EXIT

if [[ -n "$production" ]]; then
  {
    printf '%s\n' WORDPRESS_DB_NAME=wordpress WORDPRESS_DB_USER=fixwell_wp \
      "WORDPRESS_DB_PASSWORD=$db_password" WP_ADMIN_USER=fixwell-admin \
      "WP_ADMIN_PASSWORD=$admin_password" WP_ADMIN_EMAIL=admin@example.com
    for name in AUTH_KEY SECURE_AUTH_KEY LOGGED_IN_KEY NONCE_KEY \
      AUTH_SALT SECURE_AUTH_SALT LOGGED_IN_SALT NONCE_SALT; do
      value="$(salt)"
      printf 'WORDPRESS_%s=%s\n' "$name" "$value"
    done
  } >"$partial"
  mv "$partial" "$env_file"
  printf '%s\n' "$env_file"
  exit 0
fi

while IFS= read -r line || [[ -n "$line" ]]; do
  case "$line" in
    WORDPRESS_DB_NAME=*) line="WORDPRESS_DB_NAME=wordpress" ;;
    WORDPRESS_DB_USER=*) line="WORDPRESS_DB_USER=fixwell_wp" ;;
    WORDPRESS_DB_PASSWORD=*) line="WORDPRESS_DB_PASSWORD=$db_password" ;;
    MARIADB_ROOT_PASSWORD=*) line="MARIADB_ROOT_PASSWORD=$db_root_password" ;;
    WP_PORT=*) line="WP_PORT=8080" ;;
    WP_HOME=*) line="WP_HOME=http://localhost:8080" ;;
    WP_ADMIN_USER=*) line="WP_ADMIN_USER=fixwell-admin" ;;
    WP_ADMIN_PASSWORD=*) line="WP_ADMIN_PASSWORD=$admin_password" ;;
    WP_ADMIN_EMAIL=*) line="WP_ADMIN_EMAIL=admin@example.com" ;;
  esac
  printf '%s\n' "$line"
done <"$example" >"$partial"

mv "$partial" "$env_file"
echo "make-env: wrote $env_file"
