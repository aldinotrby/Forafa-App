<?php
/**
 * Responses Management Controller
 * Enforces creator access control and strict identity privacy filtering.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Interaction.php';
require_once __DIR__ . '/../models/Response.php';
require_once __DIR__ . '/../models/Notification.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../utils/Pagination.php';
require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../middlewares/InputPolicyMiddleware.php';
require_once __DIR__ . '/../config/database.php';

class ResponseController {
    /**
     * GET /responses
     * Lists responses with privacy filtering applied.
     */
    public static function list(): void {
        $currentUser = AuthMiddleware::authenticate();

        $interactionId = !empty($_GET['interaction_id']) ? trim($_GET['interaction_id']) : null;
        $kind = !empty($_GET['kind']) ? trim($_GET['kind']) : null;
        $status = !empty($_GET['status']) ? trim($_GET['status']) : null;
        $identityStatus = !empty($_GET['identity_status']) ? trim($_GET['identity_status']) : null;
        $search = !empty($_GET['search']) ? trim($_GET['search']) : (!empty($_GET['q']) ? trim($_GET['q']) : null);
        // Mode baru: ?page=1&limit=10 -> {data, pagination{total,total_pages}}.
        // Tanpa page, mode lama ?skip=0&limit=500 -> array polos.
        $paging = Pagination::parse($_GET, 500, 1000);

        $db = Database::getConnection();
        ResponseModel::ensureTablesExist($db);

        $where = " WHERE 1=1";
        $params = [];

        if ($interactionId !== null) {
            $interaction = Interaction::findById($db, $interactionId);
            if (!$interaction) {
                ApiResponse::error("Interaksi tidak ditemukan.", 404);
            }

            // Hak akses pembuat link
            if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
                ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
            }

            $where .= " AND r.interaction_id = :interaction_id";
            $params[':interaction_id'] = $interactionId;
        } elseif ($currentUser['role'] !== 'Administrator') {
            // Pengguna biasa hanya melihat respons untuk interaksinya sendiri.
            // Dulu daftar id interaksi ditarik dulu (maks 5000) lalu IN (...);
            // sekarang cukup JOIN dan filter owner di SQL.
            $where .= " AND i.owner_id = :owner_id";
            $params[':owner_id'] = $currentUser['id'];
        }

        if ($kind !== null) {
            $where .= " AND i.kind = :kind";
            $params[':kind'] = $kind;
        }
        if ($status !== null) {
            $where .= " AND r.status = :status";
            $params[':status'] = $status;
        }
        if ($identityStatus !== null) {
            $where .= " AND COALESCE(r.identity_status, 'verified') = :identity_status";
            $params[':identity_status'] = $identityStatus;
        }
        if ($search !== null) {
            $where .= " AND (LOWER(r.message) LIKE :search_message ESCAPE '!' OR LOWER(ri.name) LIKE :search_name ESCAPE '!' OR LOWER(r.choice) LIKE :search_choice ESCAPE '!')";
            $pattern = Pagination::likePattern($search);
            $params[':search_message'] = $pattern;
            $params[':search_name'] = $pattern;
            $params[':search_choice'] = $pattern;
        }

        $from = "
            FROM responses r
            JOIN interactions i ON i.id = r.interaction_id
            LEFT JOIN response_identities ri ON ri.response_id = r.id
        ";

        // Total baris yang cocok dengan pencarian/filter, dihitung di server
        // supaya klien tahu total halaman tanpa menarik semua data.
        $countStmt = $db->prepare("SELECT COUNT(*) AS total" . $from . $where);
        foreach ($params as $k => $v) {
            $countStmt->bindValue($k, $v);
        }
        $countStmt->execute();
        $total = (int)($countStmt->fetch()['total'] ?? 0);

        $stmt = $db->prepare(
            "SELECT r.*, ri.name AS identity_name, ri.identity_provider, ri.verification_status,
                    COALESCE(r.is_anonymous, ri.is_anonymous, 0) AS is_anonymous,
                    i.owner_id AS interaction_owner_id"
            . $from . $where .
            " ORDER BY r.created_at DESC LIMIT :limit OFFSET :skip"
        );
        foreach ($params as $k => $v) {
            $stmt->bindValue($k, $v);
        }
        $stmt->bindValue(':limit', $paging['limit'], PDO::PARAM_INT);
        $stmt->bindValue(':skip', $paging['skip'], PDO::PARAM_INT);
        $stmt->execute();

        $responses = array_map(function($r) use ($currentUser) {
            $interaction = ['owner_id' => $r['interaction_owner_id'] ?? null];
            return ResponseModel::formatWithPrivacy($r, $currentUser, $interaction);
        }, $stmt->fetchAll());

        Pagination::respond($responses, $total, $paging);
    }

    /**
     * PATCH /responses/{id}
     * Update status or reply. Restricted to creator or Administrator.
     */
    public static function update(string $id): void {
        $currentUser = AuthMiddleware::authenticate();

        $db = Database::getConnection();
        $response = ResponseModel::findById($db, $id);

        if (!$response) {
            ApiResponse::error("Respons tidak ditemukan.", 404);
        }

        $interaction = Interaction::findById($db, $response['interaction_id']);
        if (!$interaction) {
            ApiResponse::error("Interaksi terkait tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        $input = json_decode(file_get_contents('php://input'), true) ?: [];
        $err = InputPolicyMiddleware::validateResponseUpdatePayload($input, $db);
        if ($err !== null) {
            InputPolicyMiddleware::logViolation($db, ($err['status'] === 403 ? 'ai_prohibited' : 'invalid_input'), "/responses/{$id}", $err['field'] ?? null, $err['message']);
            ApiResponse::error($err['message'], (int)$err['status']);
        }
        $updated = ResponseModel::update($db, $id, $input);

        // Notifikasi balasan: kirim ke akun pengisi bila tanggapan dibalas
        // dan pengiriman tersebut tertaut ke sebuah akun.
        if (array_key_exists('reply', $input)) {
            $newReply = trim((string)($input['reply'] ?? ''));
            $oldReply = trim((string)($response['reply'] ?? ''));
            $recipientId = $response['user_id'] ?? null;

            if ($newReply !== '' && $newReply !== $oldReply && !empty($recipientId)) {
                Notification::create($db, [
                    'user_id' => $recipientId,
                    'response_id' => $id,
                    'interaction_id' => $response['interaction_id'],
                    'type' => 'reply',
                    'title' => 'Balasan baru untuk tanggapan Anda',
                    // mb_substr bila tersedia (potong per karakter), bila tidak
                    // pakai substr (PHP tanpa ekstensi mbstring).
                    'message' => 'Pembuat link "' . ($interaction['title'] ?? 'interaksi') . '" membalas: ' . (function_exists('mb_substr') ? mb_substr($newReply, 0, 180) : substr($newReply, 0, 180)),
                ]);
            }
        }

        // Apply privacy filtering
        $formatted = ResponseModel::formatWithPrivacy($updated, $currentUser, $interaction);
        ApiResponse::json($formatted, 200);
    }

    /**
     * GET /responses/mine
     * Riwayat pengisian milik akun yang sedang login (hanya data milik
     * sendiri): respons yang dikirim saat sesi login aktif — kolom
     * `user_id` diisi PublicController saat submit. Identitas yang
     * di-anonimkan tetap tampil sebagai Anonim. Dipakai untuk riwayat
     * pengisi dari backend; tanpa login, endpoint ini menolak (401).
     */
    public static function mine(): void {
        $currentUser = AuthMiddleware::authenticate();

        $paging = Pagination::parse($_GET, 200, 500);

        $db = Database::getConnection();
        ResponseModel::ensureTablesExist($db);

        $countStmt = $db->prepare("SELECT COUNT(*) AS total FROM responses WHERE user_id = :user_id");
        $countStmt->execute([':user_id' => $currentUser['id']]);
        $total = (int)($countStmt->fetch()['total'] ?? 0);

        $responses = ResponseModel::getByUser($db, $currentUser['id'], $paging['skip'], $paging['limit']);
        Pagination::respond($responses, $total, $paging);
    }

    /**
     * DELETE /responses/{id}
     * Delete response. Restricted to creator or Administrator.
     */
    public static function delete(string $id): void {
        $currentUser = AuthMiddleware::authenticate();

        $db = Database::getConnection();
        $response = ResponseModel::findById($db, $id);

        if (!$response) {
            ApiResponse::error("Respons tidak ditemukan.", 404);
        }

        $interaction = Interaction::findById($db, $response['interaction_id']);
        if (!$interaction) {
            ApiResponse::error("Interaksi terkait tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        ResponseModel::delete($db, $id);

        ApiResponse::noContent();
    }

    /**
     * GET /responses/export/csv
     * Export responses to CSV. Enforces privacy masking for anonymous participants.
     */
    public static function exportCsv(): void {
        $currentUser = AuthMiddleware::authenticate();

        $interactionId = !empty($_GET['interaction_id']) ? trim($_GET['interaction_id']) : null;
        if (!$interactionId) {
            ApiResponse::error("Parameter interaction_id wajib disertakan.", 422);
        }

        $db = Database::getConnection();
        $interaction = Interaction::findById($db, $interactionId);

        if (!$interaction) {
            ApiResponse::error("Interaksi tidak ditemukan.", 404);
        }

        if ($currentUser['role'] !== 'Administrator' && $interaction['owner_id'] !== $currentUser['id']) {
            ApiResponse::error("Akses ditolak. Anda bukan pembuat link interaksi ini.", 403);
        }

        $rawResponses = ResponseModel::getByInteraction($db, $interactionId, 0, 10000);

        // Terapkan filter privasi pada data CSV
        $filteredResponses = array_map(function($r) use ($currentUser, $interaction) {
            return ResponseModel::formatWithPrivacy($r, $currentUser, $interaction);
        }, $rawResponses);

        $csv = ResponseModel::generateCsv($filteredResponses, $interaction['title']);

        $filename = 'responses-' . ($interaction['slug'] ?? $interactionId) . '.csv';
        ApiResponse::csv($csv, $filename);
    }
}
