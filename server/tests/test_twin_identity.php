<?php
/**
 * Test Suite for Twin / Same-Name Identity Resolution & Manual Review
 * Tests:
 * 1. Name is NEVER used as a unique identity (multiple voters with identical names allowed)
 * 2. Platform rules determine unique identity (Google -> WhatsApp -> User ID -> Unverified signals)
 * 3. Same platform identity is blocked even if display name changes
 * 4. Same-name / same-device unverified submissions are handled safely and queued for manual review
 * 5. Manual inspection workflow resolves cases ('approve_distinct' and 'reject_duplicate') while preserving anonymity privacy
 */

declare(strict_types=1);

putenv('FORAFA_TEST_GOOGLE_MOCK=1');

require_once __DIR__ . '/../src/models/User.php';
require_once __DIR__ . '/../src/models/Interaction.php';
require_once __DIR__ . '/../src/models/Response.php';
require_once __DIR__ . '/../src/models/Participant.php';
require_once __DIR__ . '/../src/models/IdentityResolver.php';
require_once __DIR__ . '/../src/models/IdentityReview.php';

echo "=== RUNNING TWIN IDENTITY RESOLUTION & MANUAL REVIEW TESTS ===" . PHP_EOL;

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
        created_at DATETIME NOT NULL
    );
    CREATE TABLE responses (
        id VARCHAR(50) PRIMARY KEY,
        interaction_id VARCHAR(50) NOT NULL,
        name VARCHAR(100) NULL,
        choice VARCHAR(255) NULL,
        message TEXT NULL,
        status VARCHAR(30) NOT NULL DEFAULT 'Baru',
        reply TEXT NULL,
        shared INTEGER NOT NULL DEFAULT 0,
        is_anonymous INTEGER NOT NULL DEFAULT 0,
        created_at DATETIME NOT NULL
    );
");

ResponseModel::ensureTablesExist($db);
Participant::ensureTablesExist($db);
IdentityResolver::ensureTablesExist($db);

$creator = ['id' => 'u_creator', 'username' => 'rina', 'role' => 'User'];
$admin = ['id' => 'u_admin', 'username' => 'admin', 'role' => 'Administrator'];

$interaction = [
    'id' => 'i_rw_vote',
    'owner_id' => $creator['id'],
    'kind' => 'vote',
    'title' => 'Pemilihan Ketua RW',
    'description' => 'Vote Ketua RW',
    'slug' => 'ketua-rw',
    'active' => 1,
    'options' => '["Calon 1","Calon 2"]',
    'created_at' => date('Y-m-d H:i:s'),
];
$db->prepare("INSERT INTO interactions VALUES (:id,:owner_id,:kind,:title,:description,:slug,:active,null,null,:options,:created_at)")
   ->execute($interaction);

function mockJwt(string $sub, string $email, string $name): string {
    $b64 = fn(string $d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
    return $b64(json_encode(['alg' => 'RS256']))
        . '.' . $b64(json_encode([
            'iss' => 'https://accounts.google.com',
            'sub' => $sub,
            'email' => $email,
            'name' => $name,
            'exp' => time() + 3600,
            'test' => true,
        ]))
        . '.' . $b64('sig');
}

// -----------------------------------------------------------------------------
// Test 1: Identical display names with DIFFERENT Google accounts (Twins) BOTH succeed automatically
// -----------------------------------------------------------------------------
$tokenTwinA = mockJwt('g_twin_a', 'budi.kembar1@gmail.com', 'Budi Santoso');
$tokenTwinB = mockJwt('g_twin_b', 'budi.kembar2@gmail.com', 'Budi Santoso');

$resA = IdentityResolver::resolvePlatformIdentity($db, $interaction, ['google_token' => $tokenTwinA, '_client_ip' => '10.0.0.1'], null, false);
$evalA = IdentityResolver::evaluateTwinOrSameData($db, $interaction, $resA, 'Budi Santoso', false);
assert($resA['error'] === null && $evalA['needs_manual_review'] === false, "Twin A must pass cleanly");

$respA = ResponseModel::create($db, [
    'interaction_id' => $interaction['id'],
    'name' => 'Budi Santoso',
    'choice' => 'Calon 1',
    'is_anonymous' => false,
    'identity_status' => $evalA['identity_status'],
    'identity_provider' => $resA['provider'],
    'unique_identity_key' => $resA['unique_identity_key'],
    'ip_hash' => $resA['ip_hash'],
    'device_fingerprint' => $resA['device_fingerprint'],
    'verification_status' => $evalA['verification_status'],
]);
Participant::recordVote($db, $interaction['id'], $resA['provider'], $resA['raw_identifier'], $respA['id']);

// Twin B has exact same name 'Budi Santoso' AND even same household IP, but distinct Google Account
$resB = IdentityResolver::resolvePlatformIdentity($db, $interaction, ['google_token' => $tokenTwinB, '_client_ip' => '10.0.0.1'], null, false);
$evalB = IdentityResolver::evaluateTwinOrSameData($db, $interaction, $resB, 'Budi Santoso', false);
assert($resB['error'] === null, "Twin B must NOT be rejected due to identical name");
assert($evalB['needs_manual_review'] === false && $evalB['same_name_detected'] === true, "Verified distinct Google ID resolves twins automatically even with same name");

$respB = ResponseModel::create($db, [
    'interaction_id' => $interaction['id'],
    'name' => 'Budi Santoso',
    'choice' => 'Calon 2',
    'is_anonymous' => false,
    'identity_status' => $evalB['identity_status'],
    'identity_provider' => $resB['provider'],
    'unique_identity_key' => $resB['unique_identity_key'],
    'ip_hash' => $resB['ip_hash'],
    'device_fingerprint' => $resB['device_fingerprint'],
    'verification_status' => $evalB['verification_status'],
    'duplicate_reason' => $evalB['duplicate_reason'],
]);
Participant::recordVote($db, $interaction['id'], $resB['provider'], $resB['raw_identifier'], $respB['id']);
echo "✅ Test 1: Same-name twins with distinct verified Google IDs both succeeded automatically" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 2: Same Google Account changing display name MUST be blocked (Name not trusted)
// -----------------------------------------------------------------------------
$resFraud = IdentityResolver::resolvePlatformIdentity($db, $interaction, ['google_token' => $tokenTwinA], null, false);
assert($resFraud['error'] !== null && $resFraud['status_code'] === 409, "Same platform ID changing display name must still be blocked");
echo "✅ Test 2: Same platform account changing display name still blocked as 409 Conflict" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 3: Unverified same-name submission -> Flagged for Manual Review instead of hard block
// -----------------------------------------------------------------------------
$resUnverified1 = IdentityResolver::resolvePlatformIdentity($db, $interaction, [
    '_client_ip' => '192.168.1.50',
    'device_fingerprint' => 'dev_phone_1',
], null, false);
$evalUnv1 = IdentityResolver::evaluateTwinOrSameData($db, $interaction, $resUnverified1, '  Siti   Aminah ', false);
assert($evalUnv1['needs_manual_review'] === false, "First unverified Siti Aminah should be clean");

$respUnv1 = ResponseModel::create($db, [
    'interaction_id' => $interaction['id'],
    'name' => 'Siti Aminah',
    'choice' => 'Calon 1',
    'is_anonymous' => false,
    'identity_status' => $evalUnv1['identity_status'],
    'identity_provider' => $resUnverified1['provider'],
    'ip_hash' => $resUnverified1['ip_hash'],
    'device_fingerprint' => $resUnverified1['device_fingerprint'],
    'verification_status' => $evalUnv1['verification_status'],
]);

// Second unverified submission with same normalized name 'siti aminah' from a different device
$resUnverified2 = IdentityResolver::resolvePlatformIdentity($db, $interaction, [
    '_client_ip' => '192.168.1.51',
    'device_fingerprint' => 'dev_phone_2',
], null, false);
$evalUnv2 = IdentityResolver::evaluateTwinOrSameData($db, $interaction, $resUnverified2, 'siti aminah', false);
assert($evalUnv2['needs_manual_review'] === true, "Second unverified submission with same normalized name must trigger manual review");
assert($evalUnv2['match_type'] === 'same_name_unverified', "Match type must be same_name_unverified");
assert($evalUnv2['matched_response_id'] === $respUnv1['id'], "Matched response ID must point to Siti Aminah #1");

$respUnv2 = ResponseModel::create($db, [
    'interaction_id' => $interaction['id'],
    'name' => 'siti aminah',
    'choice' => 'Calon 2',
    'is_anonymous' => false,
    'identity_status' => $evalUnv2['identity_status'],
    'identity_provider' => $resUnverified2['provider'],
    'ip_hash' => $resUnverified2['ip_hash'],
    'device_fingerprint' => $resUnverified2['device_fingerprint'],
    'verification_status' => $evalUnv2['verification_status'],
    'duplicate_reason' => $evalUnv2['duplicate_reason'],
]);
$caseSiti = IdentityResolver::createReviewCase($db, $interaction['id'], $respUnv2['id'], $evalUnv2);
assert($caseSiti['status'] === 'pending', "Review case created with pending status");
echo "✅ Test 3: Unverified same-name submission created pending manual review case" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 4: Unverified anonymous submission from SAME IP + Device -> Manual Review WITHOUT leaking name
// -----------------------------------------------------------------------------
$resAnon1 = IdentityResolver::resolvePlatformIdentity($db, $interaction, [
    '_client_ip' => '192.168.1.99',
    'device_fingerprint' => 'shared_tablet',
], null, true);
$evalAnon1 = IdentityResolver::evaluateTwinOrSameData($db, $interaction, $resAnon1, 'Rudi Rahasia', true);
$respAnon1 = ResponseModel::create($db, [
    'interaction_id' => $interaction['id'],
    'name' => 'Rudi Rahasia',
    'choice' => 'Calon 1',
    'is_anonymous' => true,
    'identity_status' => $evalAnon1['identity_status'],
    'identity_provider' => $resAnon1['provider'],
    'ip_hash' => $resAnon1['ip_hash'],
    'device_fingerprint' => $resAnon1['device_fingerprint'],
    'verification_status' => $evalAnon1['verification_status'],
]);

$resAnon2 = IdentityResolver::resolvePlatformIdentity($db, $interaction, [
    '_client_ip' => '192.168.1.99',
    'device_fingerprint' => 'shared_tablet',
], null, true);
$evalAnon2 = IdentityResolver::evaluateTwinOrSameData($db, $interaction, $resAnon2, 'Rina Rahasia', true);
assert($evalAnon2['needs_manual_review'] === true && $evalAnon2['match_type'] === 'same_device_and_ip', "Same device+IP unverified vote must trigger manual review");
$respAnon2 = ResponseModel::create($db, [
    'interaction_id' => $interaction['id'],
    'name' => 'Rina Rahasia',
    'choice' => 'Calon 2',
    'is_anonymous' => true,
    'identity_status' => $evalAnon2['identity_status'],
    'identity_provider' => $resAnon2['provider'],
    'ip_hash' => $resAnon2['ip_hash'],
    'device_fingerprint' => $resAnon2['device_fingerprint'],
    'verification_status' => $evalAnon2['verification_status'],
]);
$caseAnon = IdentityResolver::createReviewCase($db, $interaction['id'], $respAnon2['id'], $evalAnon2);

$casesList = IdentityReview::listByInteractions($db, [$interaction['id'] => $interaction], $admin, 'pending');
assert(count($casesList) === 2, "Should list 2 pending review cases");
$anonCaseItem = array_values(array_filter($casesList, fn($c) => $c['id'] === $caseAnon['id']))[0];
assert($anonCaseItem['response']['name'] === null && $anonCaseItem['matched_response']['name'] === null, "Anonymous names MUST stay masked to null during manual review");
echo "✅ Test 4: Same device+IP anonymous case queued for manual review with strict privacy masking" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 5: Manual Review Resolution ('approve_distinct' and 'reject_duplicate')
// -----------------------------------------------------------------------------
$resolvedApprove = IdentityReview::resolve($db, $caseSiti['id'], 'approve_distinct', $creator['id'], 'Dikonfirmasi oleh Ketua RT: dua warga bernama sama.');
assert($resolvedApprove['status'] === 'approved_distinct', "Case status must become approved_distinct");
$updatedSiti = ResponseModel::findById($db, $respUnv2['id']);
assert($updatedSiti['identity_status'] === 'verified' && $updatedSiti['verification_status'] === 'confirmed_distinct', "Approved twin response must be marked verified/confirmed_distinct");

$resolvedReject = IdentityReview::resolve($db, $caseAnon['id'], 'reject_duplicate', $admin['id'], 'Terdeteksi pengisian berulang pada perangkat yang sama.');
assert($resolvedReject['status'] === 'rejected_duplicate', "Case status must become rejected_duplicate");
$updatedAnon2 = ResponseModel::findById($db, $respAnon2['id']);
assert($updatedAnon2['identity_status'] === 'rejected_duplicate' && $updatedAnon2['status'] === 'Ditolak (Duplikat)', "Rejected duplicate response must be marked rejected_duplicate");
echo "✅ Test 5: Manual inspection resolution (approve_distinct & reject_duplicate) verified" . PHP_EOL;

echo "🎉 ALL TWIN IDENTITY RESOLUTION TESTS PASSED SUCCESSFULLY!" . PHP_EOL;
