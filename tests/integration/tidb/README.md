# Clima TiDB integration harness (test-only)

This directory is separate from application code. The harness has not been run against TiDB. It is designed to use only the exact disposable schema `clima_integration_test_20261214_c7e92b` and a temporary, instance-prefixed account ending in `.it_c7e92b`.

## Free-tier check before provisioning

TiDB Cloud's current documentation lists the MySQL-compatible Starter free quota as 5 GiB row-based storage, 5 GiB columnar storage, and 50 million Request Units per month per eligible instance. A small seven-table test schema and fewer than ten concurrent test connections do not require a new cluster or paid feature. A $0 spending cap prevents usage-based spend, but quota exhaustion can block new connections or throttle existing ones. Check the existing instance's remaining quota and confirm its spending limit is still $0 in the console before provisioning; this harness cannot inspect the account's remaining quota. See [TiDB Starter plan limits](https://docs.pingcap.com/tidbcloud/select-cluster-tier/) and [Starter creation and spending-limit behavior](https://docs.pingcap.com/tidbcloud/create-tidb-cluster-serverless/).

## One-time disposable schema setup

1. In TiDB Cloud, confirm the target is the existing `clima-db` Starter instance and the spending limit is still `$0`.
2. In the authenticated SQL Editor, confirm `SHOW DATABASES LIKE 'clima_integration_test_20261214_c7e92b';` returns no row. If it exists, stop; do not reuse it.
3. Execute only the first `CREATE DATABASE` statement in `schema.sql`. It intentionally has no `IF NOT EXISTS`; if it fails, stop.
4. Execute the rest of `schema.sql` once, beginning at `USE clima_integration_test_20261214_c7e92b;`. It contains only the seven table definitions copied from `database/clima_app_schema.sql`, with the schema name changed and `IF NOT EXISTS` removed so partial imports fail visibly. Stop if any statement fails. Do not blindly rerun over partial state.
5. Create a test-only runtime account using the TiDB instance prefix shown in its connection details. TiDB Cloud requires that prefix in SQL usernames. Use a newly generated temporary password directly in the authenticated SQL Editor; never reuse the production runtime password.

Example commands (replace only the instance prefix and temporary password inside the SQL Editor; neither value belongs in a source file or conversation):

```sql
CREATE USER 'YOUR_INSTANCE_PREFIX.it_c7e92b' IDENTIFIED BY 'GENERATE_A_NEW_TEMPORARY_PASSWORD';

GRANT SELECT, INSERT, UPDATE ON clima_integration_test_20261214_c7e92b.users TO 'YOUR_INSTANCE_PREFIX.it_c7e92b';
GRANT SELECT, INSERT, UPDATE ON clima_integration_test_20261214_c7e92b.user_profiles TO 'YOUR_INSTANCE_PREFIX.it_c7e92b';
GRANT SELECT, INSERT, UPDATE ON clima_integration_test_20261214_c7e92b.user_preferences TO 'YOUR_INSTANCE_PREFIX.it_c7e92b';
GRANT SELECT, INSERT, DELETE ON clima_integration_test_20261214_c7e92b.chat_history TO 'YOUR_INSTANCE_PREFIX.it_c7e92b';
GRANT SELECT, INSERT, UPDATE, DELETE ON clima_integration_test_20261214_c7e92b.weather_api_cache TO 'YOUR_INSTANCE_PREFIX.it_c7e92b';
GRANT SELECT, INSERT, UPDATE, DELETE ON clima_integration_test_20261214_c7e92b.api_rate_limit_counters TO 'YOUR_INSTANCE_PREFIX.it_c7e92b';
GRANT SELECT, DELETE ON clima_integration_test_20261214_c7e92b.login_attempt_limits TO 'YOUR_INSTANCE_PREFIX.it_c7e92b';

SHOW GRANTS FOR 'YOUR_INSTANCE_PREFIX.it_c7e92b';
```

Do not grant database-wide or global privileges. The temporary account must not have `CREATE`, `ALTER`, `DROP`, `GRANT`, or `DELETE` on `users`, `user_profiles`, or `user_preferences`.

## Seed only the maintenance test rows

Before seeding, verify the seven tables are empty. Then, in the SQL Editor, execute this exact-schema-only insert. These pseudonymous hashes are fixed test markers, not account identifiers:

```sql
INSERT INTO clima_integration_test_20261214_c7e92b.login_attempt_limits
    (account_hash, failed_attempts, window_started_at, locked_until)
VALUES
    (REPEAT('a', 64), 1, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1800 SECOND), NULL),
    (REPEAT('b', 64), 1, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1800 SECOND), DATE_SUB(UTC_TIMESTAMP(), INTERVAL 60 SECOND)),
    (REPEAT('c', 64), 1, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1800 SECOND), NULL),
    (REPEAT('d', 64), 1, UTC_TIMESTAMP(), NULL),
    (REPEAT('e', 64), 1, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1800 SECOND), DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR));
```

The harness requires exactly these five rows in `login_attempt_limits` and no initial fixture records in the other six tables. It refuses to write if the schema, current SQL identity, TLS status, or initial state differs.

## Run once with hidden credential prompts

From the project directory, optionally capture only sanitized JSON-line results to a local temporary evidence file:

```bash
set -o pipefail
bash tests/integration/tidb/run.sh | tee /tmp/clima-tidb-integration-results.jsonl
```

The script prompts for endpoint host, the exact test username twice, the exact schema name twice, CA bundle path, and the temporary test password with echo disabled. It sets `APP_ENV=production`, port `4000`, `utf8mb4`, and the CA path; `getPDO()` therefore cannot fall back to local configuration. The harness creates a synthetic process-local HMAC key for cache/rate-limit fixtures. Worker processes inherit these settings and run the same database/account/TLS guard before writing. There are at most six simultaneous workers and each concurrency phase has a 20-second parent timeout and 15-second barrier timeout. No HIBP or OpenWeather calls are made.

Do not use the production `clima_runtime` account. Do not put credentials in the command, shell history, source files, or logs. The launcher unsets its environment variables on exit. The PHP harness removes its temporary barrier and session files on normal completion, timeout, or worker error.

## Cascade deletion verification (one SQL Editor action)

The runtime account deliberately has no `DELETE` on `users`, so it cannot perform a cascade test. After the harness completes and creates its synthetic cascade fixture, use the authenticated SQL Editor with the explicit disposable schema below to delete only that synthetic parent and verify the child rows disappeared. This does not touch `clima_app`.

```sql
SET @clima_it_cascade_id := (
    SELECT id FROM clima_integration_test_20261214_c7e92b.users
    WHERE email = 'tidb-it-cascade@example.invalid'
);

DELETE FROM clima_integration_test_20261214_c7e92b.users
WHERE id = @clima_it_cascade_id AND @clima_it_cascade_id IS NOT NULL;

SELECT
    @clima_it_cascade_id IS NOT NULL AS fixture_was_found,
    (SELECT COUNT(*) FROM clima_integration_test_20261214_c7e92b.user_profiles WHERE user_id = @clima_it_cascade_id) AS remaining_profiles,
    (SELECT COUNT(*) FROM clima_integration_test_20261214_c7e92b.user_preferences WHERE user_id = @clima_it_cascade_id) AS remaining_preferences,
    (SELECT COUNT(*) FROM clima_integration_test_20261214_c7e92b.chat_history WHERE user_id = @clima_it_cascade_id) AS remaining_chat_rows;
```

Mark cascade DML `PASS` only when `fixture_was_found` is true and all three remaining counts are zero. Otherwise record `FAIL` or `INCONCLUSIVE` and stop.

## Test evidence and cleanup

The harness emits only test ID, objective, expected result, actual result, and status; database exceptions are reduced to SQLSTATE/driver code. Preserve the `.jsonl` output and the cascade verification row for thesis evidence before cleanup. Do not include host, account name, password, SQL output containing user records, or connection diagnostics in the evidence.

After evidence is saved and reviewed, verify `SELECT DATABASE()` and the exact temporary user identity in the SQL Editor before cleanup. Then drop only the exact disposable schema and temporary account (use the exact instance-prefixed test username created above):

```sql
DROP DATABASE clima_integration_test_20261214_c7e92b;
DROP USER 'YOUR_INSTANCE_PREFIX.it_c7e92b';
```

If import, identity validation, or any test fails, stop. Do not rerun against the same partial schema. Inspect only the disposable schema, preserve sanitized failure evidence, then clean it up with the exact-name checks before preparing a new uniquely named test schema.

## Coverage boundaries

- `climaProfilePersistUpdate`, `fetchUserPayload`, `climaAssistantDeleteHistory`, `climaPersistPasswordChange`, `climaRateLimitConsume`, `climaWeatherCache*`, and cleanup helpers execute from application source.
- Registration's three-table transaction, Assistant history insertion/retrieval, preference upsert SQL, and one cascade delete are tested as transaction/query reproductions because the endpoints contain inline SQL or require HTTP context. This is not a full registration endpoint integration test. The registration test does not call Have I Been Pwned.
- The tests use isolated synthetic records and do not test provider requests, HTTP authentication flows, or the real account database.
