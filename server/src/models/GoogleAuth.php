<?php
/**
 * Google OAuth 2.0 Verification Helper
 * Verifies Google ID Token and extracts authenticated user information.
 */

declare(strict_types=1);

require_once __DIR__ . '/../config/config.php';

class GoogleAuth {
    /**
     * Verify a Google ID Token (JWT) via Google's tokeninfo endpoint.
     *
     * FIX: versi sebelumnya hanya men-decode payload base64 tanpa
     * memverifikasi signature sama sekali, dan menerima token dengan
     * klaim 'mock'/'test'. Token palsu bisa login sebagai email siapa
     * pun. Sekarang token diverifikasi server-side oleh Google:
     * signature, iss, aud (= GOOGLE_CLIENT_ID di .env), dan exp
     * dicek oleh tokeninfo. Gagal / tidak ada jaringan = null
     * (fail closed, bukan login).
     */
    public static function verifyIdToken(string $idToken): ?array {
        $idToken = trim($idToken);
        if (empty($idToken)) {
            return null;
        }

        $parts = explode('.', $idToken);
        if (count($parts) !== 3) {
            return null;
        }

        $url = 'https://oauth2.googleapis.com/tokeninfo?id_token=' . urlencode($idToken);
        $ctx = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => 5,
                'ignore_errors' => true,
            ],
            'ssl' => [
                'verify_peer' => true,
                'verify_peer_name' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $ctx);
        if ($body === false) {
            return null;
        }

        $payload = json_decode($body, true);
        if (!is_array($payload) || isset($payload['error'])) {
            return null;
        }

        // Issuer harus Google
        $iss = $payload['iss'] ?? '';
        if ($iss !== 'https://accounts.google.com' && $iss !== 'accounts.google.com') {
            return null;
        }

        // Audience harus sama dengan GOOGLE_CLIENT_ID aplikasi ini.
        // Jangan lewati cek ini: tanpanya token dari aplikasi Google
        // lain bisa dipakai di sini.
        $config = require __DIR__ . '/../config/config.php';
        $expectedAud = (string)($config['google_oauth']['client_id'] ?? '');
        $aud = (string)($payload['aud'] ?? '');
        if ($expectedAud === '' || $aud === '' || !hash_equals($expectedAud, $aud)) {
            return null;
        }

        // Expiration
        if (isset($payload['exp']) && time() >= (int)$payload['exp']) {
            return null;
        }

        $sub = (string)($payload['sub'] ?? '');
        $email = (string)($payload['email'] ?? '');
        if ($sub === '' && $email === '') {
            return null;
        }

        // email_verified dari tokeninfo berupa string 'true'/'false'
        $emailVerified = $payload['email_verified'] ?? true;
        if ($emailVerified === 'false' || $emailVerified === false || $emailVerified === 0) {
            return null;
        }

        return [
            'google_id' => $sub !== '' ? $sub : hash('sha256', $email),
            'email' => $email,
            'name' => $payload['name'] ?? explode('@', $email)[0],
            'picture' => $payload['picture'] ?? null,
            'email_verified' => true,
        ];
    }
}

