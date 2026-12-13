<?php
/**
 * Test Suite for User Warning System (Sistem Peringatan Pengguna)
 * Tests:
 * 1. Recording violation history in `user_violations`
 * 2. Computing cumulative warning points & levels (Level 0 -> 1 -> 2 -> 3 -> 4)
 * 3. Applying progressive consequences:
 *    - Level 1: Written warning notification
 *    - Level 2: Feature restriction cooldown (blocks submit & create_interaction)
 *    - Level 3: Temporary suspension (revokes active sessions & blocks auth)
 *    - Level 4: Permanent ban
 * 4. Auto-expiry of temporary cooldown/suspension
 * 5. Resolving/pardoning a violation & recalculating sanction level
 * 6. Tracking & restricting non-authenticated public IP actors
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/models/User.php';
require_once __DIR__ . '/../src/models/Session.php';
require_once __DIR__ . '/../src/models/Notification.php';
require_once __DIR__ . '/../src/models/WarningSystem.php';

echo "=== RUNNING USER WARNING SYSTEM TESTS ===" . PHP_EOL;

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

$db->exec("
    CREATE TABLE users (
        id VARCHAR(50) PRIMARY KEY,
        username VARCHAR(50) NOT NULL UNIQUE,
        email VARCHAR(255) NOT NULL UNIQUE,
        password_hash VARCHAR(255) NOT NULL,
        role VARCHAR(20) NOT NULL DEFAULT 'User',
        bio VARCHAR(160) NULL,
        avatar TEXT NULL,
        username_changed_at DATETIME NULL,
        email_changed_at DATETIME NULL,
        created_at DATETIME NOT NULL
    );
    CREATE TABLE responses (
        id VARCHAR(50) PRIMARY KEY,
        interaction_id VARCHAR(50) NOT NULL
    );
    CREATE TABLE interactions (
        id VARCHAR(50) PRIMARY KEY
    );
");

WarningSystem::ensureTablesExist($db);
Session::ensureTableExists($db);
Notification::ensureTablesExist($db);

$user = User::create($db, [
    'username' => 'pelanggar_uji',
    'email' => 'uji@example.com',
    'password' => 'Secret123!',
    'role' => 'User',
]);
$now = time();

// Create an active session for user to verify session revocation on Level 3+
$sess = Session::create($db, $user['id'], 'tok_user_active_1', 60);
assert(Session::validate($db, 'tok_user_active_1') !== null, "Initial session must be active");

// -----------------------------------------------------------------------------
// Test 1: Level 0 (1 point) -> Recorded without active sanction
// -----------------------------------------------------------------------------
$r0 = WarningSystem::recordViolation($db, [
    'user_id' => $user['id'],
    'violation_type' => 'invalid_input',
    'severity' => 'low', // 1 pt
    'endpoint' => '/public/demo/submit',
    'description' => 'Percobaan injeksi karakter invalid.',
], $now);

assert($r0['sanction_state']['total_points'] === 1 && $r0['sanction_state']['warning_level'] === 0, "1 point must remain Level 0");
assert(WarningSystem::checkActorAccess($db, $user['id'], null, 'submit', $now) === null, "Level 0 must still be allowed");
echo "✅ Test 1: Violation recorded (1 pt -> Level 0, access allowed)" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 2: Level 1 (3 points total) -> Warning notice + Notification created
// -----------------------------------------------------------------------------
$r1 = WarningSystem::recordViolation($db, [
    'user_id' => $user['id'],
    'violation_type' => 'spam_rate_limit',
    'severity' => 'medium', // +2 = 3 pts
    'endpoint' => '/public/demo/submit',
    'description' => 'Melebihi batas rate limit berulang.',
], $now + 5);

assert($r1['sanction_state']['total_points'] === 3 && $r1['sanction_state']['warning_level'] === 1, "3 points must escalate to Level 1");
assert($r1['sanction_state']['sanction_status'] === 'warned', "Status must be warned");
assert(Notification::unreadCount($db, $user['id']) >= 1, "Level 1 warning must create user notification");
assert(WarningSystem::checkActorAccess($db, $user['id'], null, 'submit', $now + 5) === null, "Level 1 warned user still allowed with notice");
echo "✅ Test 2: Level 1 escalation (3 pts -> warned + notification sent)" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 3: Level 2 (5 points total) -> Feature restriction cooldown (blocks submit/create)
// -----------------------------------------------------------------------------
$r2 = WarningSystem::recordViolation($db, [
    'user_id' => $user['id'],
    'violation_type' => 'duplicate_vote_attempt',
    'severity' => 'medium', // +2 = 5 pts
    'endpoint' => '/public/demo/submit',
    'description' => 'Terbukti mengirim pengisian duplikat.',
], $now + 10);

assert($r2['sanction_state']['total_points'] === 5 && $r2['sanction_state']['warning_level'] === 2, "5 points must escalate to Level 2");
assert($r2['sanction_state']['sanction_status'] === 'restricted' && $r2['sanction_state']['consequence'] === 'cooldown_15m', "Status must be restricted with cooldown");

$blockSubmit = WarningSystem::checkActorAccess($db, $user['id'], null, 'submit', $now + 15);
assert($blockSubmit !== null && $blockSubmit['status_code'] === 403 && $blockSubmit['warning_level'] === 2, "Level 2 must block submit");
$blockCreate = WarningSystem::checkActorAccess($db, $user['id'], null, 'create_interaction', $now + 15);
assert($blockCreate !== null && $blockCreate['status_code'] === 403, "Level 2 must block create_interaction");
assert(WarningSystem::checkActorAccess($db, $user['id'], null, 'auth', $now + 15) === null, "Level 2 restriction must still allow read/auth");

// Verify auto-lift after cooldown window passes (> 15 mins)
$afterCooldown = WarningSystem::checkActorAccess($db, $user['id'], null, 'submit', $now + 10 + (16 * 60));
assert($afterCooldown === null, "Expired Level 2 cooldown must auto-lift");
echo "✅ Test 3: Level 2 restriction enforced and auto-lifted after cooldown expiry" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 4: Level 3 (8 points total) -> Temporary suspension + session revocation
// -----------------------------------------------------------------------------
$r3 = WarningSystem::recordViolation($db, [
    'user_id' => $user['id'],
    'violation_type' => 'ai_prohibited',
    'severity' => 'high', // +3 = 8 pts
    'endpoint' => '/public/demo/submit',
    'description' => 'Penggunaan integrasi AI terlarang.',
], $now + 20);

assert($r3['sanction_state']['total_points'] === 8 && $r3['sanction_state']['warning_level'] === 3, "8 points must escalate to Level 3");
assert($r3['sanction_state']['sanction_status'] === 'suspended', "Status must be suspended");
assert(Session::validate($db, 'tok_user_active_1') === null, "Level 3 suspension MUST revoke active sessions");

$blockAuth = WarningSystem::checkActorAccess($db, $user['id'], null, 'auth', $now + 25);
assert($blockAuth !== null && $blockAuth['status_code'] === 403 && $blockAuth['warning_level'] === 3, "Level 3 must block authentication");
echo "✅ Test 4: Level 3 temporary suspension revoked active sessions and blocked access" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 5: Level 4 (11 points total) -> Permanent Ban
// -----------------------------------------------------------------------------
$r4 = WarningSystem::recordViolation($db, [
    'user_id' => $user['id'],
    'violation_type' => 'time_manipulation',
    'severity' => 'high', // +3 = 11 pts
    'endpoint' => '/public/demo/submit',
    'description' => 'Manipulasi waktu client secara berulang.',
], $now + 30);

assert($r4['sanction_state']['total_points'] === 11 && $r4['sanction_state']['warning_level'] === 4, "11 points must escalate to Level 4");
assert($r4['sanction_state']['sanction_status'] === 'banned' && $r4['sanction_state']['consequence'] === 'permanent_ban', "Status must be banned");

$blockBan = WarningSystem::checkActorAccess($db, $user['id'], null, 'auth', $now + 999999);
assert($blockBan !== null && $blockBan['warning_level'] === 4, "Level 4 permanent ban must block indefinitely");
echo "✅ Test 5: Level 4 permanent ban enforced" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 6: Resolving / Pardoning Violation Recalculates Points & Downgrades Ban
// -----------------------------------------------------------------------------
$resolved = WarningSystem::resolveViolation($db, $r4['violation']['id'], 'u_admin', 'False positive pada pemeriksaan waktu', $now + 40);
assert($resolved['violation']['is_resolved'] === true, "Violation must be marked resolved");
assert($resolved['sanction_state']['total_points'] === 8 && $resolved['sanction_state']['warning_level'] === 3, "Resolving 3-pt violation must downgrade 11 -> 8 pts (Level 3)");

// Resolve another 3-pt and 2-pt violation -> 3 pts (Level 1 warned)
WarningSystem::resolveViolation($db, $r3['violation']['id'], 'u_admin', 'Banding diterima', $now + 41);
$afterDowngrade = WarningSystem::resolveViolation($db, $r2['violation']['id'], 'u_admin', 'Banding diterima', $now + 42);
assert($afterDowngrade['sanction_state']['total_points'] === 3 && $afterDowngrade['sanction_state']['warning_level'] === 1, "Points must drop to 3 (Level 1 warned)");
assert(WarningSystem::checkActorAccess($db, $user['id'], null, 'auth', $now + 45) === null, "Downgraded user regains account access");
echo "✅ Test 6: Violation resolution recalculated points and downgraded sanctions cleanly" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 7: Guest / IP Actor Tracking Without Login
// -----------------------------------------------------------------------------
$guestActor = 'ip:' . hash('sha256', '203.0.113.77');
WarningSystem::recordViolation($db, [
    'actor_key' => $guestActor,
    'violation_type' => 'spam_honeypot',
    'severity' => 'high', // 3 pts
    'description' => 'Honeypot #1',
], $now);
$gState = WarningSystem::recordViolation($db, [
    'actor_key' => $guestActor,
    'violation_type' => 'spam_honeypot',
    'severity' => 'high', // +3 = 6 pts (Level 2 restricted)
    'description' => 'Honeypot #2',
], $now + 2);
assert($gState['sanction_state']['warning_level'] === 2, "Guest actor must accumulate points to Level 2");
$guestBlock = WarningSystem::checkActorAccess($db, null, $guestActor, 'submit', $now + 5);
assert($guestBlock !== null && $guestBlock['status_code'] === 403, "Restricted guest IP actor must be blocked from public submit");
echo "✅ Test 7: Unauthenticated IP actor tracking and restriction verified" . PHP_EOL;

echo "🎉 ALL USER WARNING SYSTEM TESTS PASSED SUCCESSFULLY!" . PHP_EOL;
