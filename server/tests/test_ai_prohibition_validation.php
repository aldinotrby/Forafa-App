<?php
/**
 * Test Suite for AI Prohibition & Strict Server-Side Input Validation
 * Tests:
 * 1. Config & DB policy lock (`allow_ai_integration === false` / `'0'`)
 * 2. Rejection of AI payload keys, autofill metadata, AI headers, AI bot User-Agents, & AI text signatures
 * 3. Server-side validation for Public Submissions (mass-assignment protection, XSS/HTML, URLs in name, message limits/spam, birth_date, nik_last4)
 * 4. Server-side validation for Interactions, Questions, and Response Moderation Updates
 * 5. Audit logging of policy violations in `policy_violations`
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/middlewares/InputPolicyMiddleware.php';

echo "=== RUNNING AI PROHIBITION & SERVER INPUT VALIDATION TESTS ===" . PHP_EOL;

$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

InputPolicyMiddleware::ensureTablesExist($db);
$config = require __DIR__ . '/../src/config/config.php';

// -----------------------------------------------------------------------------
// Test 1: Config & Database Policy Lock (Zero AI Integration)
// -----------------------------------------------------------------------------
assert(($config['ai_policy']['allow_ai_integration'] ?? true) === false, "Config allow_ai_integration MUST be false");
$dbPolicyVal = $db->query("SELECT policy_value FROM platform_policies WHERE policy_key = 'allow_ai_integration'")->fetchColumn();
assert($dbPolicyVal === '0', "Database platform_policies allow_ai_integration MUST be '0'");
echo "✅ Test 1: Platform config & DB policy strictly disable AI integration" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 2: AI Payload, Metadata, Header, UA, and Content Disclaimers Rejected
// -----------------------------------------------------------------------------
$resKey = InputPolicyMiddleware::checkAiProhibition(['name' => 'Budi', 'use_ai' => true], $db);
assert($resKey !== null && $resKey['status'] === 403, "use_ai payload field must be rejected with 403");

$resNestedKey = InputPolicyMiddleware::checkAiProhibition(['meta' => ['ai_prompt' => 'buatin saran']], $db);
assert($resNestedKey !== null && $resNestedKey['status'] === 403, "Nested AI parameter must be rejected with 403");

$resSource = InputPolicyMiddleware::checkAiProhibition(['message' => 'Tolong perbaikan jalan', 'autofill_source' => 'gemini'], $db);
assert($resSource !== null && $resSource['status'] === 403, "AI autofill_source must be rejected with 403");

$resHeader = InputPolicyMiddleware::checkAiProhibition(
    ['name' => 'Ani', 'choice' => 'Opsi A'],
    $db,
    ['HTTP_X_AI_ASSISTANT' => 'chatgpt-extension']
);
assert($resHeader !== null && $resHeader['status'] === 403, "AI assistant HTTP header must be rejected with 403");

$resUa = InputPolicyMiddleware::checkAiProhibition(
    ['name' => 'Ani', 'choice' => 'Opsi A'],
    $db,
    ['HTTP_USER_AGENT' => 'Mozilla/5.0 (compatible; GPTBot/1.0)']
);
assert($resUa !== null && $resUa['status'] === 403, "AI crawler/agent User-Agent must be rejected with 403");

$resDisclaimer = InputPolicyMiddleware::checkAiProhibition(
    ['message' => 'As an AI language model, I think this park should be improved.'],
    $db
);
assert($resDisclaimer !== null && $resDisclaimer['status'] === 422, "AI boilerplate text signature must be rejected");
echo "✅ Test 2: AI parameters, headers, bots, and AI-generated disclaimers blocked" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 3: Server-Side Public Submission Input Rules
// -----------------------------------------------------------------------------
// 3a. Valid submission passes
$validVote = InputPolicyMiddleware::validatePublicSubmissionPayload([
    'name' => 'Budi Santoso',
    'choice' => 'Taman Mekar Asri',
    'is_anonymous' => false,
    'birth_date' => '1995-05-12',
    'nik_last4' => '1234',
], 'vote', $db);
assert($validVote === null, "Clean vote submission must pass validation");

// 3b. Mass-assignment attempt of internal fields rejected
$massAssign = InputPolicyMiddleware::validatePublicSubmissionPayload([
    'name' => 'Budi',
    'choice' => 'Opsi A',
    'identity_status' => 'verified',
], 'vote', $db);
assert($massAssign !== null && $massAssign['status'] === 422 && $massAssign['field'] === 'identity_status', "Internal field injection must be rejected");

// 3c. XSS / HTML injection rejected
$xssErr = InputPolicyMiddleware::validatePublicSubmissionPayload([
    'name' => '<script>alert(1)</script>',
    'choice' => 'Opsi A',
], 'vote', $db);
assert($xssErr !== null && $xssErr['status'] === 422, "HTML/Script injection in name must be rejected");

// 3d. URL in name rejected
$urlNameErr = InputPolicyMiddleware::validatePublicSubmissionPayload([
    'name' => 'Visit https://spam.example.com',
    'choice' => 'Opsi A',
], 'vote', $db);
assert($urlNameErr !== null && $urlNameErr['field'] === 'name', "URL inside name field must be rejected");

// 3e. Feedback message length & spam quality checks
$shortMsg = InputPolicyMiddleware::validatePublicSubmissionPayload(['message' => 'ok'], 'feedback', $db);
assert($shortMsg !== null && $shortMsg['field'] === 'message', "Too-short feedback message must be rejected");

$spamMsg = InputPolicyMiddleware::validatePublicSubmissionPayload(['message' => 'aaaaaaaaaaaa'], 'anon', $db);
assert($spamMsg !== null && $spamMsg['field'] === 'message', "Repeated-character spam message must be rejected");

// 3f. Invalid / future birth_date & invalid nik_last4 rejected
$futureBirth = InputPolicyMiddleware::validatePublicSubmissionPayload([
    'name' => 'Sari',
    'choice' => 'Opsi A',
    'birth_date' => '2099-01-01',
], 'vote', $db);
assert($futureBirth !== null && $futureBirth['field'] === 'birth_date', "Future birth_date must be rejected");

$badNik = InputPolicyMiddleware::validatePublicSubmissionPayload([
    'name' => 'Sari',
    'choice' => 'Opsi A',
    'nik_last4' => '12ab',
], 'vote', $db);
assert($badNik !== null && $badNik['field'] === 'nik_last4', "Non-4-digit nik_last4 must be rejected");
echo "✅ Test 3: Public submission server-side validation rules enforced" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 4: Interaction, Question, & Response Update Validation
// -----------------------------------------------------------------------------
$badInt = InputPolicyMiddleware::validateInteractionPayload([
    'title' => 'Voting RT',
    'options' => ['Pak Budi', 'pak budi'],
], false, $db);
assert($badInt !== null && $badInt['field'] === 'options', "Duplicate options must be rejected");

$badQuest = InputPolicyMiddleware::validateQuestionPayload([
    'title' => 'Pilih Ketua',
    'options' => ['Hanya Satu'],
    'sort_order' => 0,
], false, $db);
assert($badQuest !== null, "Single-option question must be rejected");

$badReply = InputPolicyMiddleware::validateResponseUpdatePayload([
    'status' => 'InvalidStatus',
], $db);
assert($badReply !== null && $badReply['field'] === 'status', "Invalid response status must be rejected");
echo "✅ Test 4: Interaction, Question, and Response moderation server rules enforced" . PHP_EOL;

// -----------------------------------------------------------------------------
// Test 5: Violation Audit Logging in Database
// -----------------------------------------------------------------------------
InputPolicyMiddleware::logViolation($db, 'ai_prohibited', '/api/v1/public/test/submit', 'use_ai', $resKey['message']);
$logged = $db->query("SELECT * FROM policy_violations")->fetch(PDO::FETCH_ASSOC);
assert(!empty($logged) && $logged['violation_type'] === 'ai_prohibited' && $logged['field_name'] === 'use_ai', "Policy violation must be recorded in database");
echo "✅ Test 5: Policy violation audit log stored in database" . PHP_EOL;

echo "🎉 ALL AI PROHIBITION & SERVER INPUT VALIDATION TESTS PASSED SUCCESSFULLY!" . PHP_EOL;
