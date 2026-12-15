#!/usr/bin/env bash
set -euo pipefail

readonly EXPECTED_DB='clima_integration_test_20261214_c7e92b'
readonly EXPECTED_SUFFIX='.it_c7e92b'
unset APP_ENV RENDER CLIMA_DB_HOST CLIMA_DB_PORT CLIMA_DB_NAME CLIMA_DB_USER CLIMA_DB_PASSWORD CLIMA_DB_CHARSET CLIMA_DB_SSL_CA CLIMA_TIDB_TEST_EXPECTED_USER CLIMA_TIDB_TEST_SESSION_DIR CLIMA_RATE_LIMIT_HMAC_KEY

cleanup_environment() {
    unset APP_ENV RENDER CLIMA_DB_HOST CLIMA_DB_PORT CLIMA_DB_NAME CLIMA_DB_USER CLIMA_DB_PASSWORD CLIMA_DB_CHARSET CLIMA_DB_SSL_CA CLIMA_TIDB_TEST_EXPECTED_USER CLIMA_TIDB_TEST_SESSION_DIR CLIMA_RATE_LIMIT_HMAC_KEY
}
trap cleanup_environment EXIT
trap 'exit 129' HUP
trap 'exit 130' INT
trap 'exit 143' TERM

read -r -p 'TiDB public endpoint hostname: ' CLIMA_DB_HOST
read -r -p 'Exact instance-prefixed temporary account (must end in .it_c7e92b): ' CLIMA_DB_USER
if [[ "$CLIMA_DB_USER" != *"$EXPECTED_SUFFIX" ]]; then
    printf '%s\n' 'ABORT: the SQL account does not have the approved test-only suffix.' >&2
    exit 2
fi
read -r -p "Type the exact disposable database name ($EXPECTED_DB): " CLIMA_DB_NAME
read -r -p "Confirm the exact disposable database name ($EXPECTED_DB): " CLIMA_DB_CONFIRM
if [[ "$CLIMA_DB_NAME" != "$EXPECTED_DB" || "$CLIMA_DB_CONFIRM" != "$EXPECTED_DB" || "$CLIMA_DB_NAME" == 'clima_app' ]]; then
    printf '%s\n' 'ABORT: the disposable database name did not match the approved test schema.' >&2
    exit 2
fi
read -r -p 'TLS CA bundle path [/etc/ssl/cert.pem]: ' CLIMA_DB_SSL_CA
CLIMA_DB_SSL_CA=${CLIMA_DB_SSL_CA:-/etc/ssl/cert.pem}
read -r -s -p 'Temporary test-account password (input hidden): ' CLIMA_DB_PASSWORD
printf '\n'
read -r -p 'Re-enter the exact temporary test-account name for identity confirmation: ' CLIMA_TIDB_TEST_EXPECTED_USER
if [[ "$CLIMA_TIDB_TEST_EXPECTED_USER" != "$CLIMA_DB_USER" ]]; then
    printf '%s\n' 'ABORT: configured and confirmed test-account identities do not match.' >&2
    exit 2
fi

export APP_ENV=production
export CLIMA_DB_HOST CLIMA_DB_NAME CLIMA_DB_USER CLIMA_DB_PASSWORD CLIMA_DB_SSL_CA CLIMA_TIDB_TEST_EXPECTED_USER
export CLIMA_DB_PORT=4000 CLIMA_DB_CHARSET=utf8mb4

set +e
php "$(dirname "$0")/run.php" "$@"
status=$?
set -e
exit "$status"
