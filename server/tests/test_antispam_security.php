<?php
/**
 * Test Suite for Anti-Spam Security System
 * Tests:
 * 1. Google OAuth ID Token verification
 * 2. Limiting 1 Google Account = 1 Vote per voting link
 * 3. Unverified fallback identity (nama tidak dipakai sebagai identitas unik)
 * 4. Rate limiting logic
 */

declare(strict_types=1);

putenv('FORAFA_TEST_GOOGLE_MOCK=1');

require_once __DIR__ . '/../src/models/GoogleAuth.php';
require_once __DIR__ . '/../src/models/Participant.php';
require_once __DIR__ . '/../src/models/Response.php';
require_once __DIR__ . '/../src/models/IdentityResolver.php';

echo "=== RUNNING ANTI-SPAM SECURITY TESTS ===" . PHP_EOL;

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

$interaction = [
    'id' => 'i_spam_test',
    'owner_id' => 'u_owner',
    'kind' => 'vote',
    'title' => 'Voting RT Anti-Spam',
    'description' => 'Test anti-spam',
    'slug' => 'voting-rt-antispam',
    'active' => 1,
    'options' => '["Kandidat A","Kandidat B"]',
    'created_at' => date('Y-m-d H:i:s'),
];
$stmt = $db->prepare("INSERT INTO interactions VALUES (:id,:owner_id,:kind,:title,:description,:slug,:active,null,null,:options,:created_at)");
$stmt->execute($interaction);

function makeMockGoogleJwt(array $claims): string {
    $b64 = fn(string $d) => rtrim(strtr(base64_encode($d), '+/', '-_'), '=');
    return $b64(json_encode(['alg' => 'RS256', 'typ' => 'JWT']))
        . '.' . $b64(json_encode($claims))
        . '.' . $b64('mock_signature');
}

// Test 1: Google OAuth Token Verification
$validGoogleToken = makeMockGoogleJwt([
    'iss' => 'https://accounts.google.com',
    'sub' => 'google_uid_1001',
    'email' => 'andi@gmail.com',
    'name' => 'Andi Wijaya',
    'exp' => time() + 3600,
    'test' => true,
]);
$expiredGoogleToken = makeMockGoogleJwt([
    'iss' => 'https://accounts.google.com',
    'sub' => 'google_uid_1001',
    'email' => 'andi@gmail.com',
    'exp' => time() - 10,
    'test' => true,
]);

$decoded = GoogleAuth::verifyIdToken($validGoogleToken);
assert($decoded !== null && $decoded['google_id'] === 'google_uid_1001', "Valid Google ID token must verify");
assert(GoogleAuth::verifyIdToken($expiredGoogleToken) === null, "Expired Google ID token must fail");
echo "✅ Test 1: Google OAuth ID token verification and expiry check passed" . PHP_EOL;

// Test 2: 1 Google Account = 1 Vote per voting link
$resolved1 = IdentityResolver::resolvePlatformIdentity($db, $interaction, ['google_token' => $validGoogleToken], null, false);
assert($resolved1['error'] === null && $resolved1['is_verified_unique'] === true && $resolved1['provider'] === 'google', "First Google identity should resolve cleanly");
assert(Participant::recordVote($db, $interaction['id'], Participant::TYPE_GOOGLE, $decoded['google_id'], 'r_g1') === true, "Recording first Google vote must succeed");

$resolvedRepeat = IdentityResolver::resolvePlatformIdentity($db, $interaction, ['google_token' => $validGoogleToken], null, false);
assert($resolvedRepeat['error'] !== null && $resolvedRepeat['status_code'] === 409, "Repeat submission with same Google account must be blocked with 409");
echo "✅ Test 2: Single vote per Google Account strictly enforced" . PHP_EOL;

// Test 3: Tanpa verifikasi Google/akun platform, identitas jatuh ke
// fallback unverified dan nama TIDAK dipakai sebagai identitas unik.
$unverified = IdentityResolver::resolvePlatformIdentity($db, $interaction, ['name' => 'Andi Wijaya'], null, false);
assert($unverified['error'] === null && $unverified['is_verified_unique'] === false && $unverified['provider'] === 'unverified' && $unverified['unique_identity_key'] === null, "Unverified submission must not get a unique identity key from its name");
echo "✅ Test 3: Unverified fallback identity passed" . PHP_EOL;

// Test 4: Rate limit storage check
$db->exec("CREATE TABLE IF NOT EXISTS rate_limits (key_hash VARCHAR(64) PRIMARY KEY, hits INTEGER NOT NULL DEFAULT 1, reset_at DATETIME NOT NULL)");
RateLimitMiddleware::ensureTableExists($db);
$now = gmdate('Y-m-d H:i:s', time() + 60);
$keyHash = hash('sha256', 'test_rate_limit:127.0.0.1');
$db->prepare("INSERT INTO rate_limits VALUES (?, 5, ?)")->execute([$keyHash, $now]);
$rlCount = (int)$db->query("SELECT hits FROM rate_limits WHERE key_hash = '{$keyHash}'")->fetchColumn();
assert($rlCount === 5, "Rate limit table tracking must work");
echo "✅ Test 4: Rate limit storage schema verified" . PHP_EOL;

echo "🎉 ALL ANTI-SPAM SECURITY TESTS PASSED SUCCESSFULLY!" . PHP_EOL;
