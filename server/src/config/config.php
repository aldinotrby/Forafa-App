<?php
/**
 * Configuration Loader for Forafa-App
 * Loads settings from .env file or default fallbacks.
 */

declare(strict_types=1);

// Helper to load .env file into environment variables
if (!function_exists('loadEnv')) {
    function loadEnv(string $path): void
    {
        if (!file_exists($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_contains($line, '=')) {
                [$key, $value] = explode('=', $line, 2);
                $key = trim($key);
                $value = trim($value);

                // Strip enclosing quotes if present
                if (
                    (str_starts_with($value, '"') && str_ends_with($value, '"')) ||
                    (str_starts_with($value, "'") && str_ends_with($value, "'"))
                ) {
                    $value = substr($value, 1, -1);
                }

                if (!array_key_exists($key, $_SERVER) && !array_key_exists($key, $_ENV)) {
                    putenv("{$key}={$value}");
                    $_ENV[$key] = $value;
                    $_SERVER[$key] = $value;
                }
            }
        }
    }

    // FIX: sebelumnya .env.example ikut dimuat sebagai fallback,
    // sehingga nilai placeholder (mis. MAIL_APP_PASSWORD=
    // 'your_gmail_app_password_16_chars' dan GOOGLE_CLIENT_ID dummy)
    // dianggap sudah terkonfigurasi. Akibatnya register menuntut
    // verifikasi OTP padahal SMTP tidak akan pernah berhasil, dan
    // JWT secret default ikut terpakai. Sekarang hanya .env yang
    // dimuat; nilai yang hilang memakai default aman di env() di bawah.
    loadEnv(__DIR__ . '/../../.env');
}

// Helper to get environment variable with fallback
if (!function_exists('env')) {
    function env(string $key, mixed $default = null): mixed
    {
        $val = $_ENV[$key] ?? $_SERVER[$key] ?? getenv($key);
        if ($val === false || $val === null || $val === '') {
            return $default;
        }
        return match (strtolower((string) $val)) {
            'true', '(true)' => true,
            'false', '(false)' => false,
            'null', '(null)' => null,
            default => $val,
        };
    }
}

// Fail-closed (Tugas 7): di production backend menolak berjalan tanpa
// JWT_SECRET dari variabel lingkungan, agar tidak diam-diam memakai
// nilai bawaan yang terbaca di repositori publik.
if (env('APP_ENV', 'development') === 'production' && (string) env('JWT_SECRET', '') === '') {
    throw new RuntimeException('JWT_SECRET wajib diisi di production.');
}

return [
    'app' => [
        'name' => env('APP_NAME', 'Forafa-App Backend API'),
        'env' => env('APP_ENV', 'development'),
        'api_prefix' => env('API_PREFIX', '/api/v1'),
    ],
    'db' => [
        'host' => env('DB_HOST', '127.0.0.1'),
        'port' => (int) env('DB_PORT', 3306),
        'database' => env('DB_DATABASE', 'forafa_db'),
        'username' => env('DB_USERNAME', 'root'),
        'password' => env('DB_PASSWORD', ''),
        'charset' => 'utf8mb4',
        // Database cloud (TiDB Cloud Starter) mewajibkan TLS di port 4000.
        // Lokal (Laragon) biarkan DB_SSL=false.
        'ssl' => (bool) env('DB_SSL', false),
        'ssl_ca' => env('DB_SSL_CA', '/etc/ssl/certs/ca-certificates.crt'),
    ],
    'jwt' => [
        'secret' => env('JWT_SECRET', ''),
        'expire_minutes' => (int) env('JWT_EXPIRE_MINUTES', 1440),
    ],
    'session' => [
        'lifetime_minutes' => (int)env('SESSION_LIFETIME_MINUTES', 1440),
        'idle_minutes' => (int)env('SESSION_IDLE_MINUTES', 120),
        'regenerate_on_login' => (bool)env('SESSION_REGENERATE_ON_LOGIN', true),
        'cookie_name' => env('SESSION_COOKIE_NAME', 'forafa_session'),
    ],
    'google_oauth' => [
        'client_id' => env('GOOGLE_CLIENT_ID', 'forafa-google-client-id.apps.googleusercontent.com'),
        'client_secret' => env('GOOGLE_CLIENT_SECRET', ''),
    ],
    'mail' => [
        // Pengirim kode OTP verifikasi pendaftaran (Gmail SMTP).
        // Gmail hanya menerima App Password 16 karakter, bukan password
        // akun biasa — lihat docs/email-otp-setup.md.
        'from_address' => env('MAIL_FROM_ADDRESS', 'forafagroup@gmail.com'),
        'from_name' => env('MAIL_FROM_NAME', 'Forafa-App'),
        'host' => env('MAIL_HOST', 'smtp.gmail.com'),
        'port' => (int) env('MAIL_PORT', 465),
        'encryption' => env('MAIL_ENCRYPTION', 'ssl'), // ssl | tls | none (none hanya untuk pengujian lokal)
        'username' => env('MAIL_USERNAME', ''),
        'password' => env('MAIL_APP_PASSWORD', ''),
        'timeout_seconds' => (int) env('MAIL_TIMEOUT_SECONDS', 15),
    ],
    'email_otp' => [
        // Kode verifikasi pendaftaran: 5 digit, berlaku 10 menit.
        'expire_minutes' => (int) env('EMAIL_OTP_EXPIRE_MINUTES', 10),
        'max_attempts' => (int) env('EMAIL_OTP_MAX_ATTEMPTS', 3),
        'resend_cooldown_seconds' => (int) env('EMAIL_OTP_RESEND_COOLDOWN_SECONDS', 60),
        // Token sekali pakai yang diterbitkan setelah kode benar,
        // dipakai untuk menyelesaikan POST /auth/register.
        'token_expire_minutes' => (int) env('EMAIL_OTP_TOKEN_EXPIRE_MINUTES', 15),
    ],
    'rate_limit' => [
        'enabled' => (bool)env('RATE_LIMIT_ENABLED', true),
        'api_max_requests' => (int)env('RATE_LIMIT_API_MAX', 60),       // Max 60 req/min for general API
        'submit_max_requests' => (int)env('RATE_LIMIT_SUBMIT_MAX', 5),  // Max 5 submit req/min per IP
    ],
    'anti_spam' => [
        'honeypot_enabled' => (bool)env('SPAM_HONEYPOT_ENABLED', true),
        'min_submit_seconds' => (int)env('SPAM_MIN_SUBMIT_SECONDS', 1),
    ],
    'ai_policy' => [
        // Larangan penggunaan AI: Tidak menyediakan integrasi AI untuk pengisian platform
        'allow_ai_integration' => false,
        'block_ai_assisted_submissions' => (bool)env('BLOCK_AI_ASSISTED_SUBMISSIONS', true),
        'reject_ai_payload_fields' => true,
    ],
    'input_validation' => [
        'max_name_length' => (int)env('INPUT_MAX_NAME_LENGTH', 100),
        'min_name_length' => (int)env('INPUT_MIN_NAME_LENGTH', 2),
        'max_choice_length' => (int)env('INPUT_MAX_CHOICE_LENGTH', 255),
        'min_message_length' => (int)env('INPUT_MIN_MESSAGE_LENGTH', 5),
        'max_message_length' => (int)env('INPUT_MAX_MESSAGE_LENGTH', 2000),
        'max_title_length' => (int)env('INPUT_MAX_TITLE_LENGTH', 255),
        'max_description_length' => (int)env('INPUT_MAX_DESCRIPTION_LENGTH', 5000),
    ],
    'warning_policy' => [
        'enabled' => (bool)env('WARNING_SYSTEM_ENABLED', true),
        'severity_points' => [
            'low' => 1,
            'medium' => 2,
            'high' => 3,
            'critical' => 5,
        ],
        // Ambang batas poin kumulatif -> Tingkat Peringatan (0..4)
        'thresholds' => [
            'level_1_warned' => (int)env('WARNING_LEVEL_1_POINTS', 2),      // Notifikasi peringatan
            'level_2_restricted' => (int)env('WARNING_LEVEL_2_POINTS', 4),  // Cooldown pembatasan fitur
            'level_3_suspended' => (int)env('WARNING_LEVEL_3_POINTS', 7),   // Penangguhan sementara
            'level_4_banned' => (int)env('WARNING_LEVEL_4_POINTS', 10),     // Pemblokiran permanen
        ],
        'cooldown_minutes' => (int)env('WARNING_COOLDOWN_MINUTES', 15),
        'suspend_hours' => (int)env('WARNING_SUSPEND_HOURS', 24),
        'violation_expiry_days' => (int)env('WARNING_VIOLATION_EXPIRY_DAYS', 30),
    ],
    'cloudinary' => [
        // Signed upload + destroy (Tugas 5). API secret hanya di server
        // (env Railway), tidak pernah dikirim ke klien.
        'cloud_name' => env('CLOUDINARY_CLOUD_NAME', ''),
        'api_key' => env('CLOUDINARY_API_KEY', ''),
        'api_secret' => env('CLOUDINARY_API_SECRET', ''),
    ],
    'cors' => [
        'origins' => array_filter(array_map('trim', explode(',', env('CORS_ALLOWED_ORIGINS', 'http://localhost:5173,http://127.0.0.1:5173,http://localhost:3000')))),
    ],
];
