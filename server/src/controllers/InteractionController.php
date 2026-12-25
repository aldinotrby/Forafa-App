<?php
/**
 * Interaction Controller (Voting, Feedback, Anonymous Messages)
 * Enforces creator access control and privacy policies.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Interaction.php';
require_once __DIR__ . '/../models/Response.php';
require_once __DIR__ . '/../models/WarningSystem.php';
require_once __DIR__ . '/../models/Recommendation.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../utils/Pagination.php';
require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../middlewares/InputPolicyMiddleware.php';
require_once __DIR__ . '/../config/database.php';

class InteractionController {
    /**
     * GET /interactions
     * Lists interactions owned by the user (or all if Administrator)
     */
    public static function list(): void {
        $currentUser = AuthMiddleware::authenticate();

        $kind = !empty($_GET['kind']) ? trim($_GET['kind']) : null;
        $ownerId = !empty($_GET['owner_id']) ? trim($_GET['owner_id']) : null;
        $search = !empty($_GET['search']) ? trim($_GET['search']) : (!empty($_GET['q']) ? trim($_GET['q']) : null);
        $active = null;
        if (isset($_GET['active'])) {
            $activeRaw = strtolower(trim((string)$_GET['active']));
            if (in_array($activeRaw, ['1', 'true'], true)) {
                $active = 1;
            } elseif (in_array($activeRaw, ['0', 'false'], true)) {
                $active = 0;
            }
        }
        // Mode baru: ?page=1&limit=10 -> {data, pagination{total,total_pages}}.
        // Tanpa page, mode lama ?skip=0&limit=10 -> array polos.
        $paging = Pagination::parse($_GET, 100, 500);

        $db = Database::getConnection();

        $where = " WHERE 1=1";
        $params = [];

        // Hak akses: Pembuat link hanya melihat miliknya sendiri, Admin dapat melihat semua/filter
        if ($currentUser['role'] === 'Administrator') {
            if ($ownerId !== null) {
                $where .= " AND owner_id = :owner_id";
                $params[':owner_id'] = $ownerId;
            }
        } else {
            $where .= " AND owner_id = :owner_id";
            $params[':owner_id'] = $currentUser['id'];
        }

        if ($kind !== null) {
            $where .= " AND kind = :kind";
            $params[':kind'] = $kind;
        }

        if ($active !== null) {
            $where .= " AND active = :active";
            $params[':active'] = $active;
        }

        if ($search !== null) {
            $where .= " AND (LOWER(title) LIKE :search_title ESCAPE '!' OR LOWER(description) LIKE :search_desc ESCAPE '!' OR LOWER(slug) LIKE :search_slug ESCAPE '!')";
            $pattern = Pagination::likePattern($search);
            $params[':search_title'] = $pattern;
            $params[':search_desc'] = $pattern;
            $params[':search_slug'] = $pattern;
        }

        // Total baris yang cocok dengan pencarian/filter, dihitung di server
        // supaya klien tahu total halaman tanpa menarik semua data.
        $countStmt = $db->prepare("SELECT COUNT(*) AS total FROM interactions" . $where);
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch()['total'] ?? 0);

        $stmt = $db->prepare(
            "SELECT * FROM interactions" . $where .
            " ORDER BY created_at DESC LIMIT :limit OFFSET :skip"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $paging['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':skip', $paging['skip'], PDO::PARAM_INT);
        $stmt->execute();

        $interactions = array_map([Interaction::class, 'format'], $stmt->fetchAll());
        Pagination::respond($interactions, $total, $paging);
    }

    /**
     * POST /interactions
     * Creates a new interaction. Automatically sets owner_id to current user.
     */
    public static function create(): void {
        $currentUser = AuthMiddleware::authenticate();

        $input = json_decode(file_get_contents('php://input'), true) ?: [];

        $kind = trim($input['kind'] ?? '');
        $title = trim($input['title'] ?? '');

        if (!in_array($kind, ['vote', 'feedback', 'anon'], true)) {
            ApiResponse::error("Tipe formulir harus salah satu dari: vote, feedback, atau anon.", 422);
        }

        if (empty($title)) {
            ApiResponse::error("Judul formulir interaksi wajib diisi.", 422);
        }

        $targetOwnerId = $currentUser['id'];
        if ($currentUser['role'] === 'Administrator' && !empty($input['owner_id'])) {
            $targetOwnerId = trim($input['owner_id']);
        }

        $db = Database::getConnection();
        $sanctionBlock = WarningSystem::checkActorAccess($db, $currentUser['id'], null, 'create_interaction');
        if ($sanctionBlock !== null) {
            ApiResponse::error($sanctionBlock['message'], (int)$sanctionBlock['status_code']);
        }
        InputPolicyMiddleware::enforceInteractionPayload($db, $input, false, '/interactions');
        Recommendation::ensureTablesExist($db);
        try {
            $created = Interaction::create($db, $input, $targetOwnerId);
        } catch (InvalidArgumentException $e) {
            // Jadwal tidak valid adalah kesalahan input (422), bukan 500.
            ApiResponse::error($e->getMessage(), 422);
        }

        ApiResponse::json($created, 201);
    }

    /**
     * GET /interactions/{id}
     * Detail interaction. Restricted to creator or Administrator.
     */
    public static function getDetail(string $id): void {
        $currentUser = AuthMiddleware::authenticate();

        $db = Database::getConnection();
        $row = Interaction::findById($db, $id);

        if (!$row) {
            ApiResponse::error("Interaksi tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $row['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        ApiResponse::json(Interaction::format($row), 200);
    }

    /**
     * PATCH /interactions/{id}
     * Update interaction. Restricted to creator or Administrator.
     */
    public static function update(string $id): void {
        $currentUser = AuthMiddleware::authenticate();

        $db = Database::getConnection();
        $row = Interaction::findById($db, $id);

        if (!$row) {
            ApiResponse::error("Interaksi tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $row['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        Recommendation::ensureTablesExist($db);
        try {
            $updated = Interaction::update($db, $id, $input);
        } catch (InvalidArgumentException $e) {
            ApiResponse::error($e->getMessage(), 422);
        }

        ApiResponse::json($updated, 200);
    }

    /**
     * DELETE /interactions/{id}
     * Delete interaction. Restricted to creator or Administrator.
     */
    public static function delete(string $id): void {
        $currentUser = AuthMiddleware::authenticate();

        $db = Database::getConnection();
        $row = Interaction::findById($db, $id);

        if (!$row) {
            ApiResponse::error("Interaksi tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $row['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        Interaction::delete($db, $id);

        ApiResponse::noContent();
    }

    /**
     * GET /interactions/{id}/responses
     * Responses for specific interaction. Restricted to creator or Administrator.
     * Enforces privacy:
     * - Admin cannot see identity of respondents who chose anonymous.
     * - Creator can only see identity if respondent chose to show name.
     */
    public static function getResponses(string $id): void {
        $currentUser = AuthMiddleware::authenticate();

        $db = Database::getConnection();
        $interaction = Interaction::findById($db, $id);

        if (!$interaction) {
            ApiResponse::error("Interaksi tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Hanya pembuat link atau Administrator yang dapat melihat tanggapan.", 403);
        }

        $paging = Pagination::parse($_GET, 200, 1000);

        ResponseModel::ensureTablesExist($db);
        $countStmt = $db->prepare("SELECT COUNT(*) AS total FROM responses WHERE interaction_id = :interaction_id");
        $countStmt->execute([':interaction_id' => $id]);
        $total = (int)($countStmt->fetch()['total'] ?? 0);

        $rawResponses = ResponseModel::getByInteraction($db, $id, $paging['skip'], $paging['limit']);

        // Terapkan filter privasi identitas
        $responses = array_map(function($r) use ($currentUser, $interaction) {
            return ResponseModel::formatWithPrivacy($r, $currentUser, $interaction);
        }, $rawResponses);

        Pagination::respond($responses, $total, $paging);
    }
}
