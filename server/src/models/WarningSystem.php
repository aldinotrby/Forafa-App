<?php
/**
 * Warning System Model (Sistem Peringatan Pengguna)
 * 1. Mencatat riwayat pelanggaran pengguna / aktor publik (`user_violations`).
 * 2. Menghitung akumulasi poin dan tingkat peringatan (Level 0 - Level 4).
 * 3. Menerapkan konsekuensi otomatis sesuai kebijakan platform (`user_sanctions` & `users`):
 *    - Level 0 (0-1 poin)  : active (catatan ringan)
 *    - Level 1 (2-3 poin)  : warned (peringatan tertulis / notifikasi)
 *    - Level 2 (4-6 poin)  : restricted (pembatasan fitur / cooldown 15 menit)
 *    - Level 3 (7-9 poin)  : suspended (penangguhan akun sementara 24 jam + cabut session)
 *    - Level 4 (>=10 poin) : banned (pemblokiran permanen + cabut seluruh session)
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/Session.php';
require_once __DIR__ . '/Notification.php';

class WarningSystem {
    public const STATUS_ACTIVE = 'active';
    public const STATUS_WARNED = 'warned';
    public const STATUS_RESTRICTED = 'restricted';
    public const STATUS_SUSPENDED = 'suspended';
    public const STATUS_BANNED = 'banned';

    /**
     * Ensure warning columns on `users` and tables `user_violations` + `user_sanctions` exist
     */
    public static function ensureTablesExist(PDO $db): void {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $userCols = $db->query("PRAGMA table_info(users)")->fetchAll(PDO::FETCH_COLUMN, 1);
            $newUserCols = [
                'warning_points' => "INTEGER NOT NULL DEFAULT 0",
                'warning_level' => "INTEGER NOT NULL DEFAULT 0",
                'account_status' => "VARCHAR(30) NOT NULL DEFAULT 'active'",
                'suspended_until' => "DATETIME NULL",
                'last_violation_at' => "DATETIME NULL",
            ];
            foreach ($newUserCols as $col => $def) {
                if (!in_array($col, $userCols, true)) {
                    try {
                        $db->exec("ALTER TABLE users ADD COLUMN {$col} {$def}");
                    } catch (Throwable $e) {}
                }
            }

            $db->exec("CREATE TABLE IF NOT EXISTS user_violations (
                id VARCHAR(50) PRIMARY KEY,
                user_id VARCHAR(50) NULL,
                actor_key VARCHAR(128) NOT NULL,
                violation_type VARCHAR(60) NOT NULL,
                severity VARCHAR(20) NOT NULL DEFAULT 'medium',
                points INTEGER NOT NULL DEFAULT 2,
                warning_level_at_event INTEGER NOT NULL DEFAULT 0,
                consequence_applied VARCHAR(60) NOT NULL DEFAULT 'none',
                endpoint VARCHAR(150) NULL,
                description TEXT NOT NULL,
                issued_by VARCHAR(50) NULL,
                is_resolved INTEGER NOT NULL DEFAULT 0,
                resolved_note TEXT NULL,
                resolved_at DATETIME NULL,
                expires_at DATETIME NULL,
                created_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");

            $db->exec("CREATE TABLE IF NOT EXISTS user_sanctions (
                id VARCHAR(50) PRIMARY KEY,
                user_id VARCHAR(50) NULL,
                actor_key VARCHAR(128) NOT NULL UNIQUE,
                total_points INTEGER NOT NULL DEFAULT 0,
                warning_level INTEGER NOT NULL DEFAULT 0,
                sanction_status VARCHAR(30) NOT NULL DEFAULT 'active',
                restricted_until DATETIME NULL,
                suspended_until DATETIME NULL,
                last_violation_at DATETIME NULL,
                updated_at DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP
            )");
        } else {
            $mysqlUserCols = [
                'warning_points' => "INT NOT NULL DEFAULT 0 AFTER `role`",
                'warning_level' => "INT NOT NULL DEFAULT 0 AFTER `warning_points`",
                'account_status' => "VARCHAR(30) NOT NULL DEFAULT 'active' AFTER `warning_level`",
                'suspended_until' => "DATETIME NULL AFTER `account_status`",
                'last_violation_at' => "DATETIME NULL AFTER `suspended_until`",
            ];
            foreach ($mysqlUserCols as $col => $def) {
                try {
                    $check = $db->query("SHOW COLUMNS FROM `users` LIKE '{$col}'")->fetch();
                    if (!$check) {
                        $db->exec("ALTER TABLE `users` ADD COLUMN `{$col}` {$def}");
                    }
                } catch (Throwable $e) {}
            }

            $db->exec("CREATE TABLE IF NOT EXISTS `user_violations` (
                `id` VARCHAR(50) NOT NULL,
                `user_id` VARCHAR(50) NULL,
                `actor_key` VARCHAR(128) NOT NULL,
                `violation_type` VARCHAR(60) NOT NULL,
                `severity` VARCHAR(20) NOT NULL DEFAULT 'medium',
                `points` INT NOT NULL DEFAULT 2,
                `warning_level_at_event` INT NOT NULL DEFAULT 0,
                `consequence_applied` VARCHAR(60) NOT NULL DEFAULT 'none',
                `endpoint` VARCHAR(150) NULL,
                `description` TEXT NOT NULL,
                `issued_by` VARCHAR(50) NULL,
                `is_resolved` TINYINT(1) NOT NULL DEFAULT 0,
                `resolved_note` TEXT NULL,
                `resolved_at` DATETIME NULL,
                `expires_at` DATETIME NULL,
                `created_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                KEY `idx_uv_user_id` (`user_id`),
                KEY `idx_uv_actor_key` (`actor_key`),
                KEY `idx_uv_resolved` (`is_resolved`),
                KEY `idx_uv_created` (`created_at`),
                CONSTRAINT `fk_uv_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE SET NULL,
                CONSTRAINT `fk_uv_issuer` FOREIGN KEY (`issued_by`) REFERENCES `users` (`id`) ON DELETE SET NULL
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");

            $db->exec("CREATE TABLE IF NOT EXISTS `user_sanctions` (
                `id` VARCHAR(50) NOT NULL,
                `user_id` VARCHAR(50) NULL,
                `actor_key` VARCHAR(128) NOT NULL,
                `total_points` INT NOT NULL DEFAULT 0,
                `warning_level` INT NOT NULL DEFAULT 0,
                `sanction_status` VARCHAR(30) NOT NULL DEFAULT 'active',
                `restricted_until` DATETIME NULL,
                `suspended_until` DATETIME NULL,
                `last_violation_at` DATETIME NULL,
                `updated_at` DATETIME NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP,
                PRIMARY KEY (`id`),
                UNIQUE KEY `uk_us_actor_key` (`actor_key`),
                KEY `idx_us_user_id` (`user_id`),
                KEY `idx_us_status` (`sanction_status`),
                CONSTRAINT `fk_us_user` FOREIGN KEY (`user_id`) REFERENCES `users` (`id`) ON DELETE CASCADE
            ) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci");
        }
    }

    /**
     * Derive canonical actor key for violation & sanction tracking
     */
    public static function buildActorKey(?string $userId = null, ?string $ipHash = null): string {
        if (!empty($userId)) {
            return 'user:' . trim($userId);
        }
        $hash = $ipHash ?: hash('sha256', self::getClientIp());
        return 'ip:' . $hash;
    }

    public static function getClientIp(): string {
        if (!empty($_SERVER['HTTP_X_FORWARDED_FOR'])) {
            $ips = explode(',', $_SERVER['HTTP_X_FORWARDED_FOR']);
            return trim($ips[0]);
        }
        return $_SERVER['REMOTE_ADDR'] ?? '127.0.0.1';
    }

    /**
     * Map cumulative points to Warning Level, Status, and Consequence
     */
    public static function computeLevelAndConsequence(int $totalPoints): array {
        $config = require __DIR__ . '/../config/config.php';
        $thresholds = $config['warning_policy']['thresholds'] ?? [];

        $lvl1 = (int)($thresholds['level_1_warned'] ?? 2);
        $lvl2 = (int)($thresholds['level_2_restricted'] ?? 4);
        $lvl3 = (int)($thresholds['level_3_suspended'] ?? 7);
        $lvl4 = (int)($thresholds['level_4_banned'] ?? 10);

        if ($totalPoints >= $lvl4) {
            return [
                'level' => 4,
                'status' => self::STATUS_BANNED,
                'consequence' => 'permanent_ban',
                'label' => 'Peringatan Level 4 — Pemblokiran Permanen',
            ];
        }
        if ($totalPoints >= $lvl3) {
            return [
                'level' => 3,
                'status' => self::STATUS_SUSPENDED,
                'consequence' => 'suspend_24h',
                'label' => 'Peringatan Level 3 — Penangguhan Akun Sementara',
            ];
        }
        if ($totalPoints >= $lvl2) {
            return [
                'level' => 2,
                'status' => self::STATUS_RESTRICTED,
                'consequence' => 'cooldown_15m',
                'label' => 'Peringatan Level 2 — Pembatasan Fitur Sementara',
            ];
        }
        if ($totalPoints >= $lvl1) {
            return [
                'level' => 1,
                'status' => self::STATUS_WARNED,
                'consequence' => 'warning_notice',
                'label' => 'Peringatan Level 1 — Peringatan Tertulis',
            ];
        }

        return [
            'level' => 0,
            'status' => self::STATUS_ACTIVE,
            'consequence' => 'none',
            'label' => 'Normal (Tanpa Sanksi Aktif)',
        ];
    }

    /**
     * Resolve point weight from severity name
     */
    public static function getPointsForSeverity(string $severity): int {
        $config = require __DIR__ . '/../config/config.php';
        $weights = $config['warning_policy']['severity_points'] ?? [
            'low' => 1,
            'medium' => 2,
            'high' => 3,
            'critical' => 5,
        ];
        $key = strtolower(trim($severity));
        return (int)($weights[$key] ?? 2);
    }

    /**
     * Record a violation, recalculate warning level, and apply agreed consequences
     */
    public static function recordViolation(PDO $db, array $data, ?int $nowTs = null): array {
        $config = require __DIR__ . '/../config/config.php';
        self::ensureTablesExist($db);

        $now = $nowTs ?? time();
        $nowIso = gmdate('Y-m-d H:i:s', $now);

        $userId = !empty($data['user_id']) ? trim((string)$data['user_id']) : null;
        $ipHash = !empty($data['ip_hash']) ? trim((string)$data['ip_hash']) : null;
        $actorKey = !empty($data['actor_key'])
            ? trim((string)$data['actor_key'])
            : self::buildActorKey($userId, $ipHash);

        $severity = strtolower(trim((string)($data['severity'] ?? 'medium')));
        if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
            $severity = 'medium';
        }

        $points = isset($data['points'])
            ? max(1, (int)$data['points'])
            : self::getPointsForSeverity($severity);

        $expiryDays = (int)($config['warning_policy']['violation_expiry_days'] ?? 30);
        $expiresAt = $expiryDays > 0 ? gmdate('Y-m-d H:i:s', $now + ($expiryDays * 86400)) : null;

        $violationId = 'uv_' . bin2hex(random_bytes(4));

        $stmt = $db->prepare("
            INSERT INTO user_violations (
                id, user_id, actor_key, violation_type, severity, points,
                warning_level_at_event, consequence_applied, endpoint, description,
                issued_by, is_resolved, expires_at, created_at
            ) VALUES (
                :id, :uid, :actor, :vtype, :sev, :pts,
                0, 'none', :ep, :descr,
                :issuer, 0, :exp, :created
            )
        ");
        $stmt->execute([
            ':id' => $violationId,
            ':uid' => $userId,
            ':actor' => $actorKey,
            ':vtype' => trim((string)($data['violation_type'] ?? 'policy_violation')),
            ':sev' => $severity,
            ':pts' => $points,
            ':ep' => $data['endpoint'] ?? null,
            ':descr' => trim((string)($data['description'] ?? 'Pelanggaran kebijakan platform.')),
            ':issuer' => $data['issued_by'] ?? null,
            ':exp' => $expiresAt,
            ':created' => $nowIso,
        ]);

        // Recalculate active total points & apply consequences
        $state = self::recalculateAndApplyConsequence($db, $actorKey, $userId, $now, true);

        // Snapshot resulting level and consequence onto this violation record
        $upSnap = $db->prepare("
            UPDATE user_violations
            SET warning_level_at_event = :lvl, consequence_applied = :cons
            WHERE id = :id
        ");
        $upSnap->execute([
            ':lvl' => $state['warning_level'],
            ':cons' => $state['consequence'],
            ':id' => $violationId,
        ]);

        return [
            'violation' => self::findViolationById($db, $violationId),
            'sanction_state' => $state,
        ];
    }

    /**
     * Resolve / pardon a violation and recalculate user's warning state
     */
    public static function resolveViolation(
        PDO $db,
        string $violationId,
        string $adminId,
        ?string $note = null,
        ?int $nowTs = null
    ): array {
        self::ensureTablesExist($db);
        $violation = self::findViolationById($db, $violationId);
        if (!$violation) {
            throw new InvalidArgumentException("Riwayat pelanggaran tidak ditemukan.");
        }

        $now = $nowTs ?? time();
        $nowIso = gmdate('Y-m-d H:i:s', $now);

        $stmt = $db->prepare("
            UPDATE user_violations
            SET is_resolved = 1, resolved_note = :note, resolved_at = :resolved_at
            WHERE id = :id
        ");
        $stmt->execute([
            ':note' => $note ?: "Diselesaikan / dipulihkan oleh Admin ({$adminId}).",
            ':resolved_at' => $nowIso,
            ':id' => $violationId,
        ]);

        $state = self::recalculateAndApplyConsequence(
            $db,
            $violation['actor_key'],
            $violation['user_id'] ?: null,
            $now,
            false
        );

        return [
            'violation' => self::findViolationById($db, $violationId),
            'sanction_state' => $state,
        ];
    }

    /**
     * Recalculate cumulative active points for an actor/user and apply progressive sanctions
     */
    public static function recalculateAndApplyConsequence(
        PDO $db,
        string $actorKey,
        ?string $userId,
        int $nowTs,
        bool $isNewViolation
    ): array {
        $config = require __DIR__ . '/../config/config.php';
        $nowIso = gmdate('Y-m-d H:i:s', $nowTs);

        if ($userId !== null) {
            $stmtPts = $db->prepare("
                SELECT COALESCE(SUM(points), 0) AS total
                FROM user_violations
                WHERE (user_id = :uid OR actor_key = :actor)
                  AND is_resolved = 0
                  AND (expires_at IS NULL OR expires_at > :now)
            ");
            $stmtPts->execute([':uid' => $userId, ':actor' => $actorKey, ':now' => $nowIso]);
        } else {
            $stmtPts = $db->prepare("
                SELECT COALESCE(SUM(points), 0) AS total
                FROM user_violations
                WHERE actor_key = :actor
                  AND is_resolved = 0
                  AND (expires_at IS NULL OR expires_at > :now)
            ");
            $stmtPts->execute([':actor' => $actorKey, ':now' => $nowIso]);
        }

        $totalPoints = (int)($stmtPts->fetch()['total'] ?? 0);
        $tier = self::computeLevelAndConsequence($totalPoints);

        $cooldownMins = (int)($config['warning_policy']['cooldown_minutes'] ?? 15);
        $suspendHours = (int)($config['warning_policy']['suspend_hours'] ?? 24);

        $restrictedUntil = null;
        $suspendedUntil = null;

        if ($tier['level'] === 2 && $isNewViolation) {
            $restrictedUntil = gmdate('Y-m-d H:i:s', $nowTs + ($cooldownMins * 60));
        } elseif ($tier['level'] === 3 && $isNewViolation) {
            $suspendedUntil = gmdate('Y-m-d H:i:s', $nowTs + ($suspendHours * 3600));
        }

        // Preserve existing non-expired restriction/suspension if triggered during recalculation without new violation
        if (!$isNewViolation) {
            $existingSanction = self::findSanctionByActor($db, $actorKey);
            if ($tier['level'] === 2 && $existingSanction && !empty($existingSanction['restricted_until']) && strtotime($existingSanction['restricted_until']) > $nowTs) {
                $restrictedUntil = $existingSanction['restricted_until'];
            }
            if ($tier['level'] === 3 && $existingSanction && !empty($existingSanction['suspended_until']) && strtotime($existingSanction['suspended_until']) > $nowTs) {
                $suspendedUntil = $existingSanction['suspended_until'];
            }
        }

        // Upsert into user_sanctions
        $existing = self::findSanctionByActor($db, $actorKey);
        if ($existing) {
            $up = $db->prepare("
                UPDATE user_sanctions
                SET user_id = COALESCE(:uid, user_id),
                    total_points = :pts,
                    warning_level = :lvl,
                    sanction_status = :st,
                    restricted_until = :r_until,
                    suspended_until = :s_until,
                    last_violation_at = CASE WHEN :is_new = 1 THEN :now ELSE last_violation_at END,
                    updated_at = :now2
                WHERE actor_key = :actor
            ");
            $up->execute([
                ':uid' => $userId,
                ':pts' => $totalPoints,
                ':lvl' => $tier['level'],
                ':st' => $tier['status'],
                ':r_until' => $restrictedUntil,
                ':s_until' => $suspendedUntil,
                ':is_new' => $isNewViolation ? 1 : 0,
                ':now' => $nowIso,
                ':now2' => $nowIso,
                ':actor' => $actorKey,
            ]);
        } else {
            $sanctionId = 'us_' . bin2hex(random_bytes(4));
            $ins = $db->prepare("
                INSERT INTO user_sanctions (
                    id, user_id, actor_key, total_points, warning_level, sanction_status,
                    restricted_until, suspended_until, last_violation_at, updated_at
                ) VALUES (
                    :id, :uid, :actor, :pts, :lvl, :st,
                    :r_until, :s_until, :last_v, :upd
                )
            ");
            $ins->execute([
                ':id' => $sanctionId,
                ':uid' => $userId,
                ':actor' => $actorKey,
                ':pts' => $totalPoints,
                ':lvl' => $tier['level'],
                ':st' => $tier['status'],
                ':r_until' => $restrictedUntil,
                ':s_until' => $suspendedUntil,
                ':last_v' => $isNewViolation ? $nowIso : null,
                ':upd' => $nowIso,
            ]);
        }

        // Sync user columns & enforce account-level consequences
        if ($userId !== null) {
            $stmtUser = $db->prepare("
                UPDATE users
                SET warning_points = :pts,
                    warning_level = :lvl,
                    account_status = :st,
                    suspended_until = :s_until,
                    last_violation_at = CASE WHEN :is_new = 1 THEN :now ELSE last_violation_at END
                WHERE id = :uid
            ");
            $stmtUser->execute([
                ':pts' => $totalPoints,
                ':lvl' => $tier['level'],
                ':st' => $tier['status'],
                ':s_until' => $suspendedUntil,
                ':is_new' => $isNewViolation ? 1 : 0,
                ':now' => $nowIso,
                ':uid' => $userId,
            ]);

            // Consequence actions on Level 3 & Level 4: revoke active sessions immediately
            if ($tier['level'] >= 3) {
                try {
                    Session::revokeAllForUser($db, $userId);
                } catch (Throwable $e) {}
            }

            // Send notification to warned user when a new violation raises level >= 1
            if ($isNewViolation && $tier['level'] >= 1) {
                try {
                    Notification::create($db, [
                        'user_id' => $userId,
                        'type' => 'warning',
                        'title' => $tier['label'],
                        'message' => "Poin pelanggaran aktif Anda saat ini: {$totalPoints} poin. Status akun: {$tier['status']}.",
                    ]);
                } catch (Throwable $e) {}
            }
        }

        return [
            'actor_key' => $actorKey,
            'user_id' => $userId,
            'total_points' => $totalPoints,
            'warning_level' => $tier['level'],
            'sanction_status' => $tier['status'],
            'consequence' => $tier['consequence'],
            'label' => $tier['label'],
            'restricted_until' => $restrictedUntil ? gmdate('Y-m-d\TH:i:s\Z', strtotime($restrictedUntil)) : null,
            'suspended_until' => $suspendedUntil ? gmdate('Y-m-d\TH:i:s\Z', strtotime($suspendedUntil)) : null,
        ];
    }

    /**
     * Check whether an actor/user is currently allowed to perform an action (`general`, `auth`, `submit`, `create_interaction`).
     * Automatically lifts expired temporary restrictions/suspensions.
     * Returns null when allowed, or error payload array when blocked.
     */
    public static function checkActorAccess(
        PDO $db,
        ?string $userId = null,
        ?string $actorKey = null,
        string $scope = 'general',
        ?int $nowTs = null
    ): ?array {
        $config = require __DIR__ . '/../config/config.php';
        if (empty($config['warning_policy']['enabled'])) {
            return null;
        }

        self::ensureTablesExist($db);
        $now = $nowTs ?? time();

        $keysToCheck = [];
        if (!empty($userId)) {
            $keysToCheck[] = 'user:' . $userId;
        }
        if (!empty($actorKey)) {
            $keysToCheck[] = $actorKey;
        }
        if (empty($keysToCheck)) {
            $keysToCheck[] = self::buildActorKey(null, null);
        }
        $keysToCheck = array_values(array_unique($keysToCheck));

        foreach ($keysToCheck as $key) {
            $sanction = self::findSanctionByActor($db, $key);
            if (!$sanction) {
                continue;
            }

            $status = $sanction['sanction_status'] ?? self::STATUS_ACTIVE;

            // Level 4: Permanent Ban blocks everything
            if ($status === self::STATUS_BANNED || (int)$sanction['warning_level'] >= 4) {
                return [
                    'allowed' => false,
                    'status_code' => 403,
                    'warning_level' => 4,
                    'sanction_status' => self::STATUS_BANNED,
                    'message' => 'Akses diblokir permanen (Peringatan Level 4) akibat pelanggaran berulang terhadap kebijakan platform.',
                ];
            }

            // Level 3: Temporary Suspension blocks everything until suspended_until
            if ($status === self::STATUS_SUSPENDED) {
                $untilTs = !empty($sanction['suspended_until']) ? strtotime($sanction['suspended_until']) : 0;
                if ($untilTs > $now) {
                    $untilIso = gmdate('Y-m-d\TH:i:s\Z', $untilTs);
                    return [
                        'allowed' => false,
                        'status_code' => 403,
                        'warning_level' => 3,
                        'sanction_status' => self::STATUS_SUSPENDED,
                        'suspended_until' => $untilIso,
                        'message' => "Akun atau akses Anda sedang ditangguhkan sementara (Peringatan Level 3) hingga {$untilIso}.",
                    ];
                }
                // Expired suspension -> auto-lift to warned
                self::liftTemporarySanction($db, $key, $sanction['user_id'] ?? $userId);
            }

            // Level 2: Feature Restriction blocks submissions & interaction creation until restricted_until
            if ($status === self::STATUS_RESTRICTED && in_array($scope, ['submit', 'create_interaction'], true)) {
                $untilTs = !empty($sanction['restricted_until']) ? strtotime($sanction['restricted_until']) : 0;
                if ($untilTs > $now) {
                    $untilIso = gmdate('Y-m-d\TH:i:s\Z', $untilTs);
                    return [
                        'allowed' => false,
                        'status_code' => 403,
                        'warning_level' => 2,
                        'sanction_status' => self::STATUS_RESTRICTED,
                        'restricted_until' => $untilIso,
                        'message' => "Fitur pengisian/pembuatan link dibatasi sementara (Peringatan Level 2) hingga {$untilIso} akibat pelanggaran kebijakan.",
                    ];
                }
                // Expired cooldown -> auto-lift to warned
                self::liftTemporarySanction($db, $key, $sanction['user_id'] ?? $userId);
            }
        }

        // Also verify users.account_status directly in case updated directly in DB
        if (!empty($userId)) {
            $stmtU = $db->prepare("SELECT account_status, warning_level, suspended_until FROM users WHERE id = :id");
            $stmtU->execute([':id' => $userId]);
            $u = $stmtU->fetch(PDO::FETCH_ASSOC);
            if ($u) {
                if ($u['account_status'] === self::STATUS_BANNED) {
                    return [
                        'allowed' => false,
                        'status_code' => 403,
                        'warning_level' => 4,
                        'sanction_status' => self::STATUS_BANNED,
                        'message' => 'Akun Anda diblokir permanen (Peringatan Level 4) akibat pelanggaran kebijakan platform.',
                    ];
                }
                if ($u['account_status'] === self::STATUS_SUSPENDED && !empty($u['suspended_until']) && strtotime($u['suspended_until']) > $now) {
                    $untilIso = gmdate('Y-m-d\TH:i:s\Z', strtotime($u['suspended_until']));
                    return [
                        'allowed' => false,
                        'status_code' => 403,
                        'warning_level' => 3,
                        'sanction_status' => self::STATUS_SUSPENDED,
                        'suspended_until' => $untilIso,
                        'message' => "Akun Anda sedang ditangguhkan sementara hingga {$untilIso}.",
                    ];
                }
            }
        }

        return null;
    }

    private static function liftTemporarySanction(PDO $db, string $actorKey, ?string $userId): void {
        $db->prepare("
            UPDATE user_sanctions
            SET sanction_status = 'warned', restricted_until = NULL, suspended_until = NULL
            WHERE actor_key = :actor AND sanction_status IN ('restricted', 'suspended')
        ")->execute([':actor' => $actorKey]);

        if (!empty($userId)) {
            $db->prepare("
                UPDATE users
                SET account_status = 'warned', suspended_until = NULL
                WHERE id = :uid AND account_status IN ('restricted', 'suspended')
            ")->execute([':uid' => $userId]);
        }
    }

    public static function findViolationById(PDO $db, string $id): ?array {
        self::ensureTablesExist($db);
        $stmt = $db->prepare("SELECT * FROM user_violations WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ? self::formatViolation($row) : null;
    }

    public static function findSanctionByActor(PDO $db, string $actorKey): ?array {
        self::ensureTablesExist($db);
        $stmt = $db->prepare("SELECT * FROM user_sanctions WHERE actor_key = :actor");
        $stmt->execute([':actor' => $actorKey]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public static function formatViolation(array $row): array {
        return [
            'id' => $row['id'],
            'user_id' => $row['user_id'] ?? null,
            'actor_key' => $row['actor_key'],
            'violation_type' => $row['violation_type'],
            'severity' => $row['severity'],
            'points' => (int)$row['points'],
            'warning_level_at_event' => (int)$row['warning_level_at_event'],
            'consequence_applied' => $row['consequence_applied'],
            'endpoint' => $row['endpoint'] ?? null,
            'description' => $row['description'],
            'issued_by' => $row['issued_by'] ?? null,
            'is_resolved' => (bool)($row['is_resolved'] ?? 0),
            'resolved_note' => $row['resolved_note'] ?? null,
            'resolved_at' => !empty($row['resolved_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['resolved_at'])) : null,
            'expires_at' => !empty($row['expires_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['expires_at'])) : null,
            'created_at' => !empty($row['created_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['created_at'])) : null,
        ];
    }

    /**
     * Retrieve full warning summary + violation history for a user
     */
    public static function getUserSummary(PDO $db, string $userId): array {
        self::ensureTablesExist($db);
        $actorKey = 'user:' . $userId;
        $sanction = self::findSanctionByActor($db, $actorKey);

        $stmt = $db->prepare("
            SELECT * FROM user_violations
            WHERE user_id = :uid OR actor_key = :actor
            ORDER BY created_at DESC
            LIMIT 100
        ");
        $stmt->execute([':uid' => $userId, ':actor' => $actorKey]);
        $history = array_map([self::class, 'formatViolation'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);

        $points = (int)($sanction['total_points'] ?? 0);
        $tier = self::computeLevelAndConsequence($points);

        return [
            'user_id' => $userId,
            'total_points' => $points,
            'warning_level' => (int)($sanction['warning_level'] ?? $tier['level']),
            'sanction_status' => $sanction['sanction_status'] ?? $tier['status'],
            'label' => $tier['label'],
            'restricted_until' => !empty($sanction['restricted_until']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($sanction['restricted_until'])) : null,
            'suspended_until' => !empty($sanction['suspended_until']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($sanction['suspended_until'])) : null,
            'last_violation_at' => !empty($sanction['last_violation_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($sanction['last_violation_at'])) : null,
            'violations' => $history,
        ];
    }

    /**
     * List violations & sanctions for Administrator monitoring
     */
    public static function listViolations(PDO $db, array $filters = [], int $skip = 0, int $limit = 100): array {
        self::ensureTablesExist($db);
        $sql = "SELECT * FROM user_violations WHERE 1=1";
        $params = [];

        if (!empty($filters['user_id'])) {
            $sql .= " AND user_id = :uid";
            $params[':uid'] = $filters['user_id'];
        }
        if (!empty($filters['violation_type'])) {
            $sql .= " AND violation_type = :vtype";
            $params[':vtype'] = $filters['violation_type'];
        }
        if (isset($filters['is_resolved']) && $filters['is_resolved'] !== '') {
            $sql .= " AND is_resolved = :res";
            $params[':res'] = (int)(bool)$filters['is_resolved'];
        }

        $sql .= " ORDER BY created_at DESC LIMIT :limit OFFSET :skip";
        $stmt = $db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':skip', $skip, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([self::class, 'formatViolation'], $stmt->fetchAll(PDO::FETCH_ASSOC) ?: []);
    }
}
