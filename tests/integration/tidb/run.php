<?php

declare(strict_types=1);

ini_set('display_errors', '0');
ini_set('log_errors', '0');
error_reporting(0);

require_once __DIR__ . '/../../../backend/config/dbconnection.php';
require_once __DIR__ . '/../../../backend/helpers/user.php';
require_once __DIR__ . '/../../../backend/helpers/profile_update.php';
require_once __DIR__ . '/../../../backend/helpers/assistant_history.php';
require_once __DIR__ . '/../../../backend/helpers/password_change.php';
require_once __DIR__ . '/../../../backend/helpers/login_attempts.php';
require_once __DIR__ . '/../../../backend/helpers/weather_api_cache.php';
require_once __DIR__ . '/../../../backend/helpers/api_rate_limits.php';
require_once __DIR__ . '/common.php';

const CLIMA_TIDB_TEST_TABLES = [
    'users', 'login_attempt_limits', 'weather_api_cache', 'api_rate_limit_counters',
    'user_profiles', 'user_preferences', 'chat_history',
];

$results = [];
$temporaryDirectory = null;
$exitCode = 0;

/** Record only bounded, non-sensitive test evidence. */
function addResult(array &$results, string $id, string $objective, string $expected, string $actual, bool $passed): void
{
    $results[] = climaTidbResult($id, $objective, $expected, $actual, $passed ? 'PASS' : 'FAIL');
}

/** Create a synthetic account only inside the already verified disposable schema. */
function createSyntheticUser(PDO $pdo, string $email, string $hash): int
{
    $insert = $pdo->prepare(
        'INSERT INTO users (full_name, email, password_hash) VALUES (?, ?, ?)'
    );
    $insert->execute(['Clima Integration Fixture', $email, $hash]);
    $userId = (int) $pdo->lastInsertId();
    if ($userId < 1) {
        throw new RuntimeException('A synthetic account ID was not returned.');
    }

    $profile = $pdo->prepare('INSERT INTO user_profiles (user_id) VALUES (?)');
    $profile->execute([$userId]);
    $preferences = $pdo->prepare('INSERT INTO user_preferences (user_id) VALUES (?)');
    $preferences->execute([$userId]);
    return $userId;
}

function spawnBarrierWorkers(string $scenario, array $payloads, string $temporaryDirectory): array
{
    if (count($payloads) < 2 || count($payloads) > 8) {
        throw new RuntimeException('The concurrency worker count is outside its safe bound.');
    }

    $barrierDirectory = $temporaryDirectory . '/' . $scenario . '_' . bin2hex(random_bytes(4));
    if (!mkdir($barrierDirectory, 0700)) {
        throw new RuntimeException('Could not create an isolated worker barrier.');
    }

    $children = [];
    $deadline = microtime(true) + 20.0;
    try {
        foreach ($payloads as $index => $payload) {
            $workerId = $scenario . '_' . $index;
            $command = [PHP_BINARY, __DIR__ . '/worker.php', $scenario, $workerId, $barrierDirectory];
            $descriptors = [
                0 => ['pipe', 'r'],
                1 => ['pipe', 'w'],
                2 => ['pipe', 'w'],
            ];
            $process = proc_open($command, $descriptors, $pipes, __DIR__);
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start a bounded integration worker.');
            }

            $children[$workerId] = ['process' => $process, 'pipes' => $pipes, 'result' => null];
            stream_set_blocking($pipes[2], false);
            $json = json_encode($payload, JSON_THROW_ON_ERROR);
            if (fwrite($pipes[0], $json) !== strlen($json)) {
                throw new RuntimeException('Could not send isolated worker input.');
            }
            fclose($pipes[0]);
            $children[$workerId]['pipes'][0] = null;
        }

        // All workers must reach the barrier before one shared GO signal releases them.
        while (true) {
            $allReady = true;
            foreach (array_keys($children) as $workerId) {
                if (!is_file($barrierDirectory . '/' . $workerId . '.ready')) {
                    $allReady = false;
                    break;
                }
            }
            if ($allReady) {
                break;
            }
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('Concurrent workers did not become ready in time.');
            }
            usleep(20000);
        }

        if (file_put_contents($barrierDirectory . '/go', 'go', LOCK_EX) === false) {
            throw new RuntimeException('Could not release the concurrent worker barrier.');
        }

        $pending = array_fill_keys(array_keys($children), true);
        while ($pending) {
            if (microtime(true) >= $deadline) {
                throw new RuntimeException('A concurrent worker exceeded the 20-second timeout.');
            }

            foreach (array_keys($pending) as $workerId) {
                // Discard bounded diagnostics while workers run so a full stderr pipe cannot block them.
                stream_get_contents($children[$workerId]['pipes'][2], 4096);
                $status = proc_get_status($children[$workerId]['process']);
                if (!$status['running']) {
                    $stdout = stream_get_contents($children[$workerId]['pipes'][1], 2048);
                    // Stderr is drained but never included in the report because a driver may echo connection details.
                    stream_get_contents($children[$workerId]['pipes'][2], 4096);
                    fclose($children[$workerId]['pipes'][1]);
                    fclose($children[$workerId]['pipes'][2]);
                    $decoded = json_decode(is_string($stdout) ? $stdout : '', true);
                    if ($status['exitcode'] !== 0 || !is_array($decoded) || !is_string($decoded['result'] ?? null)) {
                        throw new RuntimeException('A concurrent worker returned an invalid result.');
                    }
                    $children[$workerId]['result'] = $decoded['result'];
                    proc_close($children[$workerId]['process']);
                    $children[$workerId]['process'] = null;
                    $children[$workerId]['pipes'] = [null, null, null];
                    unset($pending[$workerId]);
                }
            }
            if ($pending) {
                usleep(20000);
            }
        }

        return array_column($children, 'result');
    } finally {
        foreach ($children as $child) {
            if (is_resource($child['process'])) {
                $status = proc_get_status($child['process']);
                if ($status['running']) {
                    proc_terminate($child['process'], 9);
                }
                foreach ($child['pipes'] as $pipe) {
                    if (is_resource($pipe)) {
                        fclose($pipe);
                    }
                }
                proc_close($child['process']);
            }
        }

        foreach (glob($barrierDirectory . '/*') ?: [] as $path) {
            if (is_file($path) && dirname($path) === $barrierDirectory) {
                unlink($path);
            }
        }
        rmdir($barrierDirectory);
    }
}

function removeHarnessTemporaryFiles(?string $directory): void
{
    if (!is_string($directory)) {
        return;
    }
    $root = realpath(sys_get_temp_dir());
    $real = realpath($directory);
    if ($root === false || $real === false || dirname($real) !== $root || !str_starts_with(basename($real), 'clima_tidb_it_')) {
        return;
    }

    $sessionDirectory = $real . '/sessions';
    if (is_dir($sessionDirectory)) {
        foreach (glob($sessionDirectory . '/sess_*') ?: [] as $sessionFile) {
            if (is_file($sessionFile) && dirname($sessionFile) === $sessionDirectory) {
                unlink($sessionFile);
            }
        }
        rmdir($sessionDirectory);
    }

    foreach (glob($real . '/*') ?: [] as $path) {
        if (is_file($path) && dirname($path) === $real) {
            unlink($path);
        }
    }
    rmdir($real);
}

try {
    if (PHP_SAPI !== 'cli' || !extension_loaded('pdo_mysql') || !extension_loaded('mysqlnd')) {
        throw new RuntimeException('The CLI PHP runtime is missing a required safe test capability.');
    }
    if (getenv('CLIMA_DB_NAME') !== CLIMA_TIDB_TEST_DATABASE) {
        throw new RuntimeException('The database name is not the explicitly configured disposable test schema.');
    }

    // This key is synthetic and process-local; rate-limit/cache tests never use the production HMAC secret.
    putenv('CLIMA_RATE_LIMIT_HMAC_KEY=' . bin2hex(random_bytes(32)));
    $temporaryDirectory = sys_get_temp_dir() . '/clima_tidb_it_' . bin2hex(random_bytes(6));
    if (!mkdir($temporaryDirectory, 0700) || !mkdir($temporaryDirectory . '/sessions', 0700)) {
        throw new RuntimeException('Could not create protected temporary test storage.');
    }
    putenv('CLIMA_TIDB_TEST_SESSION_DIR=' . $temporaryDirectory . '/sessions');

    $pdo = getPDO();
    climaTidbAssertIsolated($pdo);

    $tableStatement = $pdo->prepare(
        'SELECT TABLE_NAME FROM information_schema.TABLES WHERE TABLE_SCHEMA = ? ORDER BY TABLE_NAME'
    );
    $tableStatement->execute([CLIMA_TIDB_TEST_DATABASE]);
    $tables = array_column($tableStatement->fetchAll(PDO::FETCH_ASSOC), 'TABLE_NAME');
    $expectedTables = CLIMA_TIDB_TEST_TABLES;
    sort($expectedTables);
    climaTidbAssert($tables === $expectedTables, 'The disposable schema does not contain exactly the expected seven tables.');
    addResult($results, 'TI-00', 'Schema, account, TLS, and empty-fixture preflight', 'Exact test schema/account; verified TLS; expected seven tables', 'Preflight identity and schema checks passed.', true);

    $seedHashes = [str_repeat('a', 64), str_repeat('b', 64), str_repeat('c', 64), str_repeat('d', 64), str_repeat('e', 64)];
    $loginSeed = $pdo->query('SELECT account_hash, window_started_at, locked_until FROM login_attempt_limits')->fetchAll(PDO::FETCH_ASSOC);
    climaTidbAssert(count($loginSeed) === 5, 'The isolated login cleanup seed rows are missing or unexpected.');
    $actualHashes = array_column($loginSeed, 'account_hash');
    sort($actualHashes);
    sort($seedHashes);
    climaTidbAssert($actualHashes === $seedHashes, 'Unexpected login-attempt rows are present in the disposable schema.');
    foreach (['users', 'weather_api_cache', 'api_rate_limit_counters', 'user_profiles', 'user_preferences', 'chat_history'] as $table) {
        $count = (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
        climaTidbAssert($count === 0, 'Unexpected fixture rows exist before this one-shot test run.');
    }

    $fixtureHash = password_hash('synthetic fixture only ' . bin2hex(random_bytes(8)), PASSWORD_ARGON2ID);
    if (!is_string($fixtureHash)) {
        throw new RuntimeException('Could not create a synthetic fixture hash.');
    }

    // This deliberately reproduces the endpoint's three-table transaction without calling HIBP or the HTTP endpoint.
    $registrationEmail = 'tidb-it-registration@example.invalid';
    $pdo->beginTransaction();
    $registerUser = $pdo->prepare('INSERT INTO users (full_name, email, password_hash, session_version) VALUES (?, ?, ?, 1)');
    $registerUser->execute(['Registration Fixture', $registrationEmail, $fixtureHash]);
    $registrationId = (int) $pdo->lastInsertId();
    $profileInsert = $pdo->prepare('INSERT INTO user_profiles (user_id, default_location, main_activity) VALUES (?, ?, ?)');
    $profileInsert->execute([$registrationId, '', '']);
    $preferenceInsert = $pdo->prepare('INSERT INTO user_preferences (user_id, unit_system, theme) VALUES (?, ?, ?)');
    $preferenceInsert->execute([$registrationId, 'Metric', 'light']);
    $pdo->commit();
    $registrationState = $pdo->prepare(
        'SELECT u.session_version, p.default_location, p.main_activity, pr.unit_system, pr.theme
         FROM users u JOIN user_profiles p ON p.user_id = u.id JOIN user_preferences pr ON pr.user_id = u.id
         WHERE u.id = ?'
    );
    $registrationState->execute([$registrationId]);
    $registration = $registrationState->fetch(PDO::FETCH_ASSOC);
    climaTidbAssert(
        is_array($registration) && (int) $registration['session_version'] === 1 &&
        $registration['default_location'] === '' && $registration['main_activity'] === '' &&
        $registration['unit_system'] === 'Metric' && $registration['theme'] === 'light',
        'The registration transaction fixture did not persist its expected defaults.'
    );
    addResult($results, 'TI-01a', 'Registration transaction commit', 'User, profile, and preference rows commit together with current defaults', 'All three synthetic rows and expected defaults are present.', true);

    $rollbackEmail = 'tidb-it-rollback@example.invalid';
    $rollbackId = null;
    $pdo->beginTransaction();
    try {
        $registerUser->execute(['Rollback Fixture', $rollbackEmail, $fixtureHash]);
        $rollbackId = (int) $pdo->lastInsertId();
        $profileInsert->execute([$rollbackId, '', '']);
        $preferenceInsert->execute([$rollbackId, 'Metric', 'light']);
        // A duplicate profile key forces a deterministic failure after all three inserts.
        $profileInsert->execute([$rollbackId, '', '']);
        throw new RuntimeException('The deliberate duplicate profile constraint was not enforced.');
    } catch (PDOException $error) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        if (!climaTidbIsConstraintError($error)) {
            throw $error;
        }
    }
    $rollbackCheck = $pdo->prepare(
        'SELECT
            (SELECT COUNT(*) FROM users WHERE email = ?) AS user_rows,
            (SELECT COUNT(*) FROM user_profiles WHERE user_id = ?) AS profile_rows,
            (SELECT COUNT(*) FROM user_preferences WHERE user_id = ?) AS preference_rows'
    );
    $rollbackCheck->execute([$rollbackEmail, $rollbackId ?? 0, $rollbackId ?? 0]);
    $rolledBack = $rollbackCheck->fetch(PDO::FETCH_ASSOC);
    climaTidbAssert(
        is_array($rolledBack) && (int) $rolledBack['user_rows'] === 0 &&
        (int) $rolledBack['profile_rows'] === 0 && (int) $rolledBack['preference_rows'] === 0,
        'The failed registration transaction left partial rows.'
    );
    addResult($results, 'TI-01b', 'Registration transaction rollback', 'A post-insert constraint failure removes all transaction rows', 'No partial account, profile, or preference rows remain.', true);

    $duplicateRejected = false;
    try {
        $registerUser->execute(['Duplicate Fixture', $registrationEmail, $fixtureHash]);
    } catch (PDOException $error) {
        $duplicateRejected = climaTidbIsConstraintError($error);
    }
    climaTidbAssert($duplicateRejected, 'The unique email constraint accepted a duplicate.');
    $invalidForeignKeyRejected = false;
    try {
        $profileInsert->execute([2147483647, '', '']);
    } catch (PDOException $error) {
        $invalidForeignKeyRejected = climaTidbIsConstraintError($error);
    }
    climaTidbAssert($invalidForeignKeyRejected, 'A profile row with a missing parent was accepted.');

    $fkStatement = $pdo->prepare(
        "SELECT TABLE_NAME, DELETE_RULE FROM information_schema.REFERENTIAL_CONSTRAINTS
         WHERE CONSTRAINT_SCHEMA = ? ORDER BY TABLE_NAME"
    );
    $fkStatement->execute([CLIMA_TIDB_TEST_DATABASE]);
    $foreignKeys = $fkStatement->fetchAll(PDO::FETCH_ASSOC);
    climaTidbAssert(count($foreignKeys) === 3, 'Expected exactly three user-scoped cascade constraints.');
    $cascadeTables = ['chat_history', 'user_preferences', 'user_profiles'];
    $actualCascadeTables = array_column($foreignKeys, 'TABLE_NAME');
    sort($cascadeTables);
    sort($actualCascadeTables);
    climaTidbAssert($actualCascadeTables === $cascadeTables, 'The expected child tables are not all protected by foreign keys.');
    foreach ($foreignKeys as $foreignKey) {
        climaTidbAssert(strtoupper((string) $foreignKey['DELETE_RULE']) === 'CASCADE', 'A test-schema foreign key lacks cascade deletion.');
    }

    $uniqueIndexes = $pdo->prepare(
        'SELECT TABLE_NAME, COLUMN_NAME, NON_UNIQUE FROM information_schema.STATISTICS
         WHERE TABLE_SCHEMA = ? AND ((TABLE_NAME = ? AND COLUMN_NAME = ?)
             OR (TABLE_NAME IN (?, ?) AND COLUMN_NAME = ?))'
    );
    $uniqueIndexes->execute([
        CLIMA_TIDB_TEST_DATABASE, 'users', 'email', 'user_profiles', 'user_preferences', 'user_id',
    ]);
    $uniqueIndexRows = $uniqueIndexes->fetchAll(PDO::FETCH_ASSOC);
    climaTidbAssert(count($uniqueIndexRows) === 3, 'Expected three email/user_id uniqueness indexes.');
    foreach ($uniqueIndexRows as $indexRow) {
        climaTidbAssert((int) $indexRow['NON_UNIQUE'] === 0, 'A required unique index was not marked unique.');
    }

    $jsonPrefs = json_encode(['Traveler', 'Tromsø'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $jsonContext = json_encode(['recommendation_cards' => [['category' => 'clothing']], 'city' => 'Tromsø'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $jsonUpdate = $pdo->prepare('UPDATE user_profiles SET personal_tags = ? WHERE user_id = ?');
    $jsonUpdate->execute([$jsonPrefs, $registrationId]);
    $jsonPreference = $pdo->prepare('UPDATE user_preferences SET activities = ?, weather_sensitivities = ? WHERE user_id = ?');
    $jsonPreference->execute([$jsonPrefs, json_encode(['Sensitive to Cold'], JSON_THROW_ON_ERROR), $registrationId]);
    $jsonChat = $pdo->prepare(
        'INSERT INTO chat_history (user_id, user_prompt, weather_context, assistant_response, created_at)
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $jsonChat->execute([$registrationId, 'Synthetic history fixture', $jsonContext, 'Synthetic response']);
    $jsonRead = $pdo->prepare(
        'SELECT p.personal_tags, pr.activities, pr.weather_sensitivities, h.weather_context
         FROM user_profiles p JOIN user_preferences pr ON pr.user_id = p.user_id
         JOIN chat_history h ON h.user_id = p.user_id WHERE p.user_id = ?'
    );
    $jsonRead->execute([$registrationId]);
    $jsonRows = $jsonRead->fetch(PDO::FETCH_ASSOC);
    climaTidbAssert(is_array($jsonRows), 'JSON fixture rows could not be read back.');
    foreach (['personal_tags', 'activities', 'weather_sensitivities', 'weather_context'] as $field) {
        $decoded = json_decode((string) $jsonRows[$field], true, 32, JSON_THROW_ON_ERROR);
        climaTidbAssert(is_array($decoded), 'A representative native JSON value did not round-trip.');
    }
    climaTidbAssert(str_contains((string) $jsonRows['personal_tags'], 'Tromsø'), 'Unicode JSON text was not preserved.');
    addResult($results, 'TI-02', 'Constraints, defaults, and JSON compatibility', 'Unique/FK constraints reject invalid writes; cascade metadata and JSON/Unicode round-trip', 'Duplicate and orphan rows were rejected; schema reports three CASCADE rules; JSON values round-tripped.', true);

    $profileId = createSyntheticUser($pdo, 'tidb-it-profile@example.invalid', $fixtureHash);
    $defaultRead = $pdo->prepare(
        'SELECT u.session_version, p.default_location, p.main_activity, pr.unit_system, pr.theme
         FROM users u JOIN user_profiles p ON p.user_id = u.id
         JOIN user_preferences pr ON pr.user_id = u.id WHERE u.id = ?'
    );
    $defaultRead->execute([$profileId]);
    $profileDefaults = $defaultRead->fetch(PDO::FETCH_ASSOC);
    climaTidbAssert(
        is_array($profileDefaults) && (int) $profileDefaults['session_version'] === 1 &&
        $profileDefaults['default_location'] === '' && $profileDefaults['main_activity'] === '' &&
        $profileDefaults['unit_system'] === 'Metric' && $profileDefaults['theme'] === 'light',
        'The schema defaults for a minimal user/profile/preferences insert did not match.'
    );
    $profileValues = climaProfileValidateUpdateData([
        'name' => 'Profile Fixture',
        'email' => 'tidb-it-profile@example.invalid',
        'location' => 'Paris, France',
        'activity' => '',
        'bio' => 'Synthetic TiDB persistence fixture.',
        'personalTags' => ['Student'],
        'units' => 'Metric',
        'theme' => 'light',
        'notifications' => ['rain' => false],
    ]);
    $updatedPayload = climaProfilePersistUpdate($pdo, $profileId, $profileValues);
    climaTidbAssert(
        ($updatedPayload['location'] ?? null) === 'Paris, France' &&
        ($updatedPayload['activity'] ?? null) === '' &&
        ($updatedPayload['bio'] ?? null) === 'Synthetic TiDB persistence fixture.',
        'The application profile helper did not return persisted synthetic values.'
    );

    // This is the same allowlisted upsert form used by update_preferences.php, tested as SQL rather than HTTP endpoint behavior.
    $activityJson = json_encode(['Traveler'], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
    $preferenceUpsert = $pdo->prepare(
        'INSERT INTO user_preferences (user_id, profile_personalization, activities)
         VALUES (?, 1, ?)
         ON DUPLICATE KEY UPDATE profile_personalization = 1, updated_at = NOW(), activities = VALUES(activities)'
    );
    $preferenceUpsert->execute([$profileId, $activityJson]);
    $preferenceRead = $pdo->prepare('SELECT activities FROM user_preferences WHERE user_id = ?');
    $preferenceRead->execute([$profileId]);
    climaTidbAssert(json_decode((string) $preferenceRead->fetchColumn(), true) === ['Traveler'], 'The preference upsert did not persist its JSON list.');
    addResult($results, 'TI-03', 'Profile and preference persistence', 'Application profile helper and existing preference upsert persist isolated values', 'Profile payload reload and preference JSON upsert matched the synthetic fixture.', true);

    $historyOwner = createSyntheticUser($pdo, 'tidb-it-history-owner@example.invalid', $fixtureHash);
    $historyOther = createSyntheticUser($pdo, 'tidb-it-history-other@example.invalid', $fixtureHash);
    $historyInsert = $pdo->prepare(
        'INSERT INTO chat_history (user_id, user_prompt, weather_context, assistant_response, created_at)
         VALUES (?, ?, ?, ?, UTC_TIMESTAMP())'
    );
    $historySnapshot = json_encode(['recommendation_cards' => [['category' => 'rain', 'title' => 'Fixture']]], JSON_THROW_ON_ERROR);
    $historyInsert->execute([$historyOwner, 'Owner fixture prompt', $historySnapshot, 'Owner fixture reply']);
    $historyInsert->execute([$historyOther, 'Other fixture prompt', null, 'Other fixture reply']);
    $historyRead = $pdo->prepare(
        'SELECT id, user_prompt, assistant_response, weather_context, created_at
         FROM (SELECT id, user_prompt, assistant_response, weather_context, created_at
               FROM chat_history WHERE user_id = ? ORDER BY created_at DESC, id DESC LIMIT 100)
         latest_messages ORDER BY created_at ASC, id ASC'
    );
    $historyRead->execute([$historyOwner]);
    $ownerHistory = $historyRead->fetchAll(PDO::FETCH_ASSOC);
    climaTidbAssert(count($ownerHistory) === 1 && $ownerHistory[0]['user_prompt'] === 'Owner fixture prompt', 'History retrieval crossed user scope.');
    climaTidbAssert(json_decode((string) $ownerHistory[0]['weather_context'], true)['recommendation_cards'][0]['category'] === 'rain', 'The stored recommendation snapshot did not survive retrieval.');
    $deletedHistory = climaAssistantDeleteHistory($pdo, $historyOwner);
    $otherHistoryCount = $pdo->prepare('SELECT COUNT(*) FROM chat_history WHERE user_id = ?');
    $otherHistoryCount->execute([$historyOther]);
    climaTidbAssert($deletedHistory === 1 && (int) $otherHistoryCount->fetchColumn() === 1, 'History deletion was not scoped to its owner.');
    addResult($results, 'TI-04', 'Assistant history and user isolation', 'History snapshot retrieves by owner and helper deletes only that owner\'s rows', 'Owner history was deleted; the other synthetic user\'s history remained.', true);

    $passwordOwner = createSyntheticUser($pdo, 'tidb-it-password@example.invalid', $fixtureHash);
    $unaffectedOwner = createSyntheticUser($pdo, 'tidb-it-password-other@example.invalid', $fixtureHash);
    $passwordOriginal = password_hash('synthetic original ' . bin2hex(random_bytes(8)), PASSWORD_ARGON2ID);
    $passwordA = password_hash('synthetic candidate A ' . bin2hex(random_bytes(8)), PASSWORD_ARGON2ID);
    $passwordB = password_hash('synthetic candidate B ' . bin2hex(random_bytes(8)), PASSWORD_ARGON2ID);
    $setOriginal = $pdo->prepare('UPDATE users SET password_hash = ?, session_version = 1 WHERE id = ?');
    $setOriginal->execute([$passwordOriginal, $passwordOwner]);
    $otherBefore = $pdo->prepare('SELECT password_hash, session_version FROM users WHERE id = ?');
    $otherBefore->execute([$unaffectedOwner]);
    $otherInitial = $otherBefore->fetch(PDO::FETCH_ASSOC);
    $passwordPayloads = [];
    foreach ([$passwordA, $passwordB] as $newHash) {
        $passwordPayloads[] = [
            'user_id' => $passwordOwner,
            'session_version' => 1,
            'original_hash' => $passwordOriginal,
            'new_hash' => $newHash,
        ];
    }
    $passwordResults = spawnBarrierWorkers('password', $passwordPayloads, $temporaryDirectory);
    climaTidbAssert(count(array_filter($passwordResults, static fn($result) => str_starts_with($result, 'password_changed_2'))) === 1, 'Exactly one concurrent password update did not succeed.');
    climaTidbAssert(count(array_filter($passwordResults, static fn($result) => $result === 'password_conflict')) === 1, 'The stale password update did not conflict.');
    $passwordAfter = $pdo->prepare('SELECT password_hash, session_version FROM users WHERE id = ?');
    $passwordAfter->execute([$passwordOwner]);
    $winner = $passwordAfter->fetch(PDO::FETCH_ASSOC);
    climaTidbAssert(
        is_array($winner) && (int) $winner['session_version'] === 2 &&
        in_array($winner['password_hash'], [$passwordA, $passwordB], true),
        'The concurrent password result has an unexpected credential or session version.'
    );
    $otherBefore->execute([$unaffectedOwner]);
    climaTidbAssert($otherBefore->fetch(PDO::FETCH_ASSOC) === $otherInitial, 'Password concurrency changed a different synthetic account.');

    $sessionDirectory = $temporaryDirectory . '/sessions';
    session_save_path($sessionDirectory);
    $_SERVER['REQUEST_METHOD'] = 'CLI';
    startClimaSession();
    $_SESSION = [
        'user_id' => $passwordOwner,
        'session_version' => 1,
        'clima_authenticated_at' => time(),
        'clima_last_activity_at' => time(),
    ];
    $staleRejected = false;
    try {
        climaValidateAuthenticatedSession($pdo, false);
    } catch (ClimaSessionRejectedException) {
        $staleRejected = true;
    }
    climaTidbAssert($staleRejected, 'The shared session guard accepted the stale session version.');
    addResult($results, 'TI-05', 'Concurrent password changes and session version', 'One CAS update wins; stale request conflicts; old version is rejected; other account is unchanged', 'One worker won, one conflicted, stored version advanced once, and the shared guard rejected version 1.', true);

    $rateScope = 'it_rate_counter';
    $rateBucket = hash('sha256', 'clima-integration-test-rate-bucket');
    $ratePayload = [
        'scope' => $rateScope,
        'bucket_key' => $rateBucket,
        'limit' => 3,
        'window_seconds' => 600,
    ];
    $rateResults = spawnBarrierWorkers('rate_limit', array_fill(0, 6, $ratePayload), $temporaryDirectory);
    climaTidbAssert(count(array_filter($rateResults, static fn($result) => $result === 'allowed')) === 3, 'The concurrent fixed-window rate limit admitted an unexpected count.');
    climaTidbAssert(count(array_filter($rateResults, static fn($result) => $result === 'blocked')) === 3, 'The concurrent fixed-window rate limit blocked an unexpected count.');
    $rateCount = $pdo->prepare('SELECT request_count FROM api_rate_limit_counters WHERE scope = ? AND bucket_key = ? AND window_seconds = ?');
    $rateCount->execute([$rateScope, $rateBucket, 600]);
    climaTidbAssert((int) $rateCount->fetchColumn() === 3, 'The stored concurrent rate-limit count does not equal the accepted request count.');
    addResult($results, 'TI-06', 'Concurrent API rate-limit counter updates', 'Six simultaneous operations produce exactly three accepted requests and a count of three', 'The real helper serialized the six workers at the configured test limit.', true);

    $cacheKey = hash('sha256', 'clima-integration-test-refresh-lease');
    $leaseResults = spawnBarrierWorkers('cache_lease', array_fill(0, 4, ['cache_key' => $cacheKey]), $temporaryDirectory);
    climaTidbAssert(count(array_filter($leaseResults, static fn($result) => $result === 'lease_acquired')) === 1, 'More than one concurrent worker acquired the cache lease.');
    climaTidbAssert(count(array_filter($leaseResults, static fn($result) => $result === 'lease_busy')) === 3, 'Unexpected workers failed to observe the active cache lease.');
    $leaseRead = $pdo->prepare('SELECT refresh_token FROM weather_api_cache WHERE cache_key = ?');
    $leaseRead->execute([$cacheKey]);
    $oldToken = $leaseRead->fetchColumn();
    climaTidbAssert(is_string($oldToken) && preg_match('/^[a-f0-9]{32}$/D', $oldToken) === 1, 'The acquired lease token is invalid.');
    $expireLease = $pdo->prepare('UPDATE weather_api_cache SET refresh_until = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND) WHERE cache_key = ? AND refresh_token = ?');
    $expireLease->execute([$cacheKey, $oldToken]);
    $newToken = climaWeatherCacheAcquireRefreshLease($pdo, $cacheKey, 'current_weather', 30);
    climaTidbAssert(is_string($newToken) && $newToken !== $oldToken, 'A new lease was not acquired after expiry.');
    $staleStoreAccepted = climaWeatherCacheStore($pdo, $cacheKey, 'current_weather', ['fixture' => 'stale'], 600, $oldToken, false);
    climaWeatherCacheReleaseRefreshLease($pdo, $cacheKey, $oldToken);
    $leaseRead->execute([$cacheKey]);
    climaTidbAssert($staleStoreAccepted === false && $leaseRead->fetchColumn() === $newToken, 'A stale token altered or released the newer lease.');
    climaTidbAssert(
        climaWeatherCacheStore($pdo, $cacheKey, 'current_weather', ['fixture' => 'current', 'label' => 'Tromsø'], 600, $newToken, false),
        'The current lease owner could not store its fixture payload.'
    );
    $cached = climaWeatherCacheGet($pdo, $cacheKey);
    climaTidbAssert(($cached['fixture'] ?? null) === 'current' && ($cached['label'] ?? null) === 'Tromsø', 'The current cache payload did not round-trip.');
    addResult($results, 'TI-07', 'Weather-cache refresh lease and stale-token protection', 'One lease owner; expired lease can be replaced; stale token cannot store/release new lease', 'Concurrent acquisition, stale-token guard, and current payload retrieval passed.', true);

    $expiredCacheKey = hash('sha256', 'clima-integration-test-expired-cache');
    $seedExpiredCache = $pdo->prepare(
        'INSERT INTO weather_api_cache
            (cache_key, cache_type, payload_json, expires_at, refresh_token, refresh_until, created_at, updated_at)
         VALUES (?, ?, NULL, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND), NULL, NULL, UTC_TIMESTAMP(), UTC_TIMESTAMP())'
    );
    $seedExpiredCache->execute([$expiredCacheKey, 'current_weather']);
    $expiredRateBucket = hash('sha256', 'clima-integration-test-expired-rate');
    $seedExpiredRate = $pdo->prepare(
        'INSERT INTO api_rate_limit_counters
            (scope, bucket_key, window_seconds, window_start_epoch, request_count, expires_at, created_at, updated_at)
         VALUES (?, ?, 600, 1, 1, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND), UTC_TIMESTAMP(), UTC_TIMESTAMP())'
    );
    $seedExpiredRate->execute(['it_expired_cleanup', $expiredRateBucket]);
    $cleanupRows = climaCleanupExpiredApiData($pdo, 10);
    climaTidbAssert(
        is_array($cleanupRows) && ($cleanupRows['cache_rows'] ?? null) === 1 &&
        ($cleanupRows['rate_limit_rows'] ?? null) === 1,
        'The application cleanup helper did not remove the bounded expired cache and rate rows.'
    );
    $loginDeletedFirst = climaCleanupExpiredLoginAttempts($pdo, 2);
    $expiredCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM login_attempt_limits WHERE account_hash IN (REPEAT('a',64), REPEAT('b',64), REPEAT('c',64))"
    )->fetchColumn();
    $activeCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM login_attempt_limits WHERE account_hash IN (REPEAT('d',64), REPEAT('e',64))"
    )->fetchColumn();
    climaTidbAssert($loginDeletedFirst === 2 && $expiredCount === 1 && $activeCount === 2, 'The bounded login cleanup did not preserve active rows.');
    $loginDeletedSecond = climaCleanupExpiredLoginAttempts($pdo, 2);
    $expiredRemaining = (int) $pdo->query(
        "SELECT COUNT(*) FROM login_attempt_limits WHERE account_hash IN (REPEAT('a',64), REPEAT('b',64), REPEAT('c',64))"
    )->fetchColumn();
    climaTidbAssert($loginDeletedSecond === 1 && $expiredRemaining === 0, 'The second bounded cleanup did not remove the last expired row.');
    addResult($results, 'TI-08', 'Conditional bounded maintenance cleanup', 'Expired rows removed in bounded batches; active login protection retained', 'API cleanup helper ran; login cleanup removed 2 then 1 expired row and retained both active rows.', true);

    $ddlRejected = false;
    try {
        // A temporary table leaves no persistent object even if the deny check unexpectedly succeeds.
        $pdo->exec('CREATE TEMPORARY TABLE clima_tidb_permission_probe (probe_id INT PRIMARY KEY)');
    } catch (PDOException $error) {
        $ddlRejected = climaTidbIsDdlDenied($error);
    }
    climaTidbAssert($ddlRejected, 'The runtime test account unexpectedly has temporary-table permission.');
    addResult($results, 'TI-09', 'Runtime permission enforcement', 'Runtime can use approved table DML but cannot create temporary tables or schema objects', 'A temporary-table DDL probe was rejected with a server access-denied code.', true);

    $cascadeEmail = 'tidb-it-cascade@example.invalid';
    $cascadeId = createSyntheticUser($pdo, $cascadeEmail, $fixtureHash);
    $cascadeChat = $pdo->prepare(
        'INSERT INTO chat_history (user_id, user_prompt, weather_context, assistant_response, created_at)
         VALUES (?, ?, NULL, ?, UTC_TIMESTAMP())'
    );
    $cascadeChat->execute([$cascadeId, 'Cascade fixture', 'Cascade fixture']);
    $results[] = climaTidbResult(
        'TI-02-CASCADE',
        'Foreign-key cascade DML (admin SQL Editor follow-up required)',
        'Deleting only the synthetic parent in the exact disposable schema removes its profile, preferences, and chat row',
        'Fixture created; run the isolated SQL Editor verification shown in README before marking PASS.',
        'INCONCLUSIVE'
    );

} catch (Throwable $error) {
    if (isset($pdo) && $pdo instanceof PDO && $pdo->inTransaction()) {
        try {
            $pdo->rollBack();
        } catch (Throwable) {
            // Report the sanitized failure below; local temporary artifacts are still removed.
        }
    }
    $exitCode = 1;
    $results[] = climaTidbResult(
        'TI-ABORT',
        'Safe preflight or integration run',
        'All writes remain inside the exact approved disposable schema and account',
        climaTidbSafeFailure($error),
        'INCONCLUSIVE'
    );
} finally {
    if (session_status() === PHP_SESSION_ACTIVE) {
        session_write_close();
    }
    removeHarnessTemporaryFiles($temporaryDirectory);
}

foreach ($results as $result) {
    echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
}
exit($exitCode);
