#!/bin/sh

set -eu

base_url="${1:-http://127.0.0.1:18080}"
container_name="${2:-clima-container-check}"
diagnostic_base_url="${3:-}"
diagnostic_container_name="${4:-}"
diagnostic_token="${CLIMA_PROXY_CI_DIAGNOSTIC_TOKEN:-}"
temporary_dir="$(mktemp -d)"
trap 'rm -rf "$temporary_dir"' EXIT HUP INT TERM

pass() {
    printf '[PASS] %s\n' "$1"
}

fail() {
    printf '[FAIL] %s\n' "$1" >&2
    exit 1
}

request_status() {
    request_path="$1"
    shift
    if request_http_status="$(curl --path-as-is --silent --show-error \
        --output "$temporary_dir/response" --write-out '%{http_code}' \
        "$@" "$base_url$request_path" 2>/dev/null)"; then
        request_curl_exit=0
        printf '%s' "$request_http_status"
    else
        request_curl_exit=$?
        printf '000'
    fi
}

request_content_type() {
    request_path="$1"
    curl --path-as-is --silent --show-error --output "$temporary_dir/response" \
        --write-out '%{content_type}' "$base_url$request_path" || printf 'request_failed'
}

ready=0
attempt=0
printf 'ok\n' > "$temporary_dir/expected-health-response"
printf 'ok' > "$temporary_dir/expected-health-response-no-newline"
while [ "$attempt" -lt 30 ]; do
    status="$(request_status /healthz.php)"
    if [ "$status" = "200" ] && cmp -s "$temporary_dir/expected-health-response" "$temporary_dir/response"; then
        ready=1
        break
    fi
    attempt=$((attempt + 1))
    sleep 1
done
[ "$ready" -eq 1 ] || fail 'health endpoint did not become ready'
pass 'health endpoint returns only the expected liveness response'

# The first container has no diagnostic environment variables, so even a
# syntactically valid request must leave the temporary diagnostic log empty.
status="$(request_status /healthz.php -H 'X-Clima-Proxy-Case: baseline')"
[ "$status" = "200" ] && cmp -s "$temporary_dir/expected-health-response" "$temporary_dir/response" \
    || fail 'health response changed when the diagnostic token was missing'
status="$(request_status /healthz.php \
    -H 'X-Clima-Proxy-Diagnostic: 0000000000000000000000000000000000000000000000000000000000000000' \
    -H 'X-Clima-Proxy-Case: baseline')"
[ "$status" = "200" ] && cmp -s "$temporary_dir/expected-health-response" "$temporary_dir/response" \
    || fail 'health response changed for an unauthorized diagnostic request'
docker logs "$container_name" > "$temporary_dir/default-container-logs" 2>&1
if grep -Fq 'Clima proxy diagnostic' "$temporary_dir/default-container-logs"; then
    fail 'diagnostics were logged while disabled by default'
fi
pass 'diagnostics remain disabled by default and missing or incorrect tokens create no log entries'

if runtime_capability_report="$(docker exec "$container_name" php -r '
$iniIs = static function (string $name, bool $expected): bool {
    $value = ini_get($name);
    if ($value === false) {
        return false;
    }
    $parsed = filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
    return $parsed !== null && $parsed === $expected;
};

$checks = [
    "PHP extension pdo_mysql" => extension_loaded("pdo_mysql"),
    "PHP extension mysqlnd" => extension_loaded("mysqlnd"),
    "PHP extension curl" => extension_loaded("curl"),
    "PHP extension mbstring" => extension_loaded("mbstring"),
    "PHP extension session" => extension_loaded("session"),
    "PHP extension openssl" => extension_loaded("openssl"),
    "PDO MySQL CA option" => defined("PDO::MYSQL_ATTR_SSL_CA"),
    "PDO MySQL server-certificate verification option" => defined("PDO::MYSQL_ATTR_SSL_VERIFY_SERVER_CERT"),
    "Argon2id password hashing" => in_array("argon2id", password_algos(), true),
    "PHP proc_open" => function_exists("proc_open"),
    "/usr/bin/python3 executable" => is_executable("/usr/bin/python3"),
    "CA certificate bundle readable" => is_readable("/etc/ssl/certs/ca-certificates.crt"),
    "display_errors disabled" => $iniIs("display_errors", false),
    "display_startup_errors disabled" => $iniIs("display_startup_errors", false),
    "log_errors enabled" => $iniIs("log_errors", true),
];

$failed = false;
foreach ($checks as $name => $passed) {
    echo ($passed ? "[PASS] " : "[FAIL] ") . $name . PHP_EOL;
    $failed = $failed || !$passed;
}
exit($failed ? 1 : 0);
' 2>/dev/null)"; then
    printf '%s\n' "$runtime_capability_report"
else
    printf '%s\n' "$runtime_capability_report"
    fail 'one or more PHP, Python, CA, or PHP configuration checks failed'
fi

docker exec "$container_name" php -r '
require "/opt/clima/backend/helpers/python_process.php";
$output = climaRunBoundedProcess(["/usr/bin/python3", "-B", "-c", "print(\"CLIMA_PYTHON_SUBPROCESS_OK\")"], "", 5, 1024, 1024);
if (trim($output) !== "CLIMA_PYTHON_SUBPROCESS_OK") { exit(1); }
$pathOutput = climaRunBoundedProcess(["python3", "-B", "-c", "print(\"CLIMA_PATH_PYTHON_OK\")"], "", 5, 1024, 1024);
if (trim($pathOutput) !== "CLIMA_PATH_PYTHON_OK") { exit(1); }
' >/dev/null 2>&1 || fail 'PHP-to-Python subprocess verification failed'
pass 'bounded PHP-to-Python execution works with both /usr/bin/python3 and PATH lookup'

docker exec --user www-data "$container_name" sh -c \
    'test -w /var/lib/php/sessions && test -w /tmp && test ! -w /opt/clima && test ! -w /var/www/clima-public' \
    >/dev/null 2>&1 || fail 'session storage or read-only application source permissions are incorrect'
pass 'the web worker can write sessions but cannot modify application source'

docker exec "$container_name" php -r '
require "/opt/clima/backend/config/dbconnection.php";
if (is_file("/opt/clima/backend/config/database.php") || is_file("/opt/clima/backend/config/security.php") || is_file("/opt/clima/config.php")) { exit(1); }
try { getPDO(); exit(1); } catch (InvalidArgumentException $expected) { exit(0); } catch (Throwable $unexpected) { exit(2); }
' >/dev/null 2>&1 || fail 'missing production database settings did not fail closed'
docker exec "$container_name" php -r '
require "/opt/clima/backend/config/openweather.php";
if (climaLoadOpenWeatherApiKey() !== null) { exit(1); }
' >/dev/null 2>&1 || fail 'missing production OpenWeather setting did not fail closed'
pass 'missing production database and OpenWeather configuration fail closed without local fallback'

for path in \
    / /index.html /login.html /signup.html /app.html /forecast.html \
    /assistant-chat.html /alerts.html /recommendations.html /profile.html \
    /profile-edit.html /settings.html /onboarding/location.html \
    /onboarding/welcome.html /onboarding/activity.html \
    /onboarding/weather-sensitive.html /onboarding/notifications.html \
    /style/output.css /style/main.css /scripts/app.js /scripts/location-context.js \
    /style/onboarding-progress.css \
    /assets/images/landing-page.png \
    /assets/images/recommendations/accessories/umbrella.webp; do
    status="$(request_status "$path")"
    [ "$status" = "200" ] || fail "required public page or asset was not served: $path"
done

onboarding_style_type="$(request_content_type /style/onboarding-progress.css)"
case "$onboarding_style_type" in
    text/css*) ;;
    *) fail 'onboarding progress asset was not served with a CSS content type' ;;
esac
pass 'required public pages, styles, scripts, onboarding routes, and image assets are served'
pass 'onboarding progress asset is served with a CSS content type'

# A GET to the intentionally public login endpoint is rejected by its existing method guard before database access.
status="$(request_status /backend/auth/login.php)"
[ "$status" = "405" ] || fail 'an approved public PHP endpoint was not routed to its existing method guard'
pass 'an allowlisted PHP endpoint is reachable and preserves its HTTP method protection'

# The OpenWeather key is absent in this synthetic container, so api.php returns before any provider call.
status="$(request_status /api.php?city=example)"
[ "$status" = "500" ] || fail 'missing-key API request did not stop with the expected safe configuration response'
if ! grep -Fq 'OpenWeather is not configured.' "$temporary_dir/response"; then
    fail 'missing-key API response was not the expected generic message'
fi
pass 'weather endpoint rejects missing API configuration before provider access'

status="$(request_status /location-search.php?city=example)"
[ "$status" = "500" ] || fail 'missing-key location request did not stop with the expected safe configuration response'
pass 'location endpoint rejects missing API configuration before provider access'

for path in \
    /config.php /config.example.php /README.md /package.json /.git/config \
    /backend/config/database.php /backend/config/database_example.php \
    /backend/config/openweather.php /backend/helpers/user.php \
    /backend/python/assistant_engine.py /backend/maintenance/cleanup_api_data.php \
    /database/clima_app_schema.sql \
    /tests/integration/tidb/evidence/automated-results.jsonl \
    /unknown-route /unknown.txt \
    /%2e%2e/opt/clima/backend/python/assistant_engine.py \
    /..%2f..%2fopt%2fclima%2fbackend%2fpython%2fassistant_engine.py; do
    status="$(request_status "$path")"
    [ "$status" != "200" ] || fail "private or unrecognized path was served: $path"
done
pass 'private source, config, development files, and encoded traversal probes are denied'

if [ -n "$diagnostic_base_url" ] || [ -n "$diagnostic_container_name" ] || [ -n "$diagnostic_token" ]; then
    [ -n "$diagnostic_base_url" ] && [ -n "$diagnostic_container_name" ] \
        || fail 'temporary diagnostic container arguments are incomplete'
    [ "${#diagnostic_token}" -eq 64 ] \
        || fail 'CI diagnostic token must be a 64-character synthetic hexadecimal value'
    case "$diagnostic_token" in
        *[!a-f0-9]*) fail 'CI diagnostic token must be lowercase hexadecimal' ;;
    esac

    verify_diagnostic_health_response() {
        response_label="$1"
        diagnostic_case="$2"
        token_mode="$3"
        shift 3
        set -- -H "X-Clima-Proxy-Case: $diagnostic_case" "$@"
        case "$token_mode" in
            correct)
                set -- -H "X-Clima-Proxy-Diagnostic: $diagnostic_token" "$@"
                ;;
            incorrect)
                set -- -H 'X-Clima-Proxy-Diagnostic: 0000000000000000000000000000000000000000000000000000000000000000' "$@"
                ;;
            missing)
                ;;
            *)
                fail 'unknown temporary diagnostic token test mode'
                ;;
        esac
        previous_base_url="$base_url"
        base_url="$diagnostic_base_url"
        request_status /healthz.php --max-time 10 "$@" >/dev/null
        base_url="$previous_base_url"

        response_status="$request_http_status"
        response_curl_exit="$request_curl_exit"
        response_bytes="$(wc -c < "$temporary_dir/response" | tr -d '[:space:]')"
        case "$response_status" in
            [0-9][0-9][0-9]) ;;
            *) response_status='invalid' ;;
        esac

        if cmp -s "$temporary_dir/expected-health-response" "$temporary_dir/response"; then
            response_body_class='exact_ok_newline'
        elif cmp -s "$temporary_dir/expected-health-response-no-newline" "$temporary_dir/response"; then
            response_body_class='missing_final_newline'
        elif [ "$response_bytes" -gt 3 ] \
            && head -c 3 "$temporary_dir/response" \
                | cmp -s "$temporary_dir/expected-health-response" -; then
            response_body_class='extra_bytes_after_ok'
        else
            response_body_class='unexpected_body'
        fi

        if [ "$response_status" = '200' ] && [ "$response_curl_exit" = '0' ] \
            && cmp -s "$temporary_dir/expected-health-response" "$temporary_dir/response"; then
            return 0
        fi

        case "$response_curl_exit" in
            0) response_error_class='none' ;;
            6|7|28|52) response_error_class='network' ;;
            18|23) response_error_class='transfer' ;;
            35) response_error_class='tls' ;;
            55|56) response_error_class='connection_io' ;;
            *) response_error_class='other' ;;
        esac
        fail "$response_label health response mismatch: http_status=$response_status response_bytes=$response_bytes body_class=$response_body_class curl_exit=$response_curl_exit curl_error_class=$response_error_class"
    }

    diagnostic_ready=0
    diagnostic_attempt=0
    while [ "$diagnostic_attempt" -lt 30 ]; do
        diagnostic_status="$(curl --silent --show-error --output "$temporary_dir/diagnostic-response" \
            --write-out '%{http_code}' "$diagnostic_base_url/healthz.php" || printf '000')"
        if [ "$diagnostic_status" = "200" ] \
            && cmp -s "$temporary_dir/expected-health-response" "$temporary_dir/diagnostic-response"; then
            diagnostic_ready=1
            break
        fi
        diagnostic_attempt=$((diagnostic_attempt + 1))
        sleep 1
    done
    [ "$diagnostic_ready" -eq 1 ] || fail 'diagnostic container Apache did not become ready'
    docker logs "$diagnostic_container_name" > "$temporary_dir/diagnostic-container-logs" 2>&1
    if grep -Fq 'Clima proxy diagnostic' "$temporary_dir/diagnostic-container-logs"; then
        fail 'an ordinary health check produced a diagnostic log entry'
    fi

    verify_diagnostic_health_response 'missing-token' baseline missing
    docker logs "$diagnostic_container_name" > "$temporary_dir/diagnostic-container-logs" 2>&1
    if grep -Fq 'Clima proxy diagnostic' "$temporary_dir/diagnostic-container-logs"; then
        fail 'a missing diagnostic token produced a diagnostic log entry'
    fi

    verify_diagnostic_health_response 'incorrect-token' baseline incorrect
    docker logs "$diagnostic_container_name" > "$temporary_dir/diagnostic-container-logs" 2>&1
    if grep -Fq 'Clima proxy diagnostic' "$temporary_dir/diagnostic-container-logs"; then
        fail 'an incorrect diagnostic token produced a diagnostic log entry'
    fi

    verify_diagnostic_health_response 'authorized-diagnostic' xff-chain-sentinel correct \
        -H 'X-Forwarded-Proto: https, http' \
        -H 'X-Forwarded-For: 198.51.100.77, 203.0.113.44'

    diagnostic_logs_ready=0
    diagnostic_log_attempt=0
    while [ "$diagnostic_log_attempt" -lt 20 ]; do
        docker logs "$diagnostic_container_name" > "$temporary_dir/diagnostic-container-logs" 2>&1
        if grep -Fq '"php_remote_addr":' "$temporary_dir/diagnostic-container-logs" \
            && grep -Eq 'connection_peer=[0-9A-Fa-f:.]+ effective_client=[0-9A-Fa-f:.]+' "$temporary_dir/diagnostic-container-logs"; then
            diagnostic_logs_ready=1
            break
        fi
        diagnostic_log_attempt=$((diagnostic_log_attempt + 1))
        sleep 1
    done
    [ "$diagnostic_logs_ready" -eq 1 ] || fail 'authorized diagnostics did not produce both PHP and Apache log entries'

    diagnostic_entry_count="$(grep -Fc 'Clima proxy diagnostic' "$temporary_dir/diagnostic-container-logs" || true)"
    [ "$diagnostic_entry_count" = "2" ] \
        || fail 'authorized request did not produce exactly one PHP and one Apache diagnostic entry'
    grep -F 'Clima proxy diagnostic {' "$temporary_dir/diagnostic-container-logs" \
        | grep -Fq '"case":"xff-chain-sentinel"' \
        || fail 'PHP diagnostic entry did not include the expected validated case'
    grep -F 'Clima proxy diagnostic {' "$temporary_dir/diagnostic-container-logs" \
        | grep -Fq '"apache_peer_log_armed":true' \
        || fail 'PHP diagnostic entry did not confirm the Apache log gate was armed'
    grep -Eq 'Clima proxy diagnostic case=xff-chain-sentinel connection_peer=[0-9A-Fa-f:.]+ effective_client=[0-9A-Fa-f:.]+ method=GET path=/healthz.php status=200' \
        "$temporary_dir/diagnostic-container-logs" \
        || fail 'Apache diagnostic entry did not include both address identities'

    if grep -Fq "$diagnostic_token" "$temporary_dir/diagnostic-container-logs" \
        || grep -Fq 'X-Forwarded-For' "$temporary_dir/diagnostic-container-logs" \
        || grep -Fq 'X-Forwarded-Proto' "$temporary_dir/diagnostic-container-logs" \
        || grep -Fq '198.51.100.77' "$temporary_dir/diagnostic-container-logs" \
        || grep -Fq '203.0.113.44' "$temporary_dir/diagnostic-container-logs" \
        || grep -Fq 'https, http' "$temporary_dir/diagnostic-container-logs"; then
        fail 'captured diagnostic logs contain a token or raw forwarded-header data'
    fi
    pass 'authorized diagnostics produce sanitized PHP and Apache peer/effective-client entries'
fi

printf 'Container verification completed successfully.\n'
