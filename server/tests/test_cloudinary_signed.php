<?php
/**
 * Test unggahan Cloudinary bertanda tangan (Tugas 5, Peran 3).
 * Murni unit: tanpa jaringan dan tanpa kredensial asli — destroy
 * diuji dengan HTTP palsu yang disuntikkan.
 *
 * Jalankan: php server/tests/test_cloudinary_signed.php
 */

declare(strict_types=1);

require_once __DIR__ . '/../src/utils/Cloudinary.php';

$failures = 0;
function check(bool $condition, string $label): void {
    global $failures;
    if ($condition) {
        echo "✅ {$label}" . PHP_EOL;
    } else {
        $failures++;
        echo "❌ {$label}" . PHP_EOL;
    }
}

// 1. Validasi MIME + ukuran + jenis
check(CloudinaryHelper::validateUploadRequest('profile', 'image/jpeg', 1024) === null, 'JPEG profil valid diterima');
check(CloudinaryHelper::validateUploadRequest('banner', 'image/webp', CloudinaryHelper::MAX_BYTES) === null, 'WebP tepat 5MB diterima');
check(CloudinaryHelper::validateUploadRequest('profile', 'image/svg+xml', 1024) !== null, 'SVG ditolak');
check(CloudinaryHelper::validateUploadRequest('profile', 'image/gif', 1024) !== null, 'GIF ditolak');
check(CloudinaryHelper::validateUploadRequest('profile', 'application/pdf', 1024) !== null, 'PDF ditolak');
check(CloudinaryHelper::validateUploadRequest('profile', 'image/png', CloudinaryHelper::MAX_BYTES + 1) !== null, 'lebih dari 5MB ditolak');
check(CloudinaryHelper::validateUploadRequest('profile', 'image/png', 0) !== null, 'berkas kosong ditolak');
check(CloudinaryHelper::validateUploadRequest('dokumen', 'image/png', 1024) !== null, 'jenis di luar profile/banner ditolak');

// 2. Tanda tangan mengikuti rumus Cloudinary (parameter terurut + secret)
$expected = sha1('allowed_formats=jpg,png,webp&overwrite=false&public_id=forafa/profile/u7_1700000000_abc123&timestamp=1700000000&unique_filename=false' . 'rahasia-uji');
$config = ['cloud_name' => 'forafa-uji', 'api_key' => 'kunci-uji', 'api_secret' => 'rahasia-uji'];
$signed = CloudinaryHelper::buildSignedUpload($config, '7', 'profile', 1700000000, 'abc123');
check($signed['signature'] === $expected, 'signature SHA-1 sesuai rumus Cloudinary');
check($signed['public_id'] === 'forafa/profile/u7_1700000000_abc123', 'public_id ditentukan server dengan pemilik tertanam');
check(!isset($signed['api_secret']), 'api_secret tidak ikut dikirim ke klien');
check(CloudinaryHelper::isConfigured($config), 'konfigurasi lengkap terdeteksi');
check(!CloudinaryHelper::isConfigured(['cloud_name' => 'x', 'api_key' => '', 'api_secret' => 'y']), 'konfigurasi tidak lengkap terdeteksi');

// 3. public_id + kepemilikan untuk penghapusan
check(CloudinaryHelper::isValidPublicId('forafa/banner/u7_1700000000_abc123'), 'public_id banner valid');
check(!CloudinaryHelper::isValidPublicId('folder-lain/u7_x'), 'public_id di luar folder forafa ditolak');
check(!CloudinaryHelper::isValidPublicId('forafa/profile/../rahasia'), 'path traversal ditolak');
check(CloudinaryHelper::canDelete('forafa/profile/u7_1700000000_abc123', '7', 'User'), 'pemilik boleh menghapus medianya');
check(!CloudinaryHelper::canDelete('forafa/profile/u7_1700000000_abc123', '8', 'User'), 'pengguna lain tidak boleh menghapus');
check(CloudinaryHelper::canDelete('forafa/profile/u7_1700000000_abc123', '8', 'Administrator'), 'administrator boleh menghapus semua');

// 4. Destroy nyata lewat HTTP palsu: URL, parameter, dan tanda tangan diperiksa
$captured = null;
$fakeHttp = function (string $url, array $fields) use (&$captured): array {
    $captured = ['url' => $url, 'fields' => $fields];
    return ['status' => 200, 'body' => json_encode(['result' => 'ok'])];
};
$outcome = CloudinaryHelper::destroy($config, 'forafa/profile/u7_1700000000_abc123', $fakeHttp, 1700000100);
check($outcome === ['deleted' => true, 'result' => 'ok'], 'destroy ok dilaporkan terhapus');
check($captured['url'] === 'https://api.cloudinary.com/v1_1/forafa-uji/image/destroy', 'destroy memanggil endpoint Cloudinary yang benar');
check(
    $captured['fields']['signature'] === sha1('public_id=forafa/profile/u7_1700000000_abc123&timestamp=1700000100' . 'rahasia-uji'),
    'signature destroy sesuai rumus Cloudinary'
);

$notFound = CloudinaryHelper::destroy(
    $config,
    'forafa/profile/u7_1700000000_abc123',
    fn(): array => ['status' => 200, 'body' => json_encode(['result' => 'not found'])],
    1700000100
);
check($notFound === ['deleted' => false, 'result' => 'not found'], 'destroy not found tidak diklaim terhapus');

if ($failures > 0) {
    echo "{$failures} TEST GAGAL" . PHP_EOL;
    exit(1);
}
echo 'SEMUA TEST LULUS' . PHP_EOL;
