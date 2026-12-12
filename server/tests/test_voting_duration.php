<?php
/**
 * Test Suite for Voting Duration & Server-Side Time Enforcement
 * Tests:
 * 1. Storing start & end timestamps accurately in database (UTC normalization)
 * 2. Rejecting invalid schedules (end_at <= start_at or bad format)
 * 3. Server-side period validation (scheduled, active, ended, disabled)
 * 4. Rejecting votes after period ends (exact second boundary)
 * 5. Preventing frontend time manipulation (spoofed client_time, tampered HMAC form_token)
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/models/Interaction.php';

echo "=== RUNNING VOTING DURATION & SERVER-TIME VALIDATION TESTS ===" . PHP_EOL;

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->exec("
    CREATE TABLE users (
        id VARCHAR(50) PRIMARY KEY,
        username VARCHAR(50) NOT NULL UNIQUE,
        email VARCHAR(255) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(20) NOT NULL DEFAULT 'User',
        created_at DATETIME NOT NULL
    );
    CREATE TABLE interactions (
        id VARCHAR(50) PRIMARY KEY,
        owner_id VARCHAR(50) NOT NULL,
        kind VARCHAR(20) NOT NULL,
        title VARCHAR(255) NOT NULL,
        description TEXT NOT NULL,
        slug VARCHAR(100) NOT NULL UNIQUE,
        active INTEGER NOT NULL DEFAULT 1,
        start VARCHAR(30) NULL,
        end VARCHAR(30) NULL,
        options TEXT NOT NULL,
        recommendation_enabled INTEGER NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL
    );
");

Interaction::ensureTablesExist($db);

// -----------------------------------------------------------------------------
// Test 1: Store start_at & end_at (with timezone conversion -> UTC)
// -----------------------------------------------------------------------------
$now = time();
$startIso = gmdate('Y-m-d\TH:i:s+07:00', $now - 600 + (7 * 3600)); // 10 mins ago in +07:00
$endIso = gmdate('Y-m-d\TH:i:s+07:00', $now + 600 + (7 * 3600));   // 10 mins from now in +07:00

$created = Interaction::create($db, [
    'kind' => 'vote',
    'title' => 'Voting Durasi Ketat',
    'description' => 'Test periode',
    'start_at' => $startIso,
    'end_at' => $endIso,
    'options' => ['Ya', 'Tidak'],
], 'u_1');

$row = Interaction::findById($db, $created['id']);
assert(!empty($row['start_at']) && !empty($row['end_at']), "start_at and end_at must be saved in database");
assert($row['start_at'] === gmdate('Y-m-d H:i:s', $now - 600), "start_at must be normalized to UTC");
assert($row['end_at'] === gmdate('Y-m-d H:i:s', $now + 600), "end_at must be normalized to UTC");
echo "✅ Test 1: Start and end timestamps stored accurately in UTC" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 2: Reject invalid duration ranges (end_at <= start_at)
// -----------------------------------------------------------------------------
$invalidCaught = false;
try {
    Interaction::create($db, [
        'kind' => 'vote',
        'title' => 'Voting Invalid Range',
        'start_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 1000),
        'end_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 500),
        'options' => ['A', 'B'],
    ], 'u_1');
} catch (InvalidArgumentException $e) {
    $invalidCaught = true;
}
assert($invalidCaught === true, "Must reject end_at <= start_at");
echo "✅ Test 2: Invalid schedule (end_at <= start_at) properly rejected" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 3: Server-time validation across scheduled / active / ended / disabled
// -----------------------------------------------------------------------------
$beforeStart = $now - 601;
$duringWindow = $now;
$exactEnd = $now + 600;
$afterEnd = $now + 601;

$stScheduled = Interaction::getPeriodStatus($row, $beforeStart);
assert($stScheduled['status'] === 'scheduled' && $stScheduled['is_closed'] === true, "Before start_at must be scheduled & closed");

$stActive = Interaction::getPeriodStatus($row, $duringWindow);
assert($stActive['status'] === 'active' && $stActive['is_open'] === true && $stActive['is_closed'] === false, "Inside window must be active & open");
assert($stActive['remaining_seconds'] === 600, "Remaining seconds must equal 600");

$stExactEnd = Interaction::getPeriodStatus($row, $exactEnd);
assert($stExactEnd['status'] === 'active' && $stExactEnd['is_open'] === true, "At exact end_at second voting is still valid");

$stEnded = Interaction::getPeriodStatus($row, $afterEnd);
assert($stEnded['status'] === 'ended' && $stEnded['is_closed'] === true && $stEnded['is_open'] === false, "After end_at voting MUST be ended & rejected");
echo "✅ Test 3: Server-time period transitions (scheduled -> active -> ended) verified down to the second" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 4: Date-only schedule normalization (YYYY-MM-DD -> 00:00:00 .. 23:59:59 UTC)
// -----------------------------------------------------------------------------
$dateOnly = Interaction::create($db, [
    'kind' => 'vote',
    'title' => 'Voting Harian',
    'start' => '2026-12-07',
    'end' => '2026-12-08',
    'options' => ['A', 'B'],
], 'u_1');
$dateRow = Interaction::findById($db, $dateOnly['id']);
assert($dateRow['start_at'] === '2026-12-07 00:00:00' && $dateRow['end_at'] === '2026-12-08 23:59:59', "Date-only schedule must expand cleanly to day boundaries");
echo "✅ Test 4: Date-only start/end schedule expansion verified" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 5: Prevent Frontend Time Manipulation
// -----------------------------------------------------------------------------
$publicData = Interaction::formatPublic($row);
$validToken = $publicData['form_token'];

// 5a. Legitimate signed form_token passes
assert(Interaction::detectClientTimeManipulation(['form_token' => $validToken], $row['slug'], $now) === null, "Valid HMAC form_token must pass");

// 5b. Tampered HMAC form_token rejected
$tamperedToken = substr($validToken, 0, -4) . '0000';
assert(Interaction::detectClientTimeManipulation(['form_token' => $tamperedToken], $row['slug'], $now) !== null, "Tampered form_token must be rejected");

// 5c. Backdated or future spoofed client_time / submitted_at rejected
assert(Interaction::detectClientTimeManipulation(['client_time' => $now - 3600], $row['slug'], $now) !== null, "Backdated client_time (>5m) must be rejected as manipulation");
assert(Interaction::detectClientTimeManipulation(['submitted_at' => gmdate('Y-m-d\TH:i:s\Z', $now + 3600)], $row['slug'], $now) !== null, "Future submitted_at must be rejected as manipulation");

// 5d. Server rejects expired vote even if payload claims fake active/early client_time
$endedVoteRow = $row;
$endedVoteRow['end_at'] = gmdate('Y-m-d H:i:s', $now - 10);
assert(Interaction::isClosed($endedVoteRow, $now) === true, "Expired vote MUST remain closed by server time regardless of frontend state");
echo "✅ Test 5: Frontend time manipulation checks (HMAC form_token & spoofed client timestamps) verified" . PHP_EOL;

echo "🎉 ALL VOTING DURATION TESTS PASSED SUCCESSFULLY!" . PHP_EOL;
