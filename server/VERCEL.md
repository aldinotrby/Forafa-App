# Deploy Backend Forafa-App ke Vercel (PHP Serverless)

Backend PHP native ini bisa jalan sebagai Vercel Function memakai runtime
komunitas `vercel-php` (PHP 8.3), tanpa mengubah perilaku API.

## Cara impor

1. Vercel Dashboard → **Add New → Project** → impor repo `aldinotrby/Forafa-App`.
2. **Root Directory**: `server`
3. **Framework Preset**: Other (jangan Vite/Next). Build Command dan
   Output Directory dikosongkan.
4. Production Branch diarahkan ke `main` — konfigurasi ini tinggal di
   `main` sebagai satu cabang kebenaran (Settings → Environments →
   Production → Branch Tracking).
5. Isi Environment Variables (Production), lalu **Deploy**.

Konfigurasi ada di `vercel.json` (semua path di-rewrite ke
`api/index.php`) dan `.vercelignore` (setup/seed/skema/tes tidak ikut
terunggah dan tetap diblokir 404 oleh entry point).

## Environment Variables

| Variabel | Keterangan |
| --- | --- |
| `APP_ENV` | `production` |
| `DB_HOST` | Host TiDB Cloud, mis. `gateway01.ap-northeast-1.prod.aws.tidbcloud.com` |
| `DB_PORT` | `4000` |
| `DB_DATABASE` | `forafa_db` |
| `DB_USERNAME` | Username TiDB Cloud |
| `DB_PASSWORD` | Password TiDB Cloud |
| `DB_SSL` | `true` |
| `JWT_SECRET` | String acak panjang |
| `GOOGLE_CLIENT_ID` | Client ID yang sama dengan frontend |
| `CLOUDINARY_CLOUD_NAME` | Akun Cloudinary |
| `CLOUDINARY_API_KEY` | API key Cloudinary |
| `CLOUDINARY_API_SECRET` | API secret Cloudinary |
| `CORS_ALLOWED_ORIGINS` | Origin frontend, mis. `https://forafa.vercel.app` |
| `SENTRY_DSN` | DSN proyek Sentry backend PHP (Tugas 7); kosong = Sentry nonaktif |
| `SENTRY_ENVIRONMENT` | `production` |
| `SENTRY_TRACES_SAMPLE_RATE` | `0.0` (error saja) sampai `1.0` |

Sentry SDK PHP (`sentry/sentry`, lihat `composer.json`) dipasang runtime
`vercel-php` lewat Composer saat build; folder `vendor/` lokal tidak ikut
terunggah (`.vercelignore`). Inisialisasi ada di `src/config/sentry.php`,
dipanggil dari `src/index.php`; galat 500 dari Router dikirim lewat
`Sentry\captureException` tanpa info pengguna/cookie/body request. DSN asli hanya
di variabel lingkungan hosting, tidak pernah di kode/repositori.

## Batasan serverless

- Filesystem deployment read-only; hanya `/tmp` yang bisa ditulis dan
  isinya hilang antar-invocation. Backend ini tidak menulis berkas,
  jadi aman.
- Cold start: request pertama sesudah idle lebih lambat.
- Durasi function dibatasi `maxDuration` 60 detik di `vercel.json`.
- Database harus eksternal (TiDB Cloud); skema `database.sql` dan seed
  dijalankan terpisah, tidak lewat HTTP.
