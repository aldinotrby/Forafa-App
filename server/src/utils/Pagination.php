<?php
/**
 * Pagination Helper
 *
 * Kontrak baru (untuk klien yang sudah menyesuaikan):
 *   ?page=2&limit=10
 *   -> { "data": [...], "pagination": { "page": 2, "limit": 10,
 *        "total": 35, "total_pages": 4, "has_next": true, "has_prev": true } }
 *
 * Kontrak lama tetap jalan supaya klien yang belum menyesuaikan tidak pecah:
 *   ?skip=10&limit=10  (tanpa parameter page)
 *   -> [...]  (array polos, sama seperti sebelumnya)
 */

declare(strict_types=1);

require_once __DIR__ . '/Response.php';

class Pagination {
    /**
     * Baca parameter paginasi dari query string.
     *
     * Bila `page` dikirim, mode paginasi baru aktif dan `skip` dihitung dari
     * page. Bila tidak, perilaku lama (skip/limit) dipertahankan.
     *
     * @return array{paginated: bool, page: int, limit: int, skip: int}
     */
    public static function parse(array $query, int $defaultLimit, int $maxLimit): array {
        $limit = max(1, min($maxLimit, (int)($query['limit'] ?? $defaultLimit)));

        if (isset($query['page'])) {
            $page = max(1, (int)$query['page']);
            return [
                'paginated' => true,
                'page' => $page,
                'limit' => $limit,
                'skip' => ($page - 1) * $limit,
            ];
        }

        $skip = max(0, (int)($query['skip'] ?? 0));
        return [
            'paginated' => false,
            'page' => intdiv($skip, $limit) + 1,
            'limit' => $limit,
            'skip' => $skip,
        ];
    }

    /**
     * Metadata paginasi dari total baris hasil COUNT(*) di server.
     *
     * @return array{page: int, limit: int, total: int, total_pages: int, has_next: bool, has_prev: bool}
     */
    public static function meta(int $total, int $page, int $limit): array {
        $totalPages = $total > 0 ? (int)ceil($total / $limit) : 0;
        return [
            'page' => $page,
            'limit' => $limit,
            'total' => $total,
            'total_pages' => $totalPages,
            'has_next' => $page < $totalPages,
            'has_prev' => $page > 1 && $totalPages > 0,
        ];
    }

    /**
     * Kirim daftar: envelope {data, pagination} pada mode page,
     * array polos pada mode lama.
     */
    public static function respond(array $data, int $total, array $paging): void {
        if ($paging['paginated']) {
            ApiResponse::json([
                'data' => $data,
                'pagination' => self::meta($total, $paging['page'], $paging['limit']),
            ], 200);
        }

        ApiResponse::json($data, 200);
    }

    /**
     * Pola LIKE yang aman: %, _ dan ! dari kata kunci diperlakukan sebagai
     * teks biasa, bukan wildcard. Dipakai bersama klausa ESCAPE '!'.
     */
    public static function likePattern(string $search): string {
        $escaped = str_replace(['!', '%', '_'], ['!!', '!%', '!_'], strtolower($search));
        return '%' . $escaped . '%';
    }
}
