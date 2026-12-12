<?php
/**
 * Identity Review Model
 * Menyediakan pemeriksaan manual (manual inspection) untuk kasus identitas yang tidak dapat dipastikan otomatis,
 * misalnya pengguna dengan nama sama/kembar tanpa verifikasi platform atau perangkat/IP yang sama.
 */

declare(strict_types=1);

require_once __DIR__ . '/IdentityResolver.php';
require_once __DIR__ . '/Response.php';

class IdentityReview {
    public const STATUS_PENDING = 'pending';
    public const STATUS_APPROVED_DISTINCT = 'approved_distinct';
    public const STATUS_REJECTED_DUPLICATE = 'rejected_duplicate';

    /**
     * Format review case row with strict anonymity privacy rules applied
     */
    public static function formatCase(PDO $db, array $row, array $currentUser, ?array $interaction = null): array {
        $shared = $row['shared_attributes'] ?? [];
        if (is_string($shared)) {
            $shared = json_decode($shared, true) ?: [];
        }

        $resp = ResponseModel::findById($db, $row['response_id']);
        $matchedResp = !empty($row['matched_response_id'])
            ? ResponseModel::findById($db, $row['matched_response_id'])
            : null;

        $respFormatted = $resp ? ResponseModel::formatWithPrivacy($resp, $currentUser, $interaction) : null;
        $matchedFormatted = $matchedResp ? ResponseModel::formatWithPrivacy($matchedResp, $currentUser, $interaction) : null;

        // If either side is anonymous, ensure shared_attributes does not leak name
        $anyAnon = ($resp && !empty($resp['is_anonymous'])) || ($matchedResp && !empty($matchedResp['is_anonymous']));
        if ($anyAnon && is_array($shared)) {
            unset($shared['normalized_name'], $shared['submitted_name']);
        }

        return [
            'id' => $row['id'],
            'interaction_id' => $row['interaction_id'],
            'response_id' => $row['response_id'],
            'matched_response_id' => $row['matched_response_id'] ?? null,
            'match_type' => $row['match_type'],
            'confidence_score' => (int)$row['confidence_score'],
            'shared_attributes' => $shared,
            'status' => $row['status'],
            'reviewer_id' => $row['reviewer_id'] ?? null,
            'review_note' => $row['review_note'] ?? null,
            'reviewed_at' => !empty($row['reviewed_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['reviewed_at'])) : null,
            'created_at' => !empty($row['created_at']) ? gmdate('Y-m-d\TH:i:s\Z', strtotime($row['created_at'])) : null,
            'response' => $respFormatted,
            'matched_response' => $matchedFormatted,
        ];
    }

    public static function findById(PDO $db, string $caseId): ?array {
        IdentityResolver::ensureTablesExist($db);
        $stmt = $db->prepare("SELECT * FROM identity_review_cases WHERE id = :id");
        $stmt->execute([':id' => $caseId]);
        $row = $stmt->fetch(PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    /**
     * List review cases accessible to current user (Creator or Admin)
     */
    public static function listByInteractions(
        PDO $db,
        array $interactionMap,
        array $currentUser,
        ?string $status = null,
        int $skip = 0,
        int $limit = 100
    ): array {
        IdentityResolver::ensureTablesExist($db);
        if (empty($interactionMap)) {
            return [];
        }

        $ids = array_keys($interactionMap);
        $placeholders = implode(',', array_fill(0, count($ids), '?'));
        $sql = "SELECT * FROM identity_review_cases WHERE interaction_id IN ($placeholders)";
        $params = $ids;

        if ($status !== null) {
            $sql .= " AND status = ?";
            $params[] = $status;
        }

        $sql .= " ORDER BY created_at DESC LIMIT ? OFFSET ?";

        $stmt = $db->prepare($sql);
        $idx = 1;
        foreach ($params as $val) {
            $stmt->bindValue($idx++, $val, PDO::PARAM_STR);
        }
        $stmt->bindValue($idx++, $limit, PDO::PARAM_INT);
        $stmt->bindValue($idx++, $skip, PDO::PARAM_INT);
        $stmt->execute();

        $rows = $stmt->fetchAll(PDO::FETCH_ASSOC) ?: [];
        return array_map(function($row) use ($db, $currentUser, $interactionMap) {
            $interaction = $interactionMap[$row['interaction_id']] ?? null;
            return self::formatCase($db, $row, $currentUser, $interaction);
        }, $rows);
    }

    /**
     * Resolve a manual inspection case
     * @param string $decision 'approve_distinct' (kembar/individu berbeda sah) | 'reject_duplicate' (duplikat tidak sah)
     */
    public static function resolve(
        PDO $db,
        string $caseId,
        string $decision,
        string $reviewerId,
        ?string $note = null
    ): array {
        IdentityResolver::ensureTablesExist($db);

        $case = self::findById($db, $caseId);
        if (!$case) {
            throw new InvalidArgumentException("Kasus pemeriksaan identitas tidak ditemukan.");
        }

        if (!in_array($decision, ['approve_distinct', 'reject_duplicate'], true)) {
            throw new InvalidArgumentException("Keputusan harus berupa 'approve_distinct' atau 'reject_duplicate'.");
        }

        $now = gmdate('Y-m-d H:i:s');
        $newCaseStatus = ($decision === 'approve_distinct')
            ? self::STATUS_APPROVED_DISTINCT
            : self::STATUS_REJECTED_DUPLICATE;

        $newIdentityStatus = ($decision === 'approve_distinct') ? 'verified' : 'rejected_duplicate';
        $newVerificationStatus = ($decision === 'approve_distinct') ? 'confirmed_distinct' : 'confirmed_duplicate';
        $reasonSuffix = ($decision === 'approve_distinct')
            ? 'Dikonfirmasi manual sebagai individu berbeda.'
            : 'Dikonfirmasi manual sebagai pengisian duplikat.';

        // 1. Update identity_review_cases
        $stmtCase = $db->prepare("
            UPDATE identity_review_cases
            SET status = :status, reviewer_id = :reviewer, review_note = :note, reviewed_at = :reviewed_at
            WHERE id = :id
        ");
        $stmtCase->execute([
            ':status' => $newCaseStatus,
            ':reviewer' => $reviewerId,
            ':note' => $note,
            ':reviewed_at' => $now,
            ':id' => $caseId,
        ]);

        // 2. Update responses table
        if ($decision === 'reject_duplicate') {
            $stmtResp = $db->prepare("UPDATE responses SET identity_status = :ist, status = 'Ditolak (Duplikat)' WHERE id = :rid");
        } else {
            $stmtResp = $db->prepare("UPDATE responses SET identity_status = :ist WHERE id = :rid");
        }
        $stmtResp->execute([
            ':ist' => $newIdentityStatus,
            ':rid' => $case['response_id'],
        ]);

        // 3. Update response_identities table
        $stmtIdent = $db->prepare("
            UPDATE response_identities
            SET verification_status = :vst, duplicate_reason = :reason
            WHERE response_id = :rid
        ");
        $stmtIdent->execute([
            ':vst' => $newVerificationStatus,
            ':reason' => $note ? "{$reasonSuffix} Catatan: {$note}" : $reasonSuffix,
            ':rid' => $case['response_id'],
        ]);

        return self::findById($db, $caseId);
    }
}
