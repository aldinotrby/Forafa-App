# Changelog

Semua perubahan penting Forafa-App dicatat di berkas ini.
Format mengikuti [Keep a Changelog](https://keepachangelog.com/id/1.1.0/)
dan proyek ini memakai [Semantic Versioning](https://semver.org/lang/id/).

## [1.0.0] - 2026-12-28

Rilis perdana Forafa-App, platform interaksi publik untuk voting,
kritik & saran, dan pesan anonymous dengan dashboard analitik.

### Ditambahkan

- Voting, kritik & saran, dan pesan anonymous dengan tautan publik.
- Pertanyaan voting bertingkat, aturan rekomendasi, dan analitik dashboard.
- Registrasi Email OTP, login JWT dan sesi server-side, Google Sign-In.
- Pemisahan identitas pengisi, pemeriksaan identitas kembar, anti-spam,
  rate limit, sistem peringatan, dan notifikasi.
- Paginasi `page`/`limit` dan statistik server-side pada endpoint daftar.
- Unggahan media Cloudinary dengan tanda tangan dari backend.
- CI GitHub Actions, CD ke Vercel dan Railway, Dependabot, dan Sentry.

### Keamanan

- Peran registrasi dipaksa `User` di server.
- Token Google diverifikasi di server, tanpa jalan pintas mock.
- Dependabot dan Secret Protection aktif; alert kritis Vite diperbaiki.

### Diketahui

- Email OTP melalui Gmail SMTP dapat timeout pada Railway Free.
- SENTRY_DSN belum dipasang pada environment production Railway.

[1.0.0]: https://github.com/aldinotrby/Forafa-App/releases/tag/v1.0.0
