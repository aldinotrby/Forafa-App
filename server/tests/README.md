# Test Suite Server — Forafa-App

Folder ini berisi test otomatis sisi server (PHP native). Setiap
berkas `test_*.php` adalah satu kelompok skenario yang berdiri
sendiri dan dijalankan oleh job server pada
`.github/workflows/ci.yml` setiap ada Pull Request ke `main`.

## Daftar berkas

| Berkas | Cakupan |
|---|---|
| `test_auth_api.php` | Integrasi AuthController/Router: tabel sesi dan hash token |
| `test_session.php` | Pembuatan, regenerasi, kedaluwarsa, dan pencabutan sesi |
| `test_antispam_security.php` | Perlindungan anti-spam dan keamanan submit |
| `test_privacy_identity.php` | Privasi identitas pengisi (voting/kritik/anonim) |
| `test_twin_identity.php` | Pencegahan identitas ganda pengisi |
| `test_voting_branching.php` | Percabangan pertanyaan voting |
| `test_voting_duration.php` | Batas durasi tautan voting |

## Konvensi

- Nama berkas: `test_<area>.php`, satu area perilaku per berkas.
- Skenario dirujuk silang ke `docs/test_matrix.md` (ID `TM-xx`)
  agar cakupan pengujian dapat diaudit dari satu dokumen.
- Test baru wajib mencakup kasus positif dan negatif; kasus
  boundary ditambahkan bila ada batas nilai (panjang, durasi,
  jumlah).
- Test klien (Vitest) tidak berada di folder ini; lokasinya di
  samping modul yang diuji, contoh
  `client/src/services/authValidation.test.ts`.
