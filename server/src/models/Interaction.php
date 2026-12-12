<?php
/**
 * Interaction Model
 * Mengelola formulir interaksi serta durasi voting (waktu mulai & berakhir)
 * menggunakan validasi waktu otoritatif server (anti-manipulasi frontend).
 */

declare(strict_types=1);

require_once __DIR__ . '/../utils/Slug.php';
require_once __DIR__ . '/../config/config.php';

class Interaction {
    /**
     * Ensure duration columns (start_at, end_at) exist on interactions table
     */
    public static function ensureTablesExist(PDO $db): void {
        $driver = $db->getAttribute(PDO::ATTR_DRIVER_NAME);

        if ($driver === 'sqlite') {
            $cols = $db->query("PRAGMA table_info(interactions)")->fetchAll(PDO::FETCH_COLUMN, 1);
            foreach (['start_at' => 'DATETIME NULL', 'end_at' => 'DATETIME NULL'] as $col => $def) {
                if (!in_array($col, $cols, true)) {
                    try {
                        $db->exec("ALTER TABLE interactions ADD COLUMN {$col} {$def}");
                    } catch (Throwable $e) {}
                }
            }
        } else {
            foreach ([
                'start_at' => "DATETIME NULL AFTER `start`",
                'end_at' => "DATETIME NULL AFTER `end`",
            ] as $col => $def) {
                try {
                    $check = $db->query("SHOW COLUMNS FROM `interactions` LIKE '{$col}'")->fetch();
                    if (!$check) {
                        $db->exec("ALTER TABLE `interactions` ADD COLUMN `{$col}` {$def}");
                    }
                } catch (Throwable $e) {}
            }
        }
    }

    /**
     * Convert a date/datetime string into UTC DateTimeImmutable.
     * Date-only inputs ('YYYY-MM-DD') become 00:00:00 (for start) or 23:59:59 (for end).
     */
    public static function parseScheduleTimestamp(mixed $value, bool $isEnd = false): ?DateTimeImmutable {
        if ($value === null) {
            return null;
        }
        $raw = trim((string)$value);
        if ($raw === '') {
            return null;
        }

        $utc = new DateTimeZone('UTC');

        // Date-only format (YYYY-MM-DD)
        if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $raw)) {
            $suffix = $isEnd ? ' 23:59:59' : ' 00:00:00';
            $dt = DateTimeImmutable::createFromFormat('Y-m-d H:i:s', $raw . $suffix, $utc);
            return $dt ?: null;
        }

        try {
            $dt = new DateTimeImmutable($raw, $utc);
            return $dt->setTimezone($utc);
        } catch (Throwable $e) {
            return null;
        }
    }

    /**
     * Validate and normalize start/end schedule inputs on create/update
     */
    public static function parseAndValidateSchedule(array $data, ?array $existingRow = null): array {
        $hasStartInput = array_key_exists('start_at', $data) || array_key_exists('start', $data);
        $hasEndInput = array_key_exists('end_at', $data) || array_key_exists('end', $data);

        $rawStart = $hasStartInput
            ? ($data['start_at'] ?? $data['start'] ?? null)
            : ($existingRow['start_at'] ?? $existingRow['start'] ?? null);
        $rawEnd = $hasEndInput
            ? ($data['end_at'] ?? $data['end'] ?? null)
            : ($existingRow['end_at'] ?? $existingRow['end'] ?? null);

        $startDt = null;
        if ($rawStart !== null && trim((string)$rawStart) !== '') {
            $startDt = self::parseScheduleTimestamp($rawStart, false);
            if ($startDt === null) {
                throw new InvalidArgumentException("Format waktu mulai ('start' / 'start_at') tidak valid.");
            }
        }

        $endDt = null;
        if ($rawEnd !== null && trim((string)$rawEnd) !== '') {
            $endDt = self::parseScheduleTimestamp($rawEnd, true);
            if ($endDt === null) {
                throw new InvalidArgumentException("Format waktu berakhir ('end' / 'end_at') tidak valid.");
            }
        }

        if ($startDt !== null && $endDt !== null && $endDt <= $startDt) {
            throw new InvalidArgumentException("Waktu berakhir voting harus lebih besar dari waktu mulai voting.");
        }

        return [
            'start' => $startDt ? $startDt->format('Y-m-d') : null,
            'end' => $endDt ? $endDt->format('Y-m-d') : null,
            'start_at' => $startDt ? $startDt->format('Y-m-d H:i:s') : null,
            'end_at' => $endDt ? $endDt->format('Y-m-d H:i:s') : null,
        ];
    }

    /**
     * Compute authoritative voting period status using ONLY server UTC clock.
     */
    public static function getPeriodStatus(array $row, ?int $serverNow = null): array {
        $now = $serverNow ?? time();

        $startDt = self::parseScheduleTimestamp($row['start_at'] ?? $row['start'] ?? null, false);
        $endDt = self::parseScheduleTimestamp($row['end_at'] ?? $row['end'] ?? null, true);

        $startTs = $startDt ? $startDt->getTimestamp() : null;
        $endTs = $endDt ? $endDt->getTimestamp() : null;

        $startIso = $startDt ? $startDt->format('Y-m-d\TH:i:s\Z') : null;
        $endIso = $endDt ? $endDt->format('Y-m-d\TH:i:s\Z') : null;
        $serverIso = gmdate('Y-m-d\TH:i:s\Z', $now);

        if (empty($row['active'])) {
            return [
                'status' => 'disabled',
                'is_open' => false,
                'is_closed' => true,
                'start_at' => $startIso,
                'end_at' => $endIso,
                'server_time' => $serverIso,
                'server_timestamp' => $now,
                'remaining_seconds' => 0,
                'starts_in_seconds' => 0,
                'message' => 'Interaksi atau voting ini sedang dinonaktifkan oleh penyelenggara.',
            ];
        }

        if ($startTs !== null && $now < $startTs) {
            return [
                'status' => 'scheduled',
                'is_open' => false,
                'is_closed' => true,
                'start_at' => $startIso,
                'end_at' => $endIso,
                'server_time' => $serverIso,
                'server_timestamp' => $now,
                'remaining_seconds' => $endTs !== null ? max(0, $endTs - $startTs) : null,
                'starts_in_seconds' => max(0, $startTs - $now),
                'message' => "Periode voting belum dimulai. Voting akan dibuka pada {$startIso} (waktu server).",
            ];
        }

        if ($endTs !== null && $now > $endTs) {
            return [
                'status' => 'ended',
                'is_open' => false,
                'is_closed' => true,
                'start_at' => $startIso,
                'end_at' => $endIso,
                'server_time' => $serverIso,
                'server_timestamp' => $now,
                'remaining_seconds' => 0,
                'starts_in_seconds' => 0,
                'message' => "Periode voting telah berakhir pada {$endIso} (waktu server). Pengiriman suara ditolak.",
            ];
        }

        return [
            'status' => 'active',
            'is_open' => true,
            'is_closed' => false,
            'start_at' => $startIso,
            'end_at' => $endIso,
            'server_time' => $serverIso,
            'server_timestamp' => $now,
            'remaining_seconds' => $endTs !== null ? max(0, $endTs - $now) : null,
            'starts_in_seconds' => 0,
            'message' => null,
        ];
    }

    /**
     * Issue an HMAC-signed window token from the server to prevent frontend clock tampering
     */
    public static function issueWindowToken(array $row, ?int $serverNow = null): string {
        $now = $serverNow ?? time();
        $config = require __DIR__ . '/../config/config.php';
        $secret = $config['jwt']['secret'] ?? 'forafa_secret';

        $payload = [
            'slug' => $row['slug'],
            'iid' => $row['id'],
            'issued_at' => $now,
        ];
        $payloadB64 = rtrim(strtr(base64_encode(json_encode($payload)), '+/', '-_'), '=');
        $sig = hash_hmac('sha256', $payloadB64, $secret);
        return $payloadB64 . '.' . $sig;
    }

    /**
     * Verify HMAC-signed server window token
     */
    public static function verifyWindowToken(string $token, string $expectedSlug): ?array {
        $parts = explode('.', trim($token));
        if (count($parts) !== 2) {
            return null;
        }
        [$payloadB64, $sig] = $parts;

        $config = require __DIR__ . '/../config/config.php';
        $secret = $config['jwt']['secret'] ?? 'forafa_secret';
        $expectedSig = hash_hmac('sha256', $payloadB64, $secret);

        if (!hash_equals($expectedSig, $sig)) {
            return null;
        }

        $rem = strlen($payloadB64) % 4;
        if ($rem) {
            $payloadB64 .= str_repeat('=', 4 - $rem);
        }
        $decoded = json_decode(base64_decode(strtr($payloadB64, '-_', '+/')), true);
        if (!is_array($decoded) || ($decoded['slug'] ?? '') !== $expectedSlug) {
            return null;
        }

        return $decoded;
    }

    /**
     * Detect explicit client-side time tampering attempts in request payload.
     * Note: Server ALWAYS enforces its own UTC clock regardless of client values;
     * if the frontend sends tampered timestamps (e.g. backdated/future clock > tolerance),
     * reject explicitly to deter manipulation.
     */
    public static function detectClientTimeManipulation(array $input, string $slug, ?int $serverNow = null): ?string {
        $now = $serverNow ?? time();

        // 1. Validate signed form_token if provided
        if (!empty($input['form_token'])) {
            $verified = self::verifyWindowToken((string)$input['form_token'], $slug);
            if ($verified === null) {
                return "Terdeteksi manipulasi token waktu formulir dari frontend.";
            }
            $issuedAt = (int)($verified['issued_at'] ?? 0);
            if ($issuedAt > ($now + 5)) {
                return "Terdeteksi manipulasi waktu formulir (waktu terbit tidak valid terhadap waktu server).";
            }
        }

        // 2. Reject spoofed client clock fields if they deviate sharply from server UTC time (> 5 minutes)
        foreach (['client_time', 'client_timestamp', 'submitted_at', 'vote_time'] as $field) {
            if (!isset($input[$field]) || $input[$field] === '' || $input[$field] === null) {
                continue;
            }
            $raw = $input[$field];
            $clientTs = is_numeric($raw) ? (int)$raw : strtotime((string)$raw);
            if ($clientTs === false) {
                return "Format waktu client ('{$field}') tidak valid.";
            }
            if (abs($clientTs - $now) > 300) {
                return "Terdeteksi manipulasi atau selisih waktu client melebihi toleransi. Validasi durasi voting mutlak menggunakan waktu server.";
            }
        }

        return null;
    }

    /**
     * Format interaction row for internal / auth API response
     */
    public static function format(array $row): array {
        $options = $row['options'] ?? '[]';
        if (is_string($options)) {
            $options = json_decode($options, true) ?: [];
        }

        $period = self::getPeriodStatus($row);

        return [
            'id' => $row['id'],
            'owner_id' => $row['owner_id'],
            'kind' => $row['kind'],
            'title' => $row['title'],
            'description' => $row['description'] ?? '',
            'slug' => $row['slug'],
            'active' => (bool)$row['active'],
            'start' => $row['start'] ?? null,
            'end' => $row['end'] ?? null,
            'start_at' => $period['start_at'],
            'end_at' => $period['end_at'],
            'period_status' => $period['status'],
            'is_closed' => $period['is_closed'],
            'remaining_seconds' => $period['remaining_seconds'],
            'server_time' => $period['server_time'],
            'options' => is_array($options) ? array_values($options) : [],
            'recommendation_enabled' => (bool)($row['recommendation_enabled'] ?? 0),
            'created_at' => !empty($row['created_at'])
                ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['created_at']))
                : null,
        ];
    }

    /**
     * Format interaction row for public visitor portal
     */
    public static function formatPublic(array $row): array {
        $options = $row['options'] ?? '[]';
        if (is_string($options)) {
            $options = json_decode($options, true) ?: [];
        }

        $period = self::getPeriodStatus($row);

        return [
            'id' => $row['id'],
            'kind' => $row['kind'],
            'title' => $row['title'],
            'description' => $row['description'] ?? '',
            'slug' => $row['slug'],
            'active' => (bool)$row['active'],
            'start' => $row['start'] ?? null,
            'end' => $row['end'] ?? null,
            'start_at' => $period['start_at'],
            'end_at' => $period['end_at'],
            'period_status' => $period['status'],
            'is_closed' => $period['is_closed'],
            'remaining_seconds' => $period['remaining_seconds'],
            'starts_in_seconds' => $period['starts_in_seconds'],
            'server_time' => $period['server_time'],
            'form_token' => self::issueWindowToken($row),
            'options' => is_array($options) ? array_values($options) : [],
            'recommendation_enabled' => (bool)($row['recommendation_enabled'] ?? 0),
        ];
    }

    /**
     * Determine if an interaction is closed based on server UTC time & schedule
     */
    public static function isClosed(array $row, ?int $serverNow = null): bool {
        return self::getPeriodStatus($row, $serverNow)['is_closed'];
    }

    public static function findById(PDO $db, string $id): ?array {
        self::ensureTablesExist($db);
        $stmt = $db->prepare("SELECT * FROM interactions WHERE id = :id");
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function findBySlug(PDO $db, string $slug): ?array {
        self::ensureTablesExist($db);
        $stmt = $db->prepare("SELECT * FROM interactions WHERE slug = :slug");
        $stmt->execute([':slug' => $slug]);
        $row = $stmt->fetch();
        return $row ?: null;
    }

    public static function getByOwner(PDO $db, string $ownerId, ?string $kind = null, int $skip = 0, int $limit = 100): array {
        self::ensureTablesExist($db);
        $sql = "SELECT * FROM interactions WHERE owner_id = :owner_id";
        $params = [':owner_id' => $ownerId];

        if ($kind !== null) {
            $sql .= " AND kind = :kind";
            $params[':kind'] = $kind;
        }

        $sql .= " ORDER BY created_at DESC LIMIT :limit OFFSET :skip";
        $stmt = $db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':skip', $skip, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([self::class, 'format'], $stmt->fetchAll());
    }

    public static function getAll(PDO $db, ?string $kind = null, int $skip = 0, int $limit = 100): array {
        self::ensureTablesExist($db);
        $sql = "SELECT * FROM interactions";
        $params = [];

        if ($kind !== null) {
            $sql .= " WHERE kind = :kind";
            $params[':kind'] = $kind;
        }

        $sql .= " ORDER BY created_at DESC LIMIT :limit OFFSET :skip";
        $stmt = $db->prepare($sql);
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $limit, PDO::PARAM_INT);
        $stmt->bindValue(':skip', $skip, PDO::PARAM_INT);
        $stmt->execute();

        return array_map([self::class, 'format'], $stmt->fetchAll());
    }

    /**
     * Merge be/server: kolom recommendation_enabled wajib ada sebelum
     * create()/update() menyentuhnya. DB baru sudah memilikinya via
     * database.sql; helper ini menambalnya pada DB lama tanpa setup ulang.
     */
    private static function ensureRecommendationColumn(PDO $db): void {
        try {
            $has = $db->query("SHOW COLUMNS FROM `interactions` LIKE 'recommendation_enabled'")->fetch();
            if (!$has) {
                $db->exec("ALTER TABLE `interactions` ADD COLUMN `recommendation_enabled` TINYINT(1) NOT NULL DEFAULT 0 AFTER `options`");
            }
        } catch (Throwable $e) {
            // Biarkan INSERT/UPDATE yang memutuskan; setup.php adalah jalan utama.
        }
    }

    public static function create(PDO $db, array $data, string $ownerId, ?string $customId = null): array {
        self::ensureRecommendationColumn($db);
        $id = $customId ?? ('i_' . bin2hex(random_bytes(4)));
        $baseSlug = !empty($data['slug']) ? Slug::create($data['slug']) : Slug::create($data['title']);
        $finalSlug = Slug::makeUnique($db, $baseSlug);

        $options = $data['options'] ?? [];
        $optionsJson = is_string($options) ? $options : json_encode(array_values((array)$options), JSON_UNESCAPED_UNICODE);
        $now = gmdate('Y-m-d H:i:s');
        $active = isset($data['active']) ? (int)(bool)$data['active'] : 1;

        // FIX: $schedule sebelumnya tidak pernah dibuat di create(),
        // sehingga start/end/start_at/end_at selalu null dan durasi
        // voting hilang saat interaksi dibuat. Pakai validator yang
        // sama dengan update().
        $schedule = self::parseAndValidateSchedule($data);

        $stmt = $db->prepare("
            INSERT INTO interactions (id, owner_id, kind, title, description, slug, active, start, end, start_at, end_at, options, recommendation_enabled, created_at)
            VALUES (:id, :owner_id, :kind, :title, :description, :slug, :active, :start, :end, :start_at, :end_at, :options, :recommendation_enabled, :created_at)
        ");
        $stmt->execute([
            ':id' => $id,
            ':owner_id' => $ownerId,
            ':kind' => $data['kind'],
            ':title' => $data['title'],
            ':description' => $data['description'] ?? '',
            ':slug' => $finalSlug,
            ':active' => $active,
            ':start' => $schedule['start'],
            ':end' => $schedule['end'],
            ':start_at' => $schedule['start_at'],
            ':end_at' => $schedule['end_at'],
            ':options' => $optionsJson,
            ':recommendation_enabled' => !empty($data['recommendation_enabled']) ? 1 : 0,
            ':created_at' => $now,
        ]);

        return self::format([
            'id' => $id,
            'owner_id' => $ownerId,
            'kind' => $data['kind'],
            'title' => $data['title'],
            'description' => $data['description'] ?? '',
            'slug' => $finalSlug,
            'active' => $active,
            'start' => $schedule['start'],
            'end' => $schedule['end'],
            'start_at' => $schedule['start_at'],
            'end_at' => $schedule['end_at'],
            'options' => $optionsJson,
            'recommendation_enabled' => !empty($data['recommendation_enabled']) ? 1 : 0,
            'created_at' => $now,
        ]);
    }

    public static function update(PDO $db, string $id, array $data): array {
        self::ensureTablesExist($db);
        $existing = self::findById($db, $id);
        if (!$existing) {
            throw new InvalidArgumentException("Interaksi tidak ditemukan.");
        }

        $fields = [];
        $params = [':id' => $id];

        if (array_key_exists('title', $data)) {
            $fields[] = "title = :title";
            $params[':title'] = $data['title'];
        }
        if (array_key_exists('description', $data)) {
            $fields[] = "description = :description";
            $params[':description'] = $data['description'];
        }
        if (array_key_exists('active', $data)) {
            $fields[] = "active = :active";
            $params[':active'] = (int)(bool)$data['active'];
        }
        if (array_key_exists('start', $data) || array_key_exists('end', $data)
            || array_key_exists('start_at', $data) || array_key_exists('end_at', $data)
        ) {
            $schedule = self::parseAndValidateSchedule($data, $existing);
            $fields[] = "start = :start";
            $params[':start'] = $schedule['start'];
            $fields[] = "end = :end";
            $params[':end'] = $schedule['end'];
            $fields[] = "start_at = :start_at";
            $params[':start_at'] = $schedule['start_at'];
            $fields[] = "end_at = :end_at";
            $params[':end_at'] = $schedule['end_at'];
        }
        if (array_key_exists('options', $data)) {
            $fields[] = "options = :options";
            $opts = $data['options'];
            $params[':options'] = is_string($opts) ? $opts : json_encode(array_values((array)$opts), JSON_UNESCAPED_UNICODE);
        }
        if (array_key_exists('recommendation_enabled', $data)) {
            self::ensureRecommendationColumn($db);
            $fields[] = "recommendation_enabled = :recommendation_enabled";
            $params[':recommendation_enabled'] = !empty($data['recommendation_enabled']) ? 1 : 0;
        }

        if (!empty($fields)) {
            $sql = "UPDATE interactions SET " . implode(', ', $fields) . " WHERE id = :id";
            $stmt = $db->prepare($sql);
            $stmt->execute($params);
        }

        $row = self::findById($db, $id);
        return self::format($row);
    }

    public static function delete(PDO $db, string $id): void {
        $stmt = $db->prepare("DELETE FROM interactions WHERE id = :id");
        $stmt->execute([':id' => $id]);
    }
}
