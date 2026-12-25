<?php
/**
 * Media Controller — unggahan Cloudinary bertanda tangan (Tugas 5).
 *
 * POST   /media/sign  Minta parameter unggahan bertanda tangan.
 *                     Body JSON: {type: profile|banner, mime_type, size}
 * DELETE /media       Hapus aset di Cloudinary (destroy API).
 *                     Body JSON: {public_id}
 *
 * Keduanya wajib login. API secret tidak pernah dikirim ke klien;
 * yang dikirim hanya tanda tangan satu kali pakai per unggahan.
 */

declare(strict_types=1);

require_once __DIR__ . '/../utils/Response.php';
require_once __DIR__ . '/../utils/Cloudinary.php';
require_once __DIR__ . '/../middlewares/AuthMiddleware.php';

class MediaController {
    private static function cloudinaryConfig(): array {
        $config = require __DIR__ . '/../config/config.php';
        return $config['cloudinary'] ?? [];
    }

    private static function readJsonBody(): array {
        $input = json_decode((string)file_get_contents('php://input'), true);
        return is_array($input) ? $input : [];
    }

    public static function signUpload(): void {
        $user = AuthMiddleware::authenticate();
        $input = self::readJsonBody();

        $error = CloudinaryHelper::validateUploadRequest(
            $input['type'] ?? null,
            $input['mime_type'] ?? null,
            $input['size'] ?? null
        );
        if ($error !== null) {
            ApiResponse::error($error, 422);
        }

        $config = self::cloudinaryConfig();
        if (!CloudinaryHelper::isConfigured($config)) {
            ApiResponse::error(
                'Unggahan cloud belum dikonfigurasi di server (CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY, CLOUDINARY_API_SECRET).',
                503
            );
        }

        ApiResponse::json(CloudinaryHelper::buildSignedUpload(
            $config,
            (string)$user['id'],
            (string)$input['type']
        ), 200);
    }

    public static function destroy(): void {
        $user = AuthMiddleware::authenticate();
        $input = self::readJsonBody();
        $publicId = $input['public_id'] ?? ($_GET['public_id'] ?? null);

        if (!CloudinaryHelper::isValidPublicId($publicId)) {
            ApiResponse::error('public_id media tidak valid.', 422);
        }
        if (!CloudinaryHelper::canDelete((string)$publicId, (string)$user['id'], (string)($user['role'] ?? ''))) {
            ApiResponse::error('Anda hanya dapat menghapus media milik sendiri.', 403);
        }

        $config = self::cloudinaryConfig();
        if (!CloudinaryHelper::isConfigured($config)) {
            ApiResponse::error(
                'Unggahan cloud belum dikonfigurasi di server (CLOUDINARY_CLOUD_NAME, CLOUDINARY_API_KEY, CLOUDINARY_API_SECRET).',
                503
            );
        }

        $outcome = CloudinaryHelper::destroy($config, (string)$publicId);
        if ($outcome['result'] === 'not found') {
            ApiResponse::error('Media tidak ditemukan di Cloudinary.', 404);
        }
        if (!$outcome['deleted']) {
            ApiResponse::error('Cloudinary menolak penghapusan media.', 502);
        }

        ApiResponse::json(['deleted' => true, 'public_id' => $publicId], 200);
    }
}
