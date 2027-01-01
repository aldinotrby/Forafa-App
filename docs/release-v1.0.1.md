# Rilis v1.0.1 — 1 Januari 2027

Rilis patch Forafa-App yang memformalkan kondisi produksi aktual
sesudah v1.0.0 (28 Desember 2026):

- URL produksi kanonik tunggal: frontend https://forafa.vercel.app,
  API https://forafa-api.vercel.app/api/v1.
- Sentry aktif penuh di frontend dan backend produksi (DSN di Vercel,
  ErrorBoundary, source maps, SDK PHP backend; PR #99, #100, #102,
  #104).
- Backend produksi berjalan dari branch `main` (health check
  `GET /api/v1` memuat field `commit` sesuai head `main`).
- Dokumentasi portofolio akhir Laporan 2 (PR #105) dan panduan
  pengguna dengan tangkapan layar dashboard, formulir publik, dan
  panel admin.

Catatan lengkap ada di CHANGELOG.md bagian [1.0.1]. Aplikasi ini
berbasis web sehingga rilis tidak menyertakan berkas biner; tag
v1.0.1 menandai titik kode yang terdeploy di produksi.
