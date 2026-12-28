<?php
/**
 * Forafa-App — Entry point Vercel PHP serverless.
 *
 * Proyek Vercel diimpor dengan Root Directory = server/, dan vercel.json
 * me-rewrite semua path ke berkas ini. Perilaku API sama persis dengan
 * deployment kontainer (router.php + index.php):
 * - path terlarang (setup/seed/.env/skema/tes) selalu 404,
 * - semua path lain diteruskan ke front-controller yang sama.
 */

declare(strict_types=1);

$uri = urldecode((string) parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH));

// Jangan pernah layani skrip setup/seed, kredensial, skema, dan tes
// lewat HTTP — sama seperti pemblokiran di router.php. Berkas-berkas itu
// juga dikecualikan dari unggahan lewat .vercelignore.
$blockedPaths = ['/setup.php', '/seed.php', '/.env', '/.env.example', '/database.sql'];
if (in_array($uri, $blockedPaths, true) || str_starts_with($uri, '/tests/')) {
    http_response_code(404);
    exit;
}

// Router membuang dirname(SCRIPT_NAME) dari path bila aplikasi berjalan
// di subdirektori. Di Vercel SCRIPT_NAME adalah /api/index.php sehingga
// awalan /api pada /api/v1/... akan ikut terbuang dan rute tidak ketemu.
// Samakan dengan deployment kontainer: front-controller di root.
$_SERVER['SCRIPT_NAME'] = '/index.php';

require __DIR__ . '/../index.php';
