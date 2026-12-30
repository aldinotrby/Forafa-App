<?php
/**
 * Tes inisialisasi Sentry backend (Tugas 7).
 *
 * - Tanpa SENTRY_DSN: initSentry() harus false dan tidak melempar galat,
 *   baik vendor/ ada maupun tidak (CI backend tidak composer install).
 * - Dengan DSN contoh (bukan DSN asli) dan vendor/ terpasang:
 *   initSentry() true, environment terbaca, send_default_pii mati.
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/config/config.php';
require_once __DIR__ . '/../src/config/sentry.php';

function assertSentry(bool $condition, string $message): void
{
    if (!$condition) {
        fwrite(STDERR, "GAGAL: {$message}\n");
        exit(1);
    }
    echo "OK: {$message}\n";
}

// 1. Tanpa DSN -> nonaktif, aplikasi tetap jalan.
putenv('SENTRY_DSN=');
$_ENV['SENTRY_DSN'] = '';
$_SERVER['SENTRY_DSN'] = '';
assertSentry(initSentry() === false, 'tanpa SENTRY_DSN Sentry nonaktif');

// 2. Dengan DSN contoh -> aktif bila SDK terpasang.
$autoload = __DIR__ . '/../vendor/autoload.php';
if (!file_exists($autoload)) {
    echo "LEWATI: vendor/ belum terpasang (composer install), cek aktif dilewati.\n";
    echo "Semua tes Sentry lulus.\n";
    exit(0);
}

putenv('SENTRY_DSN=https://contoh@o0.ingest.sentry.io/0');
$_ENV['SENTRY_DSN'] = 'https://contoh@o0.ingest.sentry.io/0';
$_SERVER['SENTRY_DSN'] = 'https://contoh@o0.ingest.sentry.io/0';
putenv('SENTRY_ENVIRONMENT=testing');
$_ENV['SENTRY_ENVIRONMENT'] = 'testing';
$_SERVER['SENTRY_ENVIRONMENT'] = 'testing';

assertSentry(initSentry() === true, 'dengan SENTRY_DSN Sentry aktif');

$options = \Sentry\SentrySdk::getClient()->getOptions();
assertSentry($options->getEnvironment() === 'testing', 'environment terbaca dari env');
assertSentry(
    $options->getDataCollection()->shouldCollectUserInfo() === false,
    'data_collection user_info mati'
);

echo "Semua tes Sentry lulus.\n";
