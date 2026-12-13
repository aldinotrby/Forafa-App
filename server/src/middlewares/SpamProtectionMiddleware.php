<?php
/**
 * Spam Protection Middleware
 * Detects automated bots, honeypot traps, unnatural submission bursts, and suspicious payloads.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';
require_once __DIR__ . '/../config/database.php';
require_once __DIR__ . '/../models/WarningSystem.php';
require_once __DIR__ . '/../utils/Response.php';

class SpamProtectionMiddleware {
    private static function recordWarning(string $type, string $severity, string $reason): void {
        try {
            $db = Database::getConnection();
            WarningSystem::recordViolation($db, [
                'violation_type' => $type,
                'severity' => $severity,
                'endpoint' => $_SERVER['REQUEST_URI'] ?? '/public/submit',
                'description' => $reason,
            ]);
        } catch (Throwable $e) {}
    }

    /**
     * Inspect request payload for bot honeypots and rapid automated submissions
     */
    public static function inspect(array $input): void {
        $config = require __DIR__ . '/../config/config.php';

        // 1. Honeypot Field Check (Bots automatically fill all input fields, while humans leave hidden fields blank)
        if (!empty($config['anti_spam']['honeypot_enabled'])) {
            $honeypotFields = ['_hp_check', 'website', 'fax_number'];
            foreach ($honeypotFields as $field) {
                if (!empty($input[$field])) {
                    self::recordWarning('spam_honeypot', 'high', "Honeypot field '{$field}' terisi (indikasi bot/spam).");
                    ApiResponse::error("Aktivitas mencurigakan terdeteksi (Bot/Spam detected).", 400);
                }
            }
        }

        // 2. Minimum Submission Time Check (Instant submissions under 1 second indicate automated script, future clock indicates tampering)
        if (!empty($input['form_rendered_at'])) {
            $renderedAt = (int)$input['form_rendered_at'];
            $minSeconds = (int)($config['anti_spam']['min_submit_seconds'] ?? 1);
            $now = time();
            $elapsed = $now - $renderedAt;

            if ($renderedAt > ($now + 5)) {
                self::recordWarning('time_manipulation', 'high', "Manipulasi waktu form_rendered_at masa depan.");
                ApiResponse::error("Terdeteksi manipulasi waktu pengisian formulir (waktu masa depan tidak valid terhadap waktu server).", 403);
            }

            if ($elapsed >= 0 && $elapsed < $minSeconds) {
                self::recordWarning('spam_bot_speed', 'medium', "Pengisian formulir di bawah batas waktu wajar.");
                ApiResponse::error("Pengisian formulir terlalu cepat (dicurigai otomatisasi bot). Silakan ulangi dengan wajar.", 400);
            }
        }

        // 3. Suspicious User-Agent Check
        $userAgent = strtolower($_SERVER['HTTP_USER_AGENT'] ?? '');
        $suspiciousPatterns = ['sqlmap', 'nikto', 'havij', 'masscan', 'acunetix'];
        foreach ($suspiciousPatterns as $pattern) {
            if (str_contains($userAgent, $pattern)) {
                self::recordWarning('scanner_ua', 'critical', "Terdeteksi scanner berbahaya pada User-Agent ({$pattern}).");
                ApiResponse::error("Permintaan ditolak karena terdeteksi aktivitas scanner mencurigakan.", 403);
            }
        }
    }
}

