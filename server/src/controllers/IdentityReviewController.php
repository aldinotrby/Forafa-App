<?php
/**
 * Identity Review Controller
 * Menyediakan pemeriksaan manual (manual review) untuk kasus identitas kembar / data sama
 * yang tidak dapat dipastikan secara otomatis oleh sistem.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Interaction.php';
require_once __DIR__ . '/../models/IdentityReview.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../config/database.php';

class IdentityReviewController {
    /**
     * GET /identity-reviews & GET /interactions/{id}/identity-reviews
     * Daftar kasus pemeriksaan manual identitas untuk pembuat link atau Administrator
     */
    public static function list(?string $interactionIdParam = null): void {
        $currentUser = AuthMiddleware::authenticate();

        $interactionId = $interactionIdParam ?? (!empty($_GET['interaction_id']) ? trim((string)$_GET['interaction_id']) : null);
        $status = !empty($_GET['status']) ? trim((string)$_GET['status']) : null;
        $skip = max(0, (int)($_GET['skip'] ?? 0));
        $limit = max(1, min(500, (int)($_GET['limit'] ?? 100)));

        $db = Database::getConnection();
        $interactionMap = [];

        if ($interactionId !== null) {
            $interaction = Interaction::findById($db, $interactionId);
            if (!$interaction) {
                ApiResponse::error("Interaksi tidak ditemukan.", 404);
            }

            if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
                ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
            }

            $interactionMap[$interaction['id']] = $interaction;
        } else {
            if ($currentUser['role'] === 'Administrator') {
                $all = Interaction::getAll($db, null, 0, 5000);
            } else {
                $all = Interaction::getByOwner($db, $currentUser['id'], null, 0, 5000);
            }

            foreach ($all as $item) {
                $interactionMap[$item['id']] = $item;
            }
        }

        $cases = IdentityReview::listByInteractions($db, $interactionMap, $currentUser, $status, $skip, $limit);
        ApiResponse::json($cases, 200);
    }

    /**
     * GET /identity-reviews/{id}
     * Detail kasus pemeriksaan manual identitas
     */
    public static function getDetail(string $caseId): void {
        $currentUser = AuthMiddleware::authenticate();
        $db = Database::getConnection();

        $case = IdentityReview::findById($db, $caseId);
        if (!$case) {
            ApiResponse::error("Kasus pemeriksaan identitas tidak ditemukan.", 404);
        }

        $interaction = Interaction::findById($db, $case['interaction_id']);
        if (!$interaction) {
            ApiResponse::error("Interaksi terkait tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        ApiResponse::json(IdentityReview::formatCase($db, $case, $currentUser, $interaction), 200);
    }

    /**
     * PATCH /identity-reviews/{id}/resolve & POST /identity-reviews/{id}/resolve
     * Menentukan hasil pemeriksaan manual:
     * - 'approve_distinct': Kedua entri benar-benar orang berbeda / kembar -> disahkan.
     * - 'reject_duplicate': Terbukti orang yang sama mengisi ganda -> ditolak & dikecualikan dari rekap.
     */
    public static function resolve(string $caseId): void {
        $currentUser = AuthMiddleware::authenticate();
        $db = Database::getConnection();

        $case = IdentityReview::findById($db, $caseId);
        if (!$case) {
            ApiResponse::error("Kasus pemeriksaan identitas tidak ditemukan.", 404);
        }

        $interaction = Interaction::findById($db, $case['interaction_id']);
        if (!$interaction) {
            ApiResponse::error("Interaksi terkait tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $decision = trim((string)($input['decision'] ?? $input['action'] ?? ''));
        $note = isset($input['review_note']) ? trim((string)$input['review_note']) : (isset($input['note']) ? trim((string)$input['note']) : null);

        if (empty($decision)) {
            ApiResponse::error("Keputusan pemeriksaan manual ('decision') wajib diisi: 'approve_distinct' atau 'reject_duplicate'.", 422);
        }

        try {
            $updated = IdentityReview::resolve($db, $caseId, $decision, $currentUser['id'], $note);
            ApiResponse::json([
                'message' => $decision === 'approve_distinct'
                    ? 'Pemeriksaan manual selesai: identitas dikonfirmasi sebagai individu berbeda (sah).'
                    : 'Pemeriksaan manual selesai: respons ditandai sebagai duplikat dan ditolak dari rekap.',
                'case' => IdentityReview::formatCase($db, $updated, $currentUser, $interaction),
            ], 200);
        } catch (InvalidArgumentException $e) {
            ApiResponse::error($e->getMessage(), 422);
        }
    }
}
