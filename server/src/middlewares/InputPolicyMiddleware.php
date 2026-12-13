<?php
/**
 * Input Policy & AI Prohibition Middleware
 * Menegakkan kebijakan platform:
 * 1. Larangan penggunaan AI: Tidak menyediakan integrasi AI untuk pengisian platform
 *    dan menolak payload/header/konten yang menggunakan AI auto-fill atau bot AI.
 * 2. Validasi aturan input dan integritas data di sisi server sesuai kebutuhan platform.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../models/WarningSystem.php';
require_once __DIR__ . '/RateLimitMiddleware.php';

class InputPolicyMiddleware {
    /**
     * Ensure platform_policies and policy_violations tables exist in database
     */
    public static function ensureTablesExist(PDO $db): void {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $db->exec("CREATE TABLE IF NOT EXISTS platform_policies (
                policy_key VARCHAR(80) PRIMARY KEY,
                policy_value VARCHAR(255) NOT NULL,
                description TEXT NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");

            $db->exec("CREATE TABLE IF NOT EXISTS policy_violations (
                id VARCHAR(50) PRIMARY KEY,
                violation_type VARCHAR(50) NOT NULL,
                endpoint VARCHAR(150) NOT NULL,
                field_name VARCHAR(80) NULL,
                reason TEXT NOT NULL,
                ip_hash VARCHAR(64) NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");
        } else {
            $db->exec("CREATE TABLE IF NOT EXISTS `platform_policies` (
                `policy_key` VARCHAR(80) NOT NULL,
                `policy_value` VARCHAR(255) NOT NULL,
                `description` TEXT NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`policy_key`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $db->exec("CREATE TABLE IF NOT EXISTS `policy_violations` (
                `id` VARCHAR(50) NOT NULL,
                `violation_type` VARCHAR(50) NOT NULL,
                `endpoint` VARCHAR(150) NOT NULL,
                `field_name` VARCHAR(80) NULL,
                `reason` TEXT NOT NULL,
                `ip_hash` VARCHAR(64) NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_pv_type` (`violation_type`),
                KEY `idx_pv_created` (`created_at`)
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }

        // Seed core immutable policies if missing
        $defaults = [
            ['allow_ai_integration', '0', 'Larangan penggunaan AI: Platform tidak menyediakan integrasi AI untuk pengisian'],
            ['enforce_server_validation', '1', 'Validasi input dan integritas data wajib ditegakkan di sisi server'],
            ['require_human_submission', '1', 'Pengisian voting, aspirasi, dan kotak anonim wajib dilakukan secara manual oleh pengguna'],
        ];

        $checkStmt = $db->prepare("SELECT COUNT(*) FROM platform_policies WHERE policy_key = :k");
        $insStmt = $db->prepare("INSERT INTO platform_policies (policy_key, policy_value, description, updated_at) VALUES (:k, :v, :d, :now)");
        $now = gmdate('Y-m-d H:i:s');

        foreach ($defaults as [$key, $val, $desc]) {
            $checkStmt->execute([':k' => $key]);
            if ((int)$checkStmt->fetchColumn() === 0) {
                $insStmt->execute([':k' => $key, ':v' => $val, ':d' => $desc, ':now' => $now]);
            }
        }
    }

    /**
     * Record a policy violation into `policy_violations` table
     */
    public static function logViolation(
        ?PDO $db,
        string $violationType,
        string $endpoint,
        ?string $fieldName,
        string $reason
    ): void {
        if ($db === null) {
            return;
        }
        try {
            self::ensureTablesExist($db);
            $stmt = $db->prepare("
                INSERT INTO policy_violations (id, violation_type, endpoint, field_name, reason, ip_hash, created_at)
                VALUES (:id, :vtype, :endpoint, :field, :reason, :ip_hash, :created)
            ");
            $stmt->execute([
                ':id' => 'pv_' . bin2hex(random_bytes(4)),
                ':vtype' => $violationType,
                ':endpoint' => $endpoint,
                ':field' => $fieldName,
                ':reason' => $reason,
                ':ip_hash' => hash('sha256', RateLimitMiddleware::getClientIp()),
                ':created' => gmdate('Y-m-d H:i:s'),
            ]);

            // Record into User Warning System for cumulative warning & sanction tracking
            $severity = ($violationType === 'ai_prohibited') ? 'high' : 'low';
            WarningSystem::recordViolation($db, [
                'violation_type' => $violationType,
                'severity' => $severity,
                'endpoint' => $endpoint,
                'description' => $reason,
            ]);
        } catch (Throwable $e) {
            // Do not mask the primary validation error if logging fails
        }
    }

    /**
     * Pure evaluator: checks whether payload/headers/content violate AI prohibition policy.
     * Returns null when clean, or error details array ['status' => int, 'field' => ?string, 'message' => string].
     */
    public static function checkAiProhibition(array $input, ?PDO $db = null, ?array $serverVars = null): ?array {
        $config = require __DIR__ . '/../config/config.php';
        $server = $serverVars ?? $_SERVER;

        // 0. Enforce config + DB policy lock
        if (!empty($config['ai_policy']['allow_ai_integration'])) {
            return [
                'status' => 403,
                'field' => 'platform_policy',
                'message' => 'Integrasi AI dinonaktifkan oleh kebijakan platform.',
            ];
        }

        if ($db !== null) {
            self::ensureTablesExist($db);
            $stmt = $db->prepare("SELECT policy_value FROM platform_policies WHERE policy_key = 'allow_ai_integration'");
            $stmt->execute();
            $val = $stmt->fetchColumn();
            if ($val !== false && (string)$val !== '0') {
                // Force-correct policy violation if somehow altered
                return [
                    'status' => 403,
                    'field' => 'allow_ai_integration',
                    'message' => 'Kebijakan platform melarang penggunaan integrasi AI untuk pengisian.',
                ];
            }
        }

        if (empty($config['ai_policy']['block_ai_assisted_submissions'])) {
            return null;
        }

        // 1. Forbidden AI payload keys (top-level or nested)
        $forbiddenAiKeys = [
            'ai_generated', 'is_ai_generated', 'ai_assisted', 'use_ai', 'ai_prompt',
            'llm_model', 'llm_prompt', 'openai_api_key', 'gemini_api_key', 'copilot_fill',
            'ai_autofill', 'ai_draft', 'chatgpt_prompt',
        ];
        $foundKey = self::findForbiddenKeyRecursive($input, $forbiddenAiKeys);
        if ($foundKey !== null) {
            return [
                'status' => 403,
                'field' => $foundKey,
                'message' => "Dilarang menggunakan integrasi atau parameter AI ('{$foundKey}') untuk pengisian platform.",
            ];
        }

        // 2. Check declared autofill/generation source metadata
        foreach (['autofill_source', 'generated_by', 'input_source', 'submission_mode'] as $metaKey) {
            if (!isset($input[$metaKey])) {
                continue;
            }
            $metaVal = strtolower(trim((string)$input[$metaKey]));
            foreach (['ai', 'llm', 'gpt', 'chatgpt', 'gemini', 'claude', 'copilot', 'bot', 'automated'] as $aiTag) {
                if ($metaVal === $aiTag || str_contains($metaVal, $aiTag)) {
                    return [
                        'status' => 403,
                        'field' => $metaKey,
                        'message' => "Pengisian platform menggunakan AI/otomatisasi ('{$metaVal}') dilarang. Wajib diisi secara manual oleh manusia.",
                    ];
                }
            }
        }

        // 3. Reject AI-assistant HTTP headers & AI agent User-Agents
        foreach (['HTTP_X_AI_ASSISTANT', 'HTTP_X_AUTOFILL_AI', 'HTTP_X_LLM_AGENT', 'HTTP_X_OPENAI_KEY', 'HTTP_X_GEMINI_KEY'] as $hdr) {
            if (!empty($server[$hdr])) {
                return [
                    'status' => 403,
                    'field' => $hdr,
                    'message' => 'Header integrasi AI ditolak oleh kebijakan larangan penggunaan AI platform.',
                ];
            }
        }

        $ua = strtolower((string)($server['HTTP_USER_AGENT'] ?? ''));
        foreach (['gptbot', 'chatgpt-user', 'claudebot', 'anthropic-ai', 'perplexitybot', 'browser-use', 'langchain', 'openai-python'] as $aiUa) {
            if (str_contains($ua, $aiUa)) {
                return [
                    'status' => 403,
                    'field' => 'User-Agent',
                    'message' => 'Agen/bot AI tidak diizinkan mengisi formulir pada platform Forafa-App.',
                ];
            }
        }

        // 4. Reject obvious raw AI output disclaimers pasted into text fields
        $aiSignatures = [
            'as an ai language model',
            'sebagai model bahasa ai',
            'sebagai asisten ai',
            'generated by chatgpt',
            'generated by gemini',
            'dibuat oleh ai',
            'here is a suggested response',
            'berikut adalah contoh saran',
        ];
        foreach (['message', 'choice', 'name', 'title', 'description', 'reply'] as $textField) {
            if (!isset($input[$textField]) || !is_string($input[$textField])) {
                continue;
            }
            $lowerText = strtolower($input[$textField]);
            foreach ($aiSignatures as $sig) {
                if (str_contains($lowerText, $sig)) {
                    return [
                        'status' => 422,
                        'field' => $textField,
                        'message' => "Teks pada '{$textField}' terdeteksi mengandung pola hasil generator AI. Harap tulis secara manual dengan bahasa sendiri.",
                    ];
                }
            }
        }

        return null;
    }

    /**
     * Pure validator for Public Submission payloads (/public/{slug}/submit)
     * Returns null when valid, or error details array ['status' => int, 'field' => ?string, 'message' => string].
     */
    public static function validatePublicSubmissionPayload(
        array $input,
        string $kind,
        ?PDO $db = null,
        ?array $serverVars = null
    ): ?array {
        // 1. Check AI prohibition first
        $aiViolation = self::checkAiProhibition($input, $db, $serverVars);
        if ($aiViolation !== null) {
            return $aiViolation;
        }

        $config = require __DIR__ . '/../config/config.php';
        $rules = $config['input_validation'] ?? [];
        $minName = (int)($rules['min_name_length'] ?? 2);
        $maxName = (int)($rules['max_name_length'] ?? 100);
        $maxChoice = (int)($rules['max_choice_length'] ?? 255);
        $minMsg = (int)($rules['min_message_length'] ?? 5);
        $maxMsg = (int)($rules['max_message_length'] ?? 2000);

        // 2. Mass-assignment / Server-managed field injection check
        $forbiddenPublicOverrides = [
            'id', 'interaction_id', 'owner_id', 'status', 'reply', 'shared',
            'identity_status', 'verification_status', 'identity_provider', 'role', 'created_at',
        ];
        foreach ($forbiddenPublicOverrides as $protectedField) {
            if (array_key_exists($protectedField, $input)) {
                return [
                    'status' => 422,
                    'field' => $protectedField,
                    'message' => "Field internal '{$protectedField}' tidak diperbolehkan dikirim dari sisi client.",
                ];
            }
        }

        // 3. Reject null bytes & HTML/script tags across string fields
        foreach (['name', 'choice', 'message', 'birth_date', 'rt_rw', 'nik_last4'] as $scalarField) {
            if (!array_key_exists($scalarField, $input) || $input[$scalarField] === null) {
                continue;
            }
            if (is_array($input[$scalarField]) || is_object($input[$scalarField])) {
                return [
                    'status' => 422,
                    'field' => $scalarField,
                    'message' => "Format input '{$scalarField}' harus berupa teks tunggal.",
                ];
            }
            $val = (string)$input[$scalarField];
            if (str_contains($val, "\0") || self::containsHtmlOrScript($val)) {
                return [
                    'status' => 422,
                    'field' => $scalarField,
                    'message' => "Input '{$scalarField}' mengandung karakter atau tag HTML/skrip yang dilarang.",
                ];
            }
        }

        // 4. Validate `name` (when supplied and not anonymous mode)
        $isAnonRequested = ($kind === 'anon')
            || (isset($input['is_anonymous']) && filter_var($input['is_anonymous'], FILTER_VALIDATE_BOOLEAN))
            || (isset($input['privacy']) && strtolower(trim((string)$input['privacy'])) === 'anonymous');

        if (!$isAnonRequested && isset($input['name']) && trim((string)$input['name']) !== '') {
            $name = self::normalizeWhitespace((string)$input['name']);
            $len = self::strLen($name);
            if ($len < $minName || $len > $maxName) {
                return [
                    'status' => 422,
                    'field' => 'name',
                    'message' => "Panjang nama harus antara {$minName} hingga {$maxName} karakter.",
                ];
            }
            if (preg_match('#https?://|www\.#i', $name)) {
                return [
                    'status' => 422,
                    'field' => 'name',
                    'message' => "Nama pengisi tidak boleh mengandung URL atau tautan.",
                ];
            }
        }

        // 5. Validate `choice` / `answers` for vote
        if ($kind === 'vote') {
            if (isset($input['choice']) && trim((string)$input['choice']) !== '') {
                $choice = self::normalizeWhitespace((string)$input['choice']);
                if (self::strLen($choice) > $maxChoice) {
                    return [
                        'status' => 422,
                        'field' => 'choice',
                        'message' => "Panjang pilihan tidak boleh melebihi {$maxChoice} karakter.",
                    ];
                }
            }

            $answers = $input['answers'] ?? $input['choices'] ?? null;
            if ($answers !== null) {
                if (!is_array($answers) && !is_object($answers)) {
                    return [
                        'status' => 422,
                        'field' => 'answers',
                        'message' => "Format jawaban voting ('answers') tidak valid.",
                    ];
                }
                foreach ((array)$answers as $k => $v) {
                    $choiceVal = is_array($v) ? ($v['choice'] ?? '') : $v;
                    if (!is_string($choiceVal) || trim($choiceVal) === '' || self::strLen(trim($choiceVal)) > $maxChoice) {
                        return [
                            'status' => 422,
                            'field' => 'answers',
                            'message' => "Setiap pilihan jawaban voting wajib berupa teks valid (maksimal {$maxChoice} karakter).",
                        ];
                    }
                    if (self::containsHtmlOrScript($choiceVal)) {
                        return [
                            'status' => 422,
                            'field' => 'answers',
                            'message' => "Jawaban voting tidak boleh mengandung tag HTML atau skrip.",
                        ];
                    }
                }
            }
        }

        // 6. Validate `message` for feedback / anon
        if ($kind === 'feedback' || $kind === 'anon') {
            $msg = self::normalizeWhitespace((string)($input['message'] ?? ''));
            $msgLen = self::strLen($msg);
            if ($msgLen < $minMsg) {
                return [
                    'status' => 422,
                    'field' => 'message',
                    'message' => "Pesan minimal harus terdiri dari {$minMsg} karakter yang jelas.",
                ];
            }
            if ($msgLen > $maxMsg) {
                return [
                    'status' => 422,
                    'field' => 'message',
                    'message' => "Pesan tidak boleh melebihi {$maxMsg} karakter.",
                ];
            }
            if (self::isLowQualitySpamText($msg)) {
                return [
                    'status' => 422,
                    'field' => 'message',
                    'message' => "Pesan tidak valid (terdeteksi pengulangan karakter berlebihan atau hanya simbol).",
                ];
            }
        }

        // 7. Validate optional identity attributes
        if (!empty($input['birth_date'])) {
            $bd = trim((string)$input['birth_date']);
            if (!preg_match('/^(\d{4})-(\d{2})-(\d{2})$/', $bd, $m) || !checkdate((int)$m[2], (int)$m[3], (int)$m[1])) {
                return [
                    'status' => 422,
                    'field' => 'birth_date',
                    'message' => "Format tanggal lahir ('birth_date') harus YYYY-MM-DD yang valid.",
                ];
            }
            if ($bd > gmdate('Y-m-d')) {
                return [
                    'status' => 422,
                    'field' => 'birth_date',
                    'message' => "Tanggal lahir tidak boleh berada di masa depan.",
                ];
            }
        }

        if (!empty($input['nik_last4']) && !preg_match('/^\d{4}$/', trim((string)$input['nik_last4']))) {
            return [
                'status' => 422,
                'field' => 'nik_last4',
                'message' => "Atribut 'nik_last4' harus terdiri dari tepat 4 digit angka.",
            ];
        }

        return null;
    }

    /**
     * Validate Interaction creation / update payload on the server
     */
    public static function validateInteractionPayload(array $input, bool $isUpdate = false, ?PDO $db = null): ?array {
        $aiViolation = self::checkAiProhibition($input, $db);
        if ($aiViolation !== null) {
            return $aiViolation;
        }

        $config = require __DIR__ . '/../config/config.php';
        $rules = $config['input_validation'] ?? [];
        $maxTitle = (int)($rules['max_title_length'] ?? 255);
        $maxDesc = (int)($rules['max_description_length'] ?? 5000);
        $maxChoice = (int)($rules['max_choice_length'] ?? 255);

        if (!$isUpdate || array_key_exists('title', $input)) {
            $title = self::normalizeWhitespace((string)($input['title'] ?? ''));
            if (self::strLen($title) < 3 || self::strLen($title) > $maxTitle) {
                return [
                    'status' => 422,
                    'field' => 'title',
                    'message' => "Judul interaksi wajib diisi dengan panjang 3 hingga {$maxTitle} karakter.",
                ];
            }
            if (self::containsHtmlOrScript($title)) {
                return [
                    'status' => 422,
                    'field' => 'title',
                    'message' => "Judul interaksi tidak boleh mengandung tag HTML atau skrip.",
                ];
            }
        }

        if (array_key_exists('description', $input) && $input['description'] !== null) {
            $desc = (string)$input['description'];
            if (self::strLen($desc) > $maxDesc || self::containsHtmlOrScript($desc)) {
                return [
                    'status' => 422,
                    'field' => 'description',
                    'message' => "Deskripsi maksimal {$maxDesc} karakter dan tidak boleh mengandung tag HTML/skrip.",
                ];
            }
        }

        if (array_key_exists('options', $input)) {
            $optErr = self::validateOptionsArray($input['options'], $maxChoice, false);
            if ($optErr !== null) {
                return $optErr;
            }
        }

        return null;
    }

    /**
     * Validate branching voting question payload
     */
    public static function validateQuestionPayload(array $input, bool $isUpdate = false, ?PDO $db = null): ?array {
        $aiViolation = self::checkAiProhibition($input, $db);
        if ($aiViolation !== null) {
            return $aiViolation;
        }

        $config = require __DIR__ . '/../config/config.php';
        $rules = $config['input_validation'] ?? [];
        $maxTitle = (int)($rules['max_title_length'] ?? 255);
        $maxDesc = (int)($rules['max_description_length'] ?? 5000);
        $maxChoice = (int)($rules['max_choice_length'] ?? 255);

        if (!$isUpdate || array_key_exists('title', $input)) {
            $title = self::normalizeWhitespace((string)($input['title'] ?? ''));
            if (self::strLen($title) < 3 || self::strLen($title) > $maxTitle || self::containsHtmlOrScript($title)) {
                return [
                    'status' => 422,
                    'field' => 'title',
                    'message' => "Judul pertanyaan wajib 3-{$maxTitle} karakter dan tidak boleh mengandung HTML/skrip.",
                ];
            }
        }

        if (array_key_exists('description', $input) && $input['description'] !== null) {
            $desc = (string)$input['description'];
            if (self::strLen($desc) > $maxDesc || self::containsHtmlOrScript($desc)) {
                return [
                    'status' => 422,
                    'field' => 'description',
                    'message' => "Deskripsi pertanyaan maksimal {$maxDesc} karakter dan tidak boleh mengandung HTML/skrip.",
                ];
            }
        }

        if (!$isUpdate || array_key_exists('options', $input)) {
            $optErr = self::validateOptionsArray($input['options'] ?? null, $maxChoice, true);
            if ($optErr !== null) {
                return $optErr;
            }
        }

        if (array_key_exists('sort_order', $input) && (int)$input['sort_order'] < 1) {
            return [
                'status' => 422,
                'field' => 'sort_order',
                'message' => "Urutan pertanyaan ('sort_order') minimal bernilai 1.",
            ];
        }

        return null;
    }

    /**
     * Shared validator for candidate/choice option arrays
     */
    private static function validateOptionsArray(mixed $options, int $maxChoice, bool $required): ?array {
        if (!is_array($options)) {
            return [
                'status' => 422,
                'field' => 'options',
                'message' => "Parameter 'options' harus berupa array.",
            ];
        }
        if ($required && empty($options)) {
            return [
                'status' => 422,
                'field' => 'options',
                'message' => "Daftar opsi pilihan kandidat wajib diisi dan tidak boleh kosong.",
            ];
        }
        $seen = [];
        foreach ($options as $opt) {
            if (!is_string($opt) || trim($opt) === '' || self::strLen(trim($opt)) > $maxChoice || self::containsHtmlOrScript($opt)) {
                return [
                    'status' => 422,
                    'field' => 'options',
                    'message' => "Setiap opsi pilihan harus berupa teks valid (1-{$maxChoice} karakter) tanpa HTML.",
                ];
            }
            $key = strtolower(trim($opt));
            if (isset($seen[$key])) {
                return [
                    'status' => 422,
                    'field' => 'options',
                    'message' => "Opsi pilihan tidak boleh duplikat ('{$opt}').",
                ];
            }
            $seen[$key] = true;
        }
        if (!empty($options) && count($options) < 2) {
            return [
                'status' => 422,
                'field' => 'options',
                'message' => "Minimal harus terdapat 2 pilihan berbeda.",
            ];
        }
        return null;
    }

    /**
     * Validate Response moderation update payload (status/reply)
     */
    public static function validateResponseUpdatePayload(array $input, ?PDO $db = null): ?array {
        $aiViolation = self::checkAiProhibition($input, $db);
        if ($aiViolation !== null) {
            return $aiViolation;
        }

        if (array_key_exists('status', $input)) {
            $allowedStatuses = ['Baru', 'Dibaca', 'Diproses', 'Selesai', 'Ditolak (Duplikat)'];
            if (!in_array((string)$input['status'], $allowedStatuses, true)) {
                return [
                    'status' => 422,
                    'field' => 'status',
                    'message' => "Status respons tidak valid. Pilihan: " . implode(', ', $allowedStatuses) . ".",
                ];
            }
        }

        if (array_key_exists('reply', $input) && $input['reply'] !== null) {
            $reply = (string)$input['reply'];
            if (self::strLen($reply) > 2000 || self::containsHtmlOrScript($reply)) {
                return [
                    'status' => 422,
                    'field' => 'reply',
                    'message' => "Tanggapan maksimal 2000 karakter dan tidak boleh mengandung tag HTML/skrip.",
                ];
            }
        }

        return null;
    }

    /**
     * Enforcement wrappers that log violation to DB and terminate HTTP request with JSON error
     */
    public static function enforcePublicSubmission(PDO $db, array $input, string $kind, string $endpoint): void {
        $err = self::validatePublicSubmissionPayload($input, $kind, $db);
        if ($err !== null) {
            $vType = ($err['status'] === 403 || str_contains(strtolower($err['message']), 'ai'))
                ? 'ai_prohibited'
                : 'invalid_input';
            self::logViolation($db, $vType, $endpoint, $err['field'] ?? null, $err['message']);
            ApiResponse::error($err['message'], (int)$err['status']);
        }
    }

    public static function enforceInteractionPayload(PDO $db, array $input, bool $isUpdate, string $endpoint): void {
        $err = self::validateInteractionPayload($input, $isUpdate, $db);
        if ($err !== null) {
            $vType = ($err['status'] === 403) ? 'ai_prohibited' : 'invalid_input';
            self::logViolation($db, $vType, $endpoint, $err['field'] ?? null, $err['message']);
            ApiResponse::error($err['message'], (int)$err['status']);
        }
    }

    public static function enforceQuestionPayload(PDO $db, array $input, bool $isUpdate, string $endpoint): void {
        $err = self::validateQuestionPayload($input, $isUpdate, $db);
        if ($err !== null) {
            $vType = ($err['status'] === 403) ? 'ai_prohibited' : 'invalid_input';
            self::logViolation($db, $vType, $endpoint, $err['field'] ?? null, $err['message']);
            ApiResponse::error($err['message'], (int)$err['status']);
        }
    }

    public static function enforceNoAiUsage(?PDO $db, array $input, string $endpoint): void {
        $err = self::checkAiProhibition($input, $db);
        if ($err !== null) {
            self::logViolation($db, 'ai_prohibited', $endpoint, $err['field'] ?? null, $err['message']);
            ApiResponse::error($err['message'], (int)$err['status']);
        }
    }

    private static function findForbiddenKeyRecursive(array $data, array $forbiddenKeys): ?string {
        foreach ($data as $key => $val) {
            if (is_string($key) && in_array(strtolower($key), $forbiddenKeys, true)) {
                return $key;
            }
            if (is_array($val)) {
                $nested = self::findForbiddenKeyRecursive($val, $forbiddenKeys);
                if ($nested !== null) {
                    return $nested;
                }
            }
        }
        return null;
    }

    private static function containsHtmlOrScript(string $value): bool {
        if ($value !== strip_tags($value)) {
            return true;
        }
        return (bool)preg_match('/(javascript\s*:|on\w+\s*=|<\s*script|<\s*iframe)/i', $value);
    }

    private static function isLowQualitySpamText(string $text): bool {
        // Only symbols/punctuation/whitespace without any alphanumeric character
        if (!preg_match('/[a-zA-Z0-9]/', $text)) {
            return true;
        }
        // Single character repeated 8+ times consecutively (e.g. "aaaaaaaa")
        if (preg_match('/(.)\1{7,}/u', $text)) {
            return true;
        }
        return false;
    }

    private static function normalizeWhitespace(string $val): string {
        return trim(preg_replace('/\s+/', ' ', $val) ?? '');
    }

    private static function strLen(string $val): int {
        return function_exists('mb_strlen') ? mb_strlen($val, 'UTF-8') : strlen($val);
    }
}
