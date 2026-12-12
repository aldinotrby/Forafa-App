<?php
/**
 * CORS Middleware
 * Handles Cross-Origin Resource Sharing headers and preflight OPTIONS requests.
 */

declare(strict_types=1);

class CorsMiddleware {
    public static function handle(): void {
        // FIX: sebelumnya Origin apa pun dipantulkan dengan
        // Allow-Credentials: true, jadi situs lain bisa memanggil API
        // dengan kredensial pengguna. Sekarang hanya origin yang ada
        // di config cors.origins yang diizinkan; origin lain tidak
        // mendapat header CORS (browser akan memblokirnya).
        $config = require __DIR__ . '/../config/config.php';
        $allowed = $config['cors']['origins'] ?? [];
        $requestOrigin = $_SERVER['HTTP_ORIGIN'] ?? '';
        $origin = in_array($requestOrigin, $allowed, true) ? $requestOrigin : '';

        if ($origin !== '') {
            header("Access-Control-Allow-Origin: {$origin}");
            header('Access-Control-Allow-Credentials: true');
        }
        header('Access-Control-Allow-Methods: GET, POST, PATCH, PUT, DELETE, OPTIONS');
        header('Access-Control-Allow-Headers: Authorization, Content-Type, Accept, X-Requested-With, Origin');
        header('Access-Control-Max-Age: 86400');

        // Respond immediately to OPTIONS preflight
        if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
            http_response_code(204);
            exit;
        }
    }
}
