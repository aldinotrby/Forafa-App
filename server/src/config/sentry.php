<?php
/**
 * Forafa-App — Inisialisasi Sentry SDK PHP (Tugas 7, Peran 2 backend).
 *
 * Aktif hanya bila SENTRY_DSN diisi lewat variabel lingkungan hosting
 * (Vercel forafa-api / Railway) atau .env lokal. DSN tidak pernah ditulis
 * di kode dan tidak masuk repositori. Tanpa DSN atau tanpa vendor/
 * (composer install belum jalan) fungsi ini diam dan aplikasi tetap jalan.
 */

declare(strict_types=1);

if (!function_exists('initSentry')) {
    function initSentry(): bool
    {
        $autoload = __DIR__ . '/../../vendor/autoload.php';
        if (file_exists($autoload)) {
            require_once $autoload;
        }

        if (!class_exists(\Sentry\SentrySdk::class)) {
            return false;
        }

        $dsn = function_exists('env') ? env('SENTRY_DSN', '') : (getenv('SENTRY_DSN') ?: '');
        if (!is_string($dsn) || trim($dsn) === '') {
            return false;
        }

        $environment = function_exists('env')
            ? (string) env('SENTRY_ENVIRONMENT', env('APP_ENV', 'development'))
            : (getenv('SENTRY_ENVIRONMENT') ?: (getenv('APP_ENV') ?: 'development'));
        $tracesSampleRate = function_exists('env')
            ? (float) env('SENTRY_TRACES_SAMPLE_RATE', '0.0')
            : (float) (getenv('SENTRY_TRACES_SAMPLE_RATE') ?: '0.0');

        \Sentry\init([
            'dsn' => trim($dsn),
            'environment' => $environment,
            'traces_sample_rate' => $tracesSampleRate,
            // Privasi (SDK PHP 5): jangan kirim info pengguna, cookie,
            // maupun body request ke Sentry.
            'max_request_body_size' => 'never',
            'data_collection' => [
                'user_info' => false,
                'cookies' => ['mode' => 'off'],
                'http_bodies' => [],
            ],
        ]);

        return true;
    }
}
