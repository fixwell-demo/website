#!/usr/bin/env bash
# Writes a local .env from .env.example with random secrets. An existing .env keeps every line it
# has; only variables of .env.example that it lacks (or an empty webhook secret) are appended.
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

# Sets `line` to what a development .env gets for this line of .env.example. Not in a subshell,
# so that a failing openssl stops the script.
development_line() {
  local secret
  case "$line" in
    WORDPRESS_DB_NAME=*) line="WORDPRESS_DB_NAME=wordpress" ;;
    WORDPRESS_DB_USER=*) line="WORDPRESS_DB_USER=fixwell_wp" ;;
    WORDPRESS_DB_PASSWORD=* | MARIADB_ROOT_PASSWORD=* | WP_ADMIN_PASSWORD=* | FIXWELL_WEBHOOK_SECRET=*)
      secret="$(openssl rand -hex 24)"
      line="${line%%=*}=$secret"
      ;;
    WP_PORT=*) line="WP_PORT=8080" ;;
    WP_HOME=*) line="WP_HOME=http://localhost:8080" ;;
    WP_ADMIN_USER=*) line="WP_ADMIN_USER=fixwell-admin" ;;
    WP_ADMIN_EMAIL=*) line="WP_ADMIN_EMAIL=admin@example.com" ;;
  esac
}

if [[ -e "$env_file" ]]; then
  # The server's file is never completed here: docs/deploy.md has the command for it.
  added='' names=''
  if [[ -z "$production" ]]; then
    while IFS= read -r line || [[ -n "$line" ]]; do
      [[ "$line" =~ ^[A-Z_]+= ]] || continue
      name="${line%%=*}"
      # An empty webhook secret counts as missing: older files have the name without a value, and
      # Compose takes the last line of a name.
      present="^$name="
      [[ "$name" != FIXWELL_WEBHOOK_SECRET ]] || present="^$name=."
      if ! grep -q "$present" "$env_file"; then
        development_line
        added+="$line"$'\n'
        names+=" $name"
      fi
    done <"$example"
  fi
  if [[ -z "$added" ]]; then
    echo "make-env: $env_file already exists, leaving it unchanged."
    exit 0
  fi
  # A last line without a newline must not be glued to the first new one.
  [[ -z "$(tail -c 1 "$env_file")" ]] || added=$'\n'"$added"
  # One write at the end of the file, which keeps its mode and every line it has.
  printf '%s' "$added" >>"$env_file"
  echo "make-env: appended to $env_file:$names"
  exit 0
fi

# Restrict permissions before the file exists, so it is never readable by others.
umask 077


salt() {
  # 48 bytes are 64 base64 characters without padding; made URL-safe.
  openssl rand -base64 48 | tr -d '\n' | tr '+/' '-_'
}

# Build beside the target and rename: a partial file would never be regenerated.
partial="$(mktemp "$env_file.XXXXXX")"
trap 'rm -f "$partial"' EXIT

if [[ -n "$production" ]]; then
  # Assigned one by one so that a failing openssl stops the script.
  db_password="$(openssl rand -hex 24)"
  admin_password="$(openssl rand -hex 24)"
  webhook_secret="$(openssl rand -hex 24)"
  {
    printf '%s\n' WORDPRESS_DB_NAME=wordpress WORDPRESS_DB_USER=fixwell_wp \
      "WORDPRESS_DB_PASSWORD=$db_password" WP_ADMIN_USER=fixwell-admin \
      "WP_ADMIN_PASSWORD=$admin_password" WP_ADMIN_EMAIL=admin@example.com
    for name in AUTH_KEY SECURE_AUTH_KEY LOGGED_IN_KEY NONCE_KEY \
      AUTH_SALT SECURE_AUTH_SALT LOGGED_IN_SALT NONCE_SALT; do
      value="$(salt)"
      printf 'WORDPRESS_%s=%s\n' "$name" "$value"
    done
    printf 'FIXWELL_WEBHOOK_SECRET=%s\n' "$webhook_secret"
  } >"$partial"
  mv "$partial" "$env_file"
  printf '%s\n' "$env_file"
  exit 0
fi

while IFS= read -r line || [[ -n "$line" ]]; do
  development_line
  printf '%s\n' "$line"
done <"$example" >"$partial"

mv "$partial" "$env_file"
echo "make-env: wrote $env_file"
