<?php
/**
 * Test Suite: Paginasi server-side + statistik dasbor (COUNT/GROUP BY)
 *
 * 1. Pagination::parse mode page/limit dan mode lama skip/limit
 * 2. Pagination::meta total halaman, has_next/has_prev, data kosong
 * 3. Pagination::likePattern meng-escape wildcard % _ !
 * 4. AnalyticsController::summarize menghitung dari SQL (semua + per pemilik),
 *    respons rejected_duplicate tidak ikut terhitung
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/utils/Pagination.php';
require_once __DIR__ . '/../src/controllers/AnalyticsController.php';

echo "=== RUNNING PAGINATION & DASHBOARD STATS TESTS ===" . PHP_EOL;

function check(bool $condition, string $message): void {
    if (!$condition) {
        fwrite(STDERR, "GAGAL: $message" . PHP_EOL);
        exit(1);
    }
}

// 1. Mode page/limit
$paging = Pagination::parse(['page' => '3', 'limit' => '10'], 100, 500);
check($paging['paginated'] === true, 'page harus mengaktifkan mode paginasi baru');
check($paging['page'] === 3 && $paging['limit'] === 10 && $paging['skip'] === 20, 'page 3 limit 10 harus skip 20');

$paging = Pagination::parse(['page' => '0', 'limit' => '9999'], 100, 500);
check($paging['page'] === 1 && $paging['limit'] === 500, 'page minimum 1 dan limit dibatasi maksimum');

// Mode lama tanpa page tetap skip/limit
$paging = Pagination::parse(['skip' => '30', 'limit' => '10'], 100, 500);
check($paging['paginated'] === false && $paging['skip'] === 30, 'tanpa page harus mode lama skip/limit');
echo "✅ Test 1: parse page/limit dan skip/limit" . PHP_EOL;

// 2. Metadata total halaman
$meta = Pagination::meta(35, 2, 10);
check($meta['total'] === 35 && $meta['total_pages'] === 4, '35 data limit 10 harus 4 halaman');
check($meta['has_next'] === true && $meta['has_prev'] === true, 'halaman 2 dari 4 punya next dan prev');

$meta = Pagination::meta(0, 1, 10);
check($meta['total_pages'] === 0 && $meta['has_next'] === false && $meta['has_prev'] === false, 'data kosong harus 0 halaman');
echo "✅ Test 2: metadata total/total_pages" . PHP_EOL;

// 3. Wildcard pencarian di-escape
check(Pagination::likePattern('100%_!') === '%100!%!_!!%', 'wildcard %, _ dan ! harus di-escape');
check(Pagination::likePattern('Vote') === '%vote%', 'pola pencarian harus huruf kecil');
echo "✅ Test 3: escape wildcard pencarian" . PHP_EOL;

// 4. Statistik dari SQL
$db = new PDO('sqlite::memory:');
$db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
$db->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);
$db->exec("
    CREATE TABLE interactions (
        id VARCHAR(50) PRIMARY KEY,
        owner_id VARCHAR(50) NOT NULL,
        kind VARCHAR(20) NOT NULL,
        title VARCHAR(255) NOT NULL
    );
    CREATE TABLE responses (
        id VARCHAR(50) PRIMARY KEY,
        interaction_id VARCHAR(50) NOT NULL,
        identity_status VARCHAR(30) NULL
    );
    CREATE TABLE identity_review_cases (
        id VARCHAR(50) PRIMARY KEY,
        interaction_id VARCHAR(50) NOT NULL,
        status VARCHAR(20) NOT NULL
    );
    INSERT INTO interactions VALUES
        ('i1', 'u1', 'vote', 'Voting A'),
        ('i2', 'u1', 'vote', 'Voting B'),
        ('i3', 'u1', 'feedback', 'Saran'),
        ('i4', 'u2', 'anon', 'Anonim');
    INSERT INTO responses VALUES
        ('r1', 'i1', 'verified'),
        ('r2', 'i1', 'verified'),
        ('r3', 'i2', 'rejected_duplicate'),
        ('r4', 'i3', NULL),
        ('r5', 'i4', 'verified');
    INSERT INTO identity_review_cases VALUES
        ('c1', 'i1', 'pending'),
        ('c2', 'i4', 'pending'),
        ('c3', 'i1', 'approved');
");

$all = AnalyticsController::summarize($db);
check($all['total_interactions'] === 4, 'total interaksi semua harus 4');
check($all['total_responses'] === 4, 'total respons valid harus 4 (duplikat ditolak tidak dihitung)');
check($all['by_kind']['vote'] === ['total_interactions' => 2, 'total_responses' => 2], 'rincian vote harus 2 interaksi 2 respons');
check($all['by_kind']['anon']['total_responses'] === 1, 'respons anon harus 1');
check($all['pending_identity_reviews'] === 2, 'pending review semua harus 2');

$mine = AnalyticsController::summarize($db, 'u1');
check($mine['total_interactions'] === 3, 'total interaksi u1 harus 3');
check($mine['total_responses'] === 3, 'total respons u1 harus 3');
check($mine['by_kind']['anon'] === ['total_interactions' => 0, 'total_responses' => 0], 'u1 tidak punya anon');
check($mine['pending_identity_reviews'] === 1, 'pending review u1 harus 1');

$empty = AnalyticsController::summarize($db, 'u_tidak_ada');
check($empty['total_interactions'] === 0 && $empty['total_responses'] === 0, 'pengguna tanpa data harus nol semua');
echo "✅ Test 4: statistik COUNT/GROUP BY semua dan per pemilik" . PHP_EOL;

echo "SEMUA TEST LULUS" . PHP_EOL;
