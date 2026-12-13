<?php
/**
 * Warning Controller
 * Mengelola riwayat pelanggaran, perhitungan tingkat peringatan, dan penerapan/pemulihan sanksi.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/User.php';
require_once __DIR__ . '/../models/WarningSystem.php';
require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../middlewares/InputPolicyMiddleware.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../config/database.php';

class WarningController {
    /**
     * GET /warnings/me
     * Menampilkan status peringatan, akumulasi poin, dan riwayat pelanggaran akun sendiri
     */
    public static function myWarnings(): void {
        $currentUser = AuthMiddleware::authenticate();
        $db = Database::getConnection();

        $summary = WarningSystem::getUserSummary($db, $currentUser['id']);
        ApiResponse::json($summary, 200);
    }

    /**
     * GET /warnings (Admin Only)
     * Daftar riwayat pelanggaran dan sanksi di seluruh platform
     */
    public static function list(): void {
        AuthMiddleware::requireAdmin();

        $filters = [
            'user_id' => !empty($_GET['user_id']) ? trim((string)$_GET['user_id']) : null,
            'violation_type' => !empty($_GET['violation_type']) ? trim((string)$_GET['violation_type']) : null,
            'is_resolved' => isset($_GET['is_resolved']) ? $_GET['is_resolved'] : null,
        ];
        $skip = max(0, (int)($_GET['skip'] ?? 0));
        $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));

        $db = Database::getConnection();
        $violations = WarningSystem::listViolations($db, $filters, $skip, $limit);

        ApiResponse::json($violations, 200);
    }

    /**
     * GET /warnings/users/{id}
     * Detail riwayat peringatan pengguna tertentu (Admin atau pemilik akun)
     */
    public static function userSummary(string $userId): void {
        $currentUser = AuthMiddleware::authenticate();
        if ($currentUser['role'] !== 'Administrator' && $currentUser['id'] !== $userId) {
            ApiResponse::error("Akses ditolak. Anda tidak dapat melihat riwayat peringatan pengguna lain.", 403);
        }

        $db = Database::getConnection();
        $target = User::findById($db, $userId);
        if (!$target) {
            ApiResponse::error("Pengguna tidak ditemukan.", 404);
        }

        ApiResponse::json(WarningSystem::getUserSummary($db, $userId), 200);
    }

    /**
     * POST /warnings (Admin Only)
     * Mencatat pelanggaran secara manual dan menerapkan konsekuensi tingkat peringatan
     */
    public static function issue(): void {
        $adminUser = AuthMiddleware::requireAdmin();
        $db = Database::getConnection();

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        InputPolicyMiddleware::enforceNoAiUsage($db, $input, '/warnings');

        $targetUserId = !empty($input['user_id']) ? trim((string)$input['user_id']) : null;
        $actorKey = !empty($input['actor_key']) ? trim((string)$input['actor_key']) : null;
        $violationType = trim((string)($input['violation_type'] ?? 'manual_admin_report'));
        $severity = strtolower(trim((string)($input['severity'] ?? 'medium')));
        $description = trim((string)($input['description'] ?? ''));

        if ($targetUserId === null && $actorKey === null) {
            ApiResponse::error("Parameter 'user_id' atau 'actor_key' wajib diisi.", 422);
        }

        if ($targetUserId !== null && !User::findById($db, $targetUserId)) {
            ApiResponse::error("Pengguna target tidak ditemukan.", 404);
        }

        if (!in_array($severity, ['low', 'medium', 'high', 'critical'], true)) {
            ApiResponse::error("Nilai 'severity' harus salah satu dari: low, medium, high, atau critical.", 422);
        }

        if (strlen($description) < 5) {
            ApiResponse::error("Deskripsi pelanggaran minimal 5 karakter.", 422);
        }

        $result = WarningSystem::recordViolation($db, [
            'user_id' => $targetUserId,
            'actor_key' => $actorKey,
            'violation_type' => $violationType,
            'severity' => $severity,
            'points' => isset($input['points']) ? max(1, (int)$input['points']) : null,
            'endpoint' => '/warnings',
            'description' => $description,
            'issued_by' => $adminUser['id'],
        ]);

        ApiResponse::json($result, 201);
    }

    /**
     * PATCH /warnings/{id}/resolve & POST /warnings/{id}/resolve (Admin Only)
     * Menyelesaikan/mencabut catatan pelanggaran dan menghitung ulang tingkat peringatan
     */
    public static function resolve(string $violationId): void {
        $adminUser = AuthMiddleware::requireAdmin();
        $db = Database::getConnection();

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $note = isset($input['resolved_note']) ? trim((string)$input['resolved_note']) : (isset($input['note']) ? trim((string)$input['note']) : null);

        try {
            $result = WarningSystem::resolveViolation($db, $violationId, $adminUser['id'], $note);
            ApiResponse::json([
                'message' => 'Pelanggaran berhasil diselesaikan dan tingkat peringatan telah dihitung ulang.',
                'violation' => $result['violation'],
                'sanction_state' => $result['sanction_state'],
            ], 200);
        } catch (InvalidArgumentException $e) {
            ApiResponse::error($e->getMessage(), 404);
        }
    }
}
