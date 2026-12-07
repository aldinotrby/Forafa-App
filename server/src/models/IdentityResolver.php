<?php
/**
 * Identity Resolver Model
 * Mengatasi identitas orang kembar / nama yang sama:
 * 1. TIDAK menggunakan nama sebagai identitas unik.
 * 2. Menentukan identitas unik sesuai aturan platform (Google OAuth -> WhatsApp OTP -> User ID -> Unverified signals).
 * 3. Menangani data yang sama (membedakan kembar dengan akun berbeda, dan mendeteksi ambiguitas tanpa akun terverifikasi).
 * 4. Menandai kasus yang tidak dapat dipastikan otomatis untuk pemeriksaan manual.
 */

declare(strict_types=1);

require_once __DIR__ . '/GoogleAuth.php';
require_once __DIR__ . '/OTP.php';
require_once __DIR__ . '/Participant.php';
require_once __DIR__ . '/../middlewares/RateLimitMiddleware.php';

class IdentityResolver {
    /**
     * Ensure twin-identity and manual review schema extensions exist
     */
    public static function ensureTablesExist(PDO $db): void {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $respCols = $db->query("PRAGMA table_info(responses)")->fetchAll(PDO::FETCH_COLUMN, 1);
            if (!in_array('identity_status', $respCols, true)) {
                try {
                    $db->exec("ALTER TABLE responses ADD COLUMN identity_status VARCHAR(30) NOT NULL DEFAULT 'verified'");
                } catch (Throwable $e) {}
            }

            $riCols = $db->query("PRAGMA table_info(response_identities)")->fetchAll(PDO::FETCH_COLUMN, 1);
            $newRiCols = [
                'unique_identity_key' => "VARCHAR(128) NULL",
                'identity_provider' => "VARCHAR(30) NOT NULL DEFAULT 'unverified'",
                'normalized_name' => "VARCHAR(100) NULL",
                'ip_hash' => "VARCHAR(64) NULL",
                'device_fingerprint' => "VARCHAR(64) NULL",
                'extra_attributes' => "TEXT NULL",
                'verification_status' => "VARCHAR(30) NOT NULL DEFAULT 'verified'",
                'duplicate_reason' => "VARCHAR(255) NULL",
            ];
            foreach ($newRiCols as $col => $def) {
                if (!in_array($col, $riCols, true)) {
                    try {
                        $db->exec("ALTER TABLE response_identities ADD COLUMN {$col} {$def}");
                    } catch (Throwable $e) {}
                }
            }

            $db->exec("CREATE TABLE IF NOT EXISTS identity_review_cases (
                id VARCHAR(50) PRIMARY KEY,
                interaction_id VARCHAR(50) NOT NULL,
                response_id VARCHAR(50) NOT NULL,
                matched_response_id VARCHAR(50) NULL,
                match_type VARCHAR(50) NOT NULL,
                confidence_score INTEGER NOT NULL DEFAULT 50,
                shared_attributes TEXT NULL,
                status VARCHAR(30) NOT NULL DEFAULT 'pending',
                reviewer_id VARCHAR(50) NULL,
                review_note TEXT NULL,
                reviewed_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                FOREIGN KEY (interaction_id) REFERENCES interactions(id) ON DELETE CASCADE,
                FOREIGN KEY (response_id) REFERENCES responses(id) ON DELETE CASCADE,
                FOREIGN KEY (matched_response_id) REFERENCES responses(id) ON DELETE SET NULL
            )");
        } else {
            try {
                $checkResp = $db->query("SHOW COLUMNS FROM `responses` LIKE 'identity_status'")->fetch();
                if (!$checkResp) {
                    $db->exec("ALTER TABLE `responses` ADD COLUMN `identity_status` VARCHAR(30) NOT NULL DEFAULT 'verified' AFTER `is_anonymous`");
                }
            } catch (Throwable $e) {}

            $mysqlRiCols = [
                'unique_identity_key' => "VARCHAR(128) NULL AFTER `interaction_id`",
                'identity_provider' => "VARCHAR(30) NOT NULL DEFAULT 'unverified' AFTER `unique_identity_key`",
                'normalized_name' => "VARCHAR(100) NULL AFTER `name`",
                'ip_hash' => "VARCHAR(64) NULL AFTER `is_anonymous`",
                'device_fingerprint' => "VARCHAR(64) NULL AFTER `ip_hash`",
                'extra_attributes' => "JSON NULL AFTER `device_fingerprint`",
                'verification_status' => "VARCHAR(30) NOT NULL DEFAULT 'verified' AFTER `extra_attributes`",
                'duplicate_reason' => "VARCHAR(255) NULL AFTER `verification_status`",
            ];
            foreach ($mysqlRiCols as $col => $def) {
                try {
                    $check = $db->query("SHOW COLUMNS FROM `response_identities` LIKE '{$col}'")->fetch();
                    if (!$check) {
                        $db->exec("ALTER TABLE `response_identities` ADD COLUMN `{$col}` {$def}");
                    }
                } catch (Throwable $e) {}
            }

            $db->exec("CREATE TABLE IF NOT EXISTS `identity_review_cases` (
                `id` VARCHAR(50) NOT NULL,
                `interaction_id` VARCHAR(50) NOT NULL,
                `response_id` VARCHAR(50) NOT NULL,
                `matched_response_id` VARCHAR(50) NULL,
                `match_type` VARCHAR(50) NOT NULL,
                `confidence_score` INT NOT NULL DEFAULT 50,
                `shared_attributes` JSON NULL,
                `status` VARCHAR(30) NOT NULL DEFAULT 'pending',
                `reviewer_id` VARCHAR(50) NULL,
                `review_note` TEXT NULL,
                `reviewed_at` DATETIME NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_irc_interaction` (`interaction_id`),
                KEY `idx_irc_response` (`response_id`),
                KEY `idx_irc_status` (`status`),
                CONSTRAINT `fk_irc_interaction` FOREIGN KEY (`interaction_id`) REFERENCES `interactions` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_irc_response` FOREIGN KEY (`response_id`) REFERENCES `responses` (`id`) ON DELETE CASCADE,
                CONSTRAINT `fk_irc_matched_response` FOREIGN KEY (`matched_response_id`) REFERENCES `responses` (`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_irc_reviewer` FOREIGN KEY (`reviewer_id`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }

    /**
     * Normalize display name for comparison ONLY (never used as a unique key)
     */
    public static function normalizeName(?string $name): ?string {
        if ($name === null) {
            return null;
        }
        $clean = strtolower(trim(preg_replace('/\s+/', ' ', $name) ?? ''));
        return $clean !== '' ? $clean : null;
    }

    /**
     * Compute anonymized IP hash and device fingerprint from request
     */
    public static function extractClientSignals(array $input): array {
        $ip = trim((string)($input['_client_ip'] ?? RateLimitMiddleware::getClientIp()));
        $userAgent = trim((string)($input['_user_agent'] ?? ($_SERVER['HTTP_USER_AGENT'] ?? 'unknown')));
        $rawFingerprint = trim((string)($input['device_fingerprint'] ?? $_SERVER['HTTP_X_DEVICE_FINGERPRINT'] ?? ''));

        $ipHash = hash('sha256', $ip);
        $deviceFingerprint = $rawFingerprint !== ''
            ? hash('sha256', $rawFingerprint)
            : hash('sha256', $userAgent);

        return [
            'ip_hash' => $ipHash,
            'device_fingerprint' => $deviceFingerprint,
            'has_explicit_fingerprint' => $rawFingerprint !== '',
        ];
    }

    /**
     * Resolve canonical platform identity according to Forafa platform rules.
     * Priority:
     * 1. Verified Google OAuth Token
     * 2. Verified WhatsApp OTP Token
     * 3. Authenticated Platform User ID
     * 4. Unverified / Anonymous Client Signals (never uses display name as unique ID)
     */
    public static function resolvePlatformIdentity(
        PDO $db,
        array $interaction,
        array $input,
        ?array $authUser = null,
        bool $isAnonymous = false
    ): array {
        self::ensureTablesExist($db);
        $signals = self::extractClientSignals($input);
        $interactionId = $interaction['id'];

        $googleToken = trim((string)($input['google_token'] ?? $input['google_id_token'] ?? $input['id_token'] ?? ''));
        $phone = trim((string)($input['phone'] ?? $input['phone_number'] ?? ''));
        $waToken = trim((string)($input['verification_token'] ?? $input['otp_token'] ?? ''));

        // 1. Google OAuth Identity Rule
        if ($googleToken !== '') {
            $googlePayload = GoogleAuth::verifyIdToken($googleToken);
            if (!$googlePayload) {
                return [
                    'error' => "Token Google OAuth tidak valid atau telah kedaluwarsa.",
                    'status_code' => 401,
                ];
            }

            $googleId = $googlePayload['google_id'];
            if (Participant::hasVoted($db, $interactionId, Participant::TYPE_GOOGLE, $googleId)) {
                return [
                    'error' => "Akun Google ini sudah pernah digunakan untuk mengisi voting ini. Setiap akun Google hanya dapat mengisi satu kali.",
                    'status_code' => 409,
                ];
            }

            return [
                'error' => null,
                'is_verified_unique' => true,
                'provider' => Participant::TYPE_GOOGLE,
                'raw_identifier' => $googleId,
                'unique_identity_key' => 'google:' . Participant::hashIdentifier($googleId),
                'ip_hash' => $signals['ip_hash'],
                'device_fingerprint' => $signals['device_fingerprint'],
                'google_payload' => $googlePayload,
            ];
        }

        // 2. WhatsApp OTP Identity Rule
        if ($phone !== '' || $waToken !== '') {
            if ($phone === '' || $waToken === '') {
                return [
                    'error' => "Nomor WhatsApp dan token verifikasi OTP wajib disertakan bersamaan.",
                    'status_code' => 422,
                ];
            }

            $cleanPhone = OTP::normalizePhoneNumber($phone);
            if (!OTP::validateToken($db, $cleanPhone, $waToken, $interactionId)) {
                return [
                    'error' => "Token verifikasi WhatsApp OTP tidak valid atau sudah kedaluwarsa.",
                    'status_code' => 401,
                ];
            }

            if (Participant::hasVoted($db, $interactionId, Participant::TYPE_WHATSAPP, $cleanPhone)) {
                return [
                    'error' => "Nomor WhatsApp ini sudah pernah digunakan untuk mengisi voting ini. Setiap nomor hanya dapat mengisi satu kali.",
                    'status_code' => 409,
                ];
            }

            return [
                'error' => null,
                'is_verified_unique' => true,
                'provider' => Participant::TYPE_WHATSAPP,
                'raw_identifier' => $cleanPhone,
                'unique_identity_key' => 'whatsapp:' . Participant::hashIdentifier($cleanPhone),
                'ip_hash' => $signals['ip_hash'],
                'device_fingerprint' => $signals['device_fingerprint'],
            ];
        }

        // 3. Authenticated Platform User Rule
        if ($authUser && !empty($authUser['id'])) {
            $userId = (string)$authUser['id'];
            if (Participant::hasVoted($db, $interactionId, Participant::TYPE_USER, $userId)) {
                return [
                    'error' => "Akun pengguna platform ini sudah pernah mengisi voting pada link ini.",
                    'status_code' => 409,
                ];
            }

            return [
                'error' => null,
                'is_verified_unique' => true,
                'provider' => Participant::TYPE_USER,
                'raw_identifier' => $userId,
                'unique_identity_key' => 'user:' . $userId,
                'ip_hash' => $signals['ip_hash'],
                'device_fingerprint' => $signals['device_fingerprint'],
            ];
        }

        // 4. Fallback Unverified / Anonymous Client (NEVER uses name as unique key)
        $provider = $isAnonymous ? 'anonymous_unverified' : 'unverified';
        return [
            'error' => null,
            'is_verified_unique' => false,
            'provider' => $provider,
            'raw_identifier' => null,
            'unique_identity_key' => null,
            'ip_hash' => $signals['ip_hash'],
            'device_fingerprint' => $signals['device_fingerprint'],
        ];
    }

    /**
     * Handle identical / twin data & determine if manual review is needed.
     * - If platform identity IS verified unique (e.g. different Google / WhatsApp / User ID),
     *   identical names are allowed automatically as verified distinct individuals!
     * - If platform identity is NOT verified unique, identical names or matching device+IP/attributes
     *   are flagged for manual inspection (`needs_manual_review`) instead of blindly blocking twins.
     */
    public static function evaluateTwinOrSameData(
        PDO $db,
        array $interaction,
        array $resolved,
        ?string $name,
        bool $isAnonymous,
        array $input = []
    ): array {
        self::ensureTablesExist($db);
        $interactionId = $interaction['id'];
        $normName = $isAnonymous ? null : self::normalizeName($name);

        $extraAttrs = [];
        foreach (['birth_date', 'rt_rw', 'address', 'nik_last4'] as $attrKey) {
            if (!empty($input[$attrKey])) {
                $extraAttrs[$attrKey] = trim((string)$input[$attrKey]);
            }
        }

        // Fetch existing non-rejected identities for this interaction
        $stmt = $db->prepare("
            SELECT ri.*, r.identity_status, r.created_at AS response_created_at
            FROM response_identities ri
            INNER JOIN responses r ON r.id = ri.response_id
            WHERE ri.interaction_id = :iid
              AND COALESCE(r.identity_status, 'verified') != 'rejected_duplicate'
            ORDER BY ri.created_at ASC
        ");
        $stmt->execute([':iid' => $interactionId]);
        $existingIdentities = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];

        $sameNameMatch = null;
        $sameDeviceAndIpMatch = null;
        $sameAttributesMatch = null;

        foreach ($existingIdentities as $row) {
            $existingNormName = $row['normalized_name'] ?? self::normalizeName($row['name'] ?? null);
            $existingAnon = !empty($row['is_anonymous']);

            // Name match (only for non-anonymous submissions)
            if (!$isAnonymous && $normName !== null && !$existingAnon && $existingNormName === $normName) {
                $sameNameMatch = $row;
            }

            // Device + IP match (both hashes present and identical)
            if (!empty($resolved['ip_hash']) && !empty($resolved['device_fingerprint'])
                && ($row['ip_hash'] ?? null) === $resolved['ip_hash']
                && ($row['device_fingerprint'] ?? null) === $resolved['device_fingerprint']
            ) {
                $sameDeviceAndIpMatch = $row;
            }

            // Auxiliary attributes match (e.g., same birth_date + rt_rw)
            if (!empty($extraAttrs) && !empty($row['extra_attributes'])) {
                $rowAttrs = is_string($row['extra_attributes'])
                    ? (json_decode($row['extra_attributes'], true) ?: [])
                    : (array)$row['extra_attributes'];
                if (!empty($extraAttrs['birth_date']) && !empty($rowAttrs['birth_date'])
                    && strtolower($extraAttrs['birth_date']) === strtolower($rowAttrs['birth_date'])
                ) {
                    $sameAttributesMatch = $row;
                }
            }
        }

        // Case 1: Platform Identity IS Verified & Distinct (e.g. Twin A uses Google A, Twin B uses Google B)
        if (!empty($resolved['is_verified_unique'])) {
            $reason = null;
            if ($sameNameMatch !== null) {
                $reason = "Nama sama terdeteksi, namun dipastikan individu berbeda melalui verifikasi platform (" . $resolved['provider'] . ").";
            }

            return [
                'needs_manual_review' => false,
                'identity_status' => 'verified',
                'verification_status' => 'verified',
                'same_name_detected' => ($sameNameMatch !== null),
                'duplicate_reason' => $reason,
                'extra_attributes' => $extraAttrs,
            ];
        }

        // Case 2: Unverified Submission — Check ambiguous twin / duplicate data
        // 2a. Identical name without strong verification
        if ($sameNameMatch !== null) {
            $sameDevice = (!empty($sameNameMatch['ip_hash']) && $sameNameMatch['ip_hash'] === $resolved['ip_hash']
                && !empty($sameNameMatch['device_fingerprint']) && $sameNameMatch['device_fingerprint'] === $resolved['device_fingerprint']);

            $matchType = $sameDevice ? 'same_name_and_device' : 'same_name_unverified';
            $score = $sameDevice ? 85 : 65;
            $reason = $sameDevice
                ? "Nama sama dan berasal dari IP/perangkat yang sama tanpa verifikasi akun unik; memerlukan pemeriksaan manual."
                : "Nama sama dengan pengisi sebelumnya tanpa verifikasi akun unik (kemungkinan orang kembar/nama sama atau pengisian ganda).";

            return [
                'needs_manual_review' => true,
                'identity_status' => 'needs_review',
                'verification_status' => 'needs_manual_review',
                'same_name_detected' => true,
                'matched_response_id' => $sameNameMatch['response_id'],
                'match_type' => $matchType,
                'confidence_score' => $score,
                'duplicate_reason' => $reason,
                'shared_attributes' => [
                    'normalized_name' => $normName,
                    'ip_matched' => (($sameNameMatch['ip_hash'] ?? null) === $resolved['ip_hash']),
                    'device_matched' => (($sameNameMatch['device_fingerprint'] ?? null) === $resolved['device_fingerprint']),
                    'same_birth_date' => (!empty($extraAttrs['birth_date']) && $sameAttributesMatch !== null),
                ],
                'extra_attributes' => $extraAttrs,
            ];
        }

        // 2b. Same IP & device fingerprint in a vote interaction (could be family member sharing phone OR duplicate submit)
        if ($sameDeviceAndIpMatch !== null && ($interaction['kind'] ?? '') === 'vote') {
            $shared = [
                'ip_matched' => true,
                'device_matched' => true,
                'privacy_preserved' => ($isAnonymous || !empty($sameDeviceAndIpMatch['is_anonymous'])),
            ];
            if (!$isAnonymous && $normName !== null) {
                $shared['submitted_name'] = $normName;
            }

            return [
                'needs_manual_review' => true,
                'identity_status' => 'needs_review',
                'verification_status' => 'needs_manual_review',
                'same_name_detected' => false,
                'matched_response_id' => $sameDeviceAndIpMatch['response_id'],
                'match_type' => 'same_device_and_ip',
                'confidence_score' => 70,
                'duplicate_reason' => "Perangkat dan jaringan yang sama terdeteksi pada voting tanpa verifikasi akun unik; memerlukan pemeriksaan manual.",
                'shared_attributes' => $shared,
                'extra_attributes' => $extraAttrs,
            ];
        }

        // 2c. Same birth date / auxiliary attributes with different spelling/nickname
        if ($sameAttributesMatch !== null) {
            $shared = [
                'birth_date_matched' => $extraAttrs['birth_date'] ?? null,
                'ip_matched' => (($sameAttributesMatch['ip_hash'] ?? null) === $resolved['ip_hash']),
            ];

            return [
                'needs_manual_review' => true,
                'identity_status' => 'needs_review',
                'verification_status' => 'needs_manual_review',
                'same_name_detected' => false,
                'matched_response_id' => $sameAttributesMatch['response_id'],
                'match_type' => 'same_attributes',
                'confidence_score' => 75,
                'duplicate_reason' => "Atribut identitas pendukung (tanggal lahir) sama dengan peserta lain; memerlukan pemeriksaan manual.",
                'shared_attributes' => $shared,
                'extra_attributes' => $extraAttrs,
            ];
        }

        // Case 3: Clean submission without ambiguity
        return [
            'needs_manual_review' => false,
            'identity_status' => 'verified',
            'verification_status' => 'verified',
            'same_name_detected' => false,
            'duplicate_reason' => null,
            'extra_attributes' => $extraAttrs,
        ];
    }

    /**
     * Create a pending manual identity review case in `identity_review_cases`
     */
    public static function createReviewCase(
        PDO $db,
        string $interactionId,
        string $responseId,
        array $evaluation
    ): array {
        self::ensureTablesExist($db);

        $caseId = 'irc_' . bin2hex(random_bytes(4));
        $now = gmdate('Y-m-d H:i:s');
        $sharedJson = json_encode($evaluation['shared_attributes'] ?? []);

        $stmt = $db->prepare("
            INSERT INTO identity_review_cases (
                id, interaction_id, response_id, matched_response_id,
                match_type, confidence_score, shared_attributes, status, created_at
            ) VALUES (
                :id, :iid, :rid, :mrid,
                :mtype, :score, :shared, 'pending', :created_at
            )
        ");
        $stmt->execute([
            ':id' => $caseId,
            ':iid' => $interactionId,
            ':rid' => $responseId,
            ':mrid' => $evaluation['matched_response_id'] ?? null,
            ':mtype' => $evaluation['match_type'] ?? 'same_name_unverified',
            ':score' => (int)($evaluation['confidence_score'] ?? 50),
            ':shared' => $sharedJson,
            ':created_at' => $now,
        ]);

        return [
            'id' => $caseId,
            'interaction_id' => $interactionId,
            'response_id' => $responseId,
            'matched_response_id' => $evaluation['matched_response_id'] ?? null,
            'match_type' => $evaluation['match_type'] ?? 'same_name_unverified',
            'confidence_score' => (int)($evaluation['confidence_score'] ?? 50),
            'shared_attributes' => $evaluation['shared_attributes'] ?? [],
            'status' => 'pending',
            'created_at' => gmdate('Y-m-d\TH:i:s\Z', strtotime($now)),
        ];
    }
}
