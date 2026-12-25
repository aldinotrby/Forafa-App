<?php
/**
 * Cloudinary signed upload & destroy helper (Tugas 5, Peran 3).
 *
 * API secret hanya hidup di server (env Railway). Klien tidak lagi
 * memakai unsigned upload preset: klien meminta tanda tangan ke
 * POST /media/sign, lalu mengunggah langsung ke Cloudinary dengan
 * parameter yang ditandatangani itu. Penghapusan nyata dilakukan
 * server lewat POST /media (DELETE) -> Cloudinary destroy API.
 */

declare(strict_types=1);

class CloudinaryHelper {
    public const MAX_BYTES = 5 * 1024 * 1024; // 5MB

    /** MIME yang diizinkan -> format Cloudinary. SVG sengaja ditolak (vektor bisa membawa skrip). */
    public const ALLOWED_MIME = [
        'image/jpeg' => 'jpg',
        'image/png' => 'png',
        'image/webp' => 'webp',
    ];

    public const ALLOWED_TYPES = ['profile', 'banner'];

    /**
     * Validasi permintaan unggah sebelum tanda tangan diterbitkan.
     * Mengembalikan pesan galat, atau null bila valid. Ini validasi
     * deklarasi klien (MIME + ukuran); format berkas sebenarnya tetap
     * diperiksa Cloudinary lewat parameter allowed_formats yang ikut
     * ditandatangani, jadi klien tidak bisa melonggarkannya.
     */
    public static function validateUploadRequest(mixed $type, mixed $mimeType, mixed $size): ?string {
        if (!is_string($type) || !in_array($type, self::ALLOWED_TYPES, true)) {
            return 'Jenis media harus profile atau banner.';
        }
        if (!is_string($mimeType) || !isset(self::ALLOWED_MIME[strtolower($mimeType)])) {
            return 'Hanya berkas JPG, PNG, atau WebP yang diizinkan.';
        }
        if (!is_int($size) && !(is_string($size) && ctype_digit($size))) {
            return 'Ukuran berkas wajib disertakan.';
        }
        $size = (int)$size;
        if ($size <= 0) {
            return 'Berkas kosong tidak dapat diunggah.';
        }
        if ($size > self::MAX_BYTES) {
            return 'Ukuran berkas maksimal 5MB.';
        }
        return null;
    }

    /** public_id hanya boleh berada di folder media Forafa. */
    public static function isValidPublicId(mixed $publicId): bool {
        return is_string($publicId)
            && preg_match('#^forafa/(profile|banner)/[A-Za-z0-9_-]+$#', $publicId) === 1;
    }

    /**
     * Pemilik media tertanam di segmen terakhir public_id
     * (u{userId}_{timestamp}_{acak}), jadi pengguna biasa hanya bisa
     * menghapus medianya sendiri. Administrator boleh menghapus semua.
     */
    public static function canDelete(string $publicId, string $userId, string $role): bool {
        if (!self::isValidPublicId($publicId)) {
            return false;
        }
        if ($role === 'Administrator') {
            return true;
        }
        $leaf = substr($publicId, strrpos($publicId, '/') + 1);
        return str_starts_with($leaf, 'u' . $userId . '_');
    }

    /**
     * Tanda tangan Cloudinary: SHA-1 dari parameter terurut alfabetis
     * dalam bentuk k=v&k=v, disambung API secret.
     * https://cloudinary.com/documentation/upload_images#generating_authentication_signatures
     */
    public static function signParams(array $params, string $apiSecret): string {
        $params = array_filter($params, static fn($v) => $v !== null && $v !== '');
        ksort($params);
        $pairs = [];
        foreach ($params as $key => $value) {
            $pairs[] = $key . '=' . (is_bool($value) ? ($value ? 'true' : 'false') : (string)$value);
        }
        return sha1(implode('&', $pairs) . $apiSecret);
    }

    public static function isConfigured(array $config): bool {
        return !empty($config['cloud_name'])
            && !empty($config['api_key'])
            && !empty($config['api_secret']);
    }

    /**
     * Parameter unggahan bertanda tangan untuk satu berkas.
     * public_id ditentukan server (folder + pemilik + acak), bukan klien.
     */
    public static function buildSignedUpload(array $config, string $userId, string $type, ?int $timestamp = null, ?string $nonce = null): array {
        $timestamp = $timestamp ?? time();
        $nonce = $nonce ?? bin2hex(random_bytes(6));
        $publicId = sprintf('forafa/%s/u%s_%d_%s', $type, $userId, $timestamp, $nonce);

        $signed = [
            'allowed_formats' => implode(',', array_values(self::ALLOWED_MIME)),
            'overwrite' => 'false',
            'public_id' => $publicId,
            'timestamp' => $timestamp,
            'unique_filename' => 'false',
        ];

        return $signed + [
            'api_key' => (string)$config['api_key'],
            'cloud_name' => (string)$config['cloud_name'],
            'signature' => self::signParams($signed, (string)$config['api_secret']),
            'max_bytes' => self::MAX_BYTES,
            'allowed_mime' => array_keys(self::ALLOWED_MIME),
        ];
    }

    /**
     * Hapus aset sungguhan di Cloudinary (destroy API).
     * $httpPost dapat disuntikkan untuk pengujian tanpa jaringan:
     * callable(string $url, array $fields): array{status:int, body:string}
     *
     * @return array{deleted: bool, result: string}
     */
    public static function destroy(array $config, string $publicId, ?callable $httpPost = null, ?int $timestamp = null): array {
        $timestamp = $timestamp ?? time();
        $signed = [
            'public_id' => $publicId,
            'timestamp' => $timestamp,
        ];
        $fields = $signed + [
            'api_key' => (string)$config['api_key'],
            'signature' => self::signParams($signed, (string)$config['api_secret']),
        ];
        $url = 'https://api.cloudinary.com/v1_1/' . rawurlencode((string)$config['cloud_name']) . '/image/destroy';

        $response = $httpPost !== null
            ? $httpPost($url, $fields)
            : self::postForm($url, $fields);

        $data = json_decode((string)($response['body'] ?? ''), true);
        $result = is_array($data) && isset($data['result']) ? (string)$data['result'] : 'error';

        return [
            'deleted' => ($response['status'] ?? 0) >= 200 && ($response['status'] ?? 0) < 300 && $result === 'ok',
            'result' => $result,
        ];
    }

    private static function postForm(string $url, array $fields): array {
        $context = stream_context_create([
            'http' => [
                'method' => 'POST',
                'header' => "Content-Type: application/x-www-form-urlencoded\r\n",
                'content' => http_build_query($fields),
                'timeout' => 20,
                'ignore_errors' => true,
            ],
        ]);
        $body = @file_get_contents($url, false, $context);
        $status = 0;
        foreach ($http_response_header ?? [] as $header) {
            if (preg_match('#^HTTP/\S+\s+(\d+)#', $header, $m) === 1) {
                $status = (int)$m[1];
            }
        }
        return ['status' => $status, 'body' => $body === false ? '' : $body];
    }
}
