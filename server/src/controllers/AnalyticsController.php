<?php
/**
 * Analytics & Statistics Controller
 * Applies privacy filtering so anonymous responders remain anonymous across summaries.
 *
 * Semua angka dasbor dihitung di server dengan COUNT(*) / GROUP BY di SQL,
 * bukan dengan menarik semua baris lalu menghitungnya di PHP atau di klien.
 */

declare(strict_types=1);

require_once __DIR__ . '/../models/Interaction.php';
require_once __DIR__ . '/../models/Response.php';
require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../middlewares/AuthMiddleware.php';
require_once __DIR__ . '/../config/database.php';

class AnalyticsController {
    private static function emptyByKind(): array {
        return [
            'vote' => ['total_interactions' => 0, 'total_responses' => 0],
            'feedback' => ['total_interactions' => 0, 'total_responses' => 0],
            'anon' => ['total_interactions' => 0, 'total_responses' => 0],
        ];
    }

    /**
     * Ringkasan statistik dari SQL.
     *
     * @param string|null $ownerId null untuk semua interaksi (admin),
     *                             atau id pemilik untuk statistik satu pengguna.
     * @return array{total_interactions: int, total_responses: int,
     *               pending_identity_reviews: int, by_kind: array}
     */
    public static function summarize(PDO $db, ?string $ownerId = null): array {
        $byKind = self::emptyByKind();
        $ownerParams = $ownerId !== null ? [':owner_id' => $ownerId] : [];

        // Interaksi per jenis: satu query GROUP BY, bukan tarik semua baris.
        $sqlInteractions = "SELECT kind, COUNT(*) AS total FROM interactions";
        if ($ownerId !== null) {
            $sqlInteractions .= " WHERE owner_id = :owner_id";
        }
        $sqlInteractions .= " GROUP BY kind";

        $stmt = $db->prepare($sqlInteractions);
        $stmt->execute($ownerParams);
        $totalInteractions = 0;
        foreach ($stmt->fetchAll() as $row) {
            $count = (int)$row['total'];
            $totalInteractions += $count;
            if (isset($byKind[$row['kind']])) {
                $byKind[$row['kind']]['total_interactions'] = $count;
            }
        }

        // Respons valid per jenis (duplikat yang ditolak tidak dihitung).
        $sqlResponses = "
            SELECT i.kind AS kind, COUNT(*) AS total
            FROM responses r
            JOIN interactions i ON i.id = r.interaction_id
            WHERE COALESCE(r.identity_status, 'verified') != 'rejected_duplicate'
        ";
        if ($ownerId !== null) {
            $sqlResponses .= " AND i.owner_id = :owner_id";
        }
        $sqlResponses .= " GROUP BY i.kind";

        $stmt = $db->prepare($sqlResponses);
        $stmt->execute($ownerParams);
        $totalResponses = 0;
        foreach ($stmt->fetchAll() as $row) {
            $count = (int)$row['total'];
            $totalResponses += $count;
            if (isset($byKind[$row['kind']])) {
                $byKind[$row['kind']]['total_responses'] = $count;
            }
        }

        // Review identitas yang masih pending.
        $pendingReviews = 0;
        try {
            if ($ownerId !== null) {
                $stmtRev = $db->prepare("
                    SELECT COUNT(*) AS total
                    FROM identity_review_cases c
                    JOIN interactions i ON i.id = c.interaction_id
                    WHERE c.status = 'pending' AND i.owner_id = :owner_id
                ");
                $stmtRev->execute($ownerParams);
            } else {
                $stmtRev = $db->query(
                    "SELECT COUNT(*) AS total FROM identity_review_cases WHERE status = 'pending'"
                );
            }
            $pendingReviews = (int)($stmtRev->fetch()['total'] ?? 0);
        } catch (Throwable $e) {}

        return [
            'total_interactions' => $totalInteractions,
            'total_responses' => $totalResponses,
            'pending_identity_reviews' => $pendingReviews,
            'by_kind' => $byKind,
        ];
    }

    /**
     * Respons terbaru (maks 8) dengan judul interaksi dari JOIN,
     * tanpa memuat peta semua interaksi ke memori.
     */
    private static function recentResponses(PDO $db, ?array $currentUser, ?string $ownerId = null): array {
        $sql = "
            SELECT r.*, ri.name AS identity_name, ri.identity_provider, ri.verification_status,
                   COALESCE(r.is_anonymous, ri.is_anonymous, 0) AS is_anonymous,
                   i.title AS interaction_title
            FROM responses r
            JOIN interactions i ON i.id = r.interaction_id
            LEFT JOIN response_identities ri ON ri.response_id = r.id
            WHERE COALESCE(r.identity_status, 'verified') != 'rejected_duplicate'
        ";
        $params = [];
        if ($ownerId !== null) {
            $sql .= " AND i.owner_id = :owner_id";
            $params[':owner_id'] = $ownerId;
        }
        $sql .= " ORDER BY r.created_at DESC LIMIT 8";

        $stmt = $db->prepare($sql);
        $stmt->execute($params);

        return array_map(function($r) use ($currentUser) {
            $formatted = ResponseModel::formatWithPrivacy($r, $currentUser);
            $formatted['interaction_title'] = $r['interaction_title'] ?? 'Interaksi';
            return $formatted;
        }, $stmt->fetchAll());
    }

    /**
     * GET /analytics/overview (Administrator Only)
     */
    public static function overview(): void {
        $adminUser = AuthMiddleware::requireAdmin();

        $db = Database::getConnection();
        ResponseModel::ensureTablesExist($db);

        $stmtUsers = $db->query("SELECT COUNT(*) AS total FROM users WHERE role = 'User'");
        $totalUsers = (int)($stmtUsers->fetch()['total'] ?? 0);

        $summary = self::summarize($db);

        ApiResponse::json([
            'total_users' => $totalUsers,
            'total_interactions' => $summary['total_interactions'],
            'total_responses' => $summary['total_responses'],
            'pending_identity_reviews' => $summary['pending_identity_reviews'],
            'by_kind' => $summary['by_kind'],
            'recent_responses' => self::recentResponses($db, $adminUser),
        ], 200);
    }

    /**
     * GET /analytics/user-stats (Authenticated User / Admin)
     */
    public static function userStats(): void {
        $currentUser = AuthMiddleware::authenticate();

        $db = Database::getConnection();
        ResponseModel::ensureTablesExist($db);

        $summary = self::summarize($db, $currentUser['id']);

        ApiResponse::json([
            'total_interactions' => $summary['total_interactions'],
            'total_responses' => $summary['total_responses'],
            'pending_identity_reviews' => $summary['pending_identity_reviews'],
            'by_kind' => $summary['by_kind'],
            'recent_responses' => self::recentResponses($db, $currentUser, $currentUser['id']),
        ], 200);
    }
}
