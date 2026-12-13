<?php
/**
 * Forafa-App — Database Setup & Migration Script
 * Run via terminal: php setup.php
 * Or via browser: http://localhost:8000/setup.php
 */

declare(strict_types=1);

require_once __DIR__ . '/src/config/database.php';

$isCli = (php_sapi_name() === 'cli');

function output(string $msg, bool $isCli): void {
    if ($isCli) {
        echo $msg . PHP_EOL;
    } else {
        echo nl2br(htmlspecialchars($msg)) . "<br>";
    }
}

try {
    output("🚀 Memulai inisialisasi database MySQL untuk Forafa-App...", $isCli);

    $config = require __DIR__ . '/src/config/config.php';
    $dbConfig = $config['db'];

    // 1. Connect without selecting database to ensure database exists
    output("📡 Menghubungkan ke server MySQL ({$dbConfig['host']}:{$dbConfig['port']})...", $isCli);
    $pdoRoot = Database::getConnection(false);

    $dbName = $dbConfig['database'];
    $pdoRoot->exec("CREATE DATABASE IF NOT EXISTS `{$dbName}` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    output("✅ Database `{$dbName}` siap digunakan.", $isCli);

    // 2. Connect directly to the database
    $pdo = Database::getConnection(true);

    // 3. Remove all existing tables before replaying the schema.
    // This also removes tables left by an earlier schema version that may
    // reference tables in this script.
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 0");
    $tables = $pdo->query("SHOW FULL TABLES WHERE Table_type = 'BASE TABLE'")
        ->fetchAll(PDO::FETCH_COLUMN);
    foreach ($tables as $table) {
        $pdo->exec("DROP TABLE IF EXISTS `" . str_replace('`', '``', (string) $table) . "`");
    }
    $pdo->exec("SET FOREIGN_KEY_CHECKS = 1");

    // 4. Read and execute database.sql
    $sqlFile = __DIR__ . '/database.sql';
    if (!file_exists($sqlFile)) {
        throw new Exception("File database.sql tidak ditemukan!");
    }

    output("📄 Membaca dan mengeksekusi skema database.sql...", $isCli);
    $sql = file_get_contents($sqlFile);

    // FIX: sebelumnya seluruh database.sql dijalankan dalam satu
    // PDO::exec(). PDO MySQL tidak menjamin multi-statement jalan
    // semua, sehingga skema bisa terbentuk sebagian dan endpoint
    // berikutnya 500 karena tabel hilang. Sekarang file dipecah
    // per statement (abaikan komentar/statement kosong) dan
    // dieksekusi satu per satu; statement yang gagal langsung
    // menghentikan setup dengan pesan yang jelas.
    $statements = [];
    $current = '';
    foreach (explode("\n", $sql) as $line) {
        $trimmed = trim($line);
        if ($trimmed === '' || str_starts_with($trimmed, '--')) {
            continue;
        }
        $current .= $line . "\n";
        if (str_ends_with(rtrim($line), ';')) {
            $statements[] = $current;
            $current = '';
        }
    }
    if (trim($current) !== '') {
        $statements[] = $current;
    }
    foreach ($statements as $i => $statement) {
        try {
            $pdo->exec($statement);
        } catch (Throwable $e) {
            throw new Exception("Gagal mengeksekusi statement #" . ($i + 1) . " di database.sql: " . $e->getMessage());
        }
    }

    output("🎉 Inisialisasi database berhasil!", $isCli);
    output("--------------------------------------------------", $isCli);
    output("Tabel yang dibuat:", $isCli);
    output(" - users", $isCli);
    output(" - email_otps", $isCli);
    output(" - sessions", $isCli);
    output(" - interactions", $isCli);
    output(" - voting_questions", $isCli);
    output(" - responses", $isCli);
    output(" - response_identities", $isCli);
    output(" - voting_answers", $isCli);
    output(" - notifications", $isCli);
    output(" - recommendation_rules", $isCli);
    output(" - recommendation_results", $isCli);
    output(" - rate_limits", $isCli);
    output(" - interaction_participants", $isCli);
    output(" - identity_review_cases", $isCli);
    output(" - platform_policies", $isCli);
    output(" - policy_violations", $isCli);
    output(" - user_violations", $isCli);
    output(" - user_sanctions", $isCli);
    output("", $isCli);
    output("Akun bawaan yang tersedia:", $isCli);
    output(" - Administrator : admin / admin12345 (admin@forafa.app)", $isCli);
    output(" - User 1        : forafa / forafa123 (rina@desa-mekar.id)", $isCli);
    output(" - User 2        : budi_rw / budi12345 (budi@rw05.id)", $isCli);
    output("--------------------------------------------------", $isCli);

} catch (Throwable $e) {
    output("❌ Terjadi kesalahan: " . $e->getMessage(), $isCli);
    if (str_contains($e->getMessage(), 'pdo_mysql')) {
        output("💡 Ekstensi pdo_mysql belum aktif di PHP yang menjalankan perintah ini — bukan MySQL-nya yang mati. Jalankan dari terminal Laragon, aktifkan extension=pdo_mysql di php.ini CLI, atau: php -d extension=pdo_mysql setup.php", $isCli);
    } else {
        output("💡 Pastikan server MySQL (Laragon/XAMPP) sudah aktif di port 3306.", $isCli);
    }
    if ($isCli) {
        exit(1);
    }
}
