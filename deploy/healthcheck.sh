#!/usr/bin/env bash
# Healthy only when the home page answers 200 with the demo notice. Asks as the proxy would, so
# that WordPress does not redirect.
set -euo pipefail

host="${WP_HOME#*://}"
reply="$(curl --silent --max-time 8 --write-out '\n%{http_code}' \
    --header "Host: ${host%%/*}" --header "X-Forwarded-Proto: ${WP_HOME%%://*}" \
    http://127.0.0.1:8080/)" || exit 1
[[ "${reply##*$'\n'}" == 200 && "$reply" == *fixwell-demo-notice* ]] || exit 1
