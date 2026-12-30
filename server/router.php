<?php
/**
 * Router script for PHP Built-in Web Server
 * Usage: php -S localhost:8000 router.php
 */

declare(strict_types=1);

$uri = urldecode((string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH));

// Jangan pernah layani skrip setup/seed, kredensial, skema, dan tes
// lewat HTTP. setup.php menghapus semua tabel sebelum membuat ulang
// skema, jadi akses publik ke sana berbahaya di produksi. Setup lokal
// tetap bisa dijalankan dari terminal: php setup.php
$blockedPaths = ['/setup.php', '/seed.php', '/.env', '/.env.example', '/database.sql'];
if (in_array($uri, $blockedPaths, true) || str_starts_with($uri, '/tests/')) {
    http_response_code(404);
    exit;
}

// Serve existing static files directly
if ($uri !== '/' && file_exists(__DIR__ . $uri) && !is_dir(__DIR__ . $uri)) {
    return false;
}

// Front-controller selalu di root. Tanpa ini, keberadaan folder api/
// (entry Vercel) membuat PHP built-in server mengisi
// SCRIPT_NAME=/api/index.php untuk request /api/v1/... dan Router
// membuang awalan /api sehingga rute tidak ditemukan.
$_SERVER['SCRIPT_NAME'] = '/index.php';

// Route all other requests through index.php
require __DIR__ . '/index.php';
