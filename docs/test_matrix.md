# Matriks Skenario Pengujian Awal — Forafa-App (Sprint 1)

Dokumen ini disusun oleh Peran 3 (QA, DevOps & Integration Specialist)
sebagai peta pengujian awal fitur login/registrasi dan fondasi sistem.
Setiap skenario diberi ID tetap (`TM-xx`) agar hasil pengujian dapat
ditelusuri dari dokumen tugas, log CI, sampai berkas test yang
menjalankannya. Status ditulis apa adanya: skenario yang belum
terotomasi tidak diklaim lolos.

## Cara membaca status

| Status | Arti |
|---|---|
| Terotomasi (main) | Berkas test sudah berada di cabang `main` dan dijalankan CI |
| Terotomasi (PR) | Berkas test sudah ada pada Pull Request yang belum di-merge |
| Manual | Diuji dengan langkah manual/screenshot, belum ada test otomatis |
| Belum | Skenario direncanakan, implementasi test belum dibuat |

## A. Validasi form login & registrasi (klien)

Modul yang diuji: `client/src/services/authValidation.ts` dan
`client/src/services/passwordStrength.ts`. Test klien berada pada
PR #55 (`feat/client-unit-tests`, Vitest).

| ID | Skenario | Input | Hasil yang diharapkan | Jenis | Bukti / berkas test | Status |
|---|---|---|---|---|---|---|
| TM-01 | Username valid diterima | `fawwaz_56` | Tidak ada pesan error | Positif | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-02 | Username kosong ditolak | `` (kosong) | "Username wajib diisi." | Negatif | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-03 | Username di bawah batas minimal | 2 karakter | Error minimal 3 karakter | Boundary | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-04 | Username di atas batas maksimal | 21 karakter | Error maksimal 20 karakter | Boundary | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-05 | Username dengan karakter terlarang | `fawwaz-56` / spasi | Error hanya huruf, angka, underscore | Negatif | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-06 | Email valid diterima | `nama@contoh.id` | Tidak ada pesan error | Positif | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-07 | Email tanpa domain lengkap | `nama@contoh` | "Format email tidak valid." | Negatif | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-08 | Email melebihi 255 karakter | 256 karakter | Error maksimal 255 karakter | Boundary | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-09 | Kolom login kosong | `` (kosong) | "Email atau username wajib diisi." | Negatif | `authValidation.test.ts` | Terotomasi (PR #55) |
| TM-10 | Password memenuhi semua syarat | `Rahasia1!` | `valid: true` | Positif | `passwordStrength.test.ts` (UT-27) | Terotomasi (PR #55) |
| TM-11 | Password tanpa kapital/angka/simbol | variasi satu syarat hilang | `valid: false`, syarat terkait `false` | Negatif | `passwordStrength.test.ts` (UT-28 s.d. UT-30) | Terotomasi (PR #55) |
| TM-12 | Password tepat 8 karakter | `Rhasia1!` | Diterima, label "lumayan" | Boundary | `passwordStrength.test.ts` (UT-32, UT-39) | Terotomasi (PR #55) |
| TM-13 | Error tampil per-field setelah blur | Username tidak valid, lalu pindah kolom | Pesan error di bawah kolom terkait | Positif (UI) | Screenshot PR #53 | Manual |

## B. Autentikasi & sesi (server)

Endpoint terkait: registrasi/login pada `server/src/controllers/`
dengan hashing password dan token JWT; pembatasan hak akses (RBAC)
diperiksa middleware autentikasi. Test server berada di
`server/tests/*.php` dan dijalankan job server pada CI.

| ID | Skenario | Input | Hasil yang diharapkan | Jenis | Bukti / berkas test | Status |
|---|---|---|---|---|---|---|
| TM-14 | Tabel sesi terbentuk dengan kolom lengkap | `Session::ensureTableExists` pada DB uji | Tabel `sessions` dan seluruh kolomnya ada | Positif | `server/tests/test_auth_api.php` | Terotomasi (main) |
| TM-15 | Hash token sesi konsisten | Token contoh di-hash SHA-256 | Hasil sama dengan `Session::hashToken` | Positif | `server/tests/test_auth_api.php` | Terotomasi (main) |
| TM-16 | Sesi dibuat dan diregenerasi setelah login | Login pengguna uji | Sesi baru terbentuk, ID sesi berganti (anti-fixation) | Positif | `server/tests/test_session.php` | Terotomasi (main) |
| TM-17 | Sesi kedaluwarsa dan dicabut saat logout | Lewati batas umur/idle, lalu logout | Sesi tidak berlaku lagi | Negatif | `server/tests/test_session.php` | Terotomasi (main) |
| TM-18 | Verifikasi ID token Google | Token Google tidak valid | Ditolak, identitas tidak dipercaya | Negatif | `server/tests/test_antispam_security.php` | Terotomasi (main) |
| TM-19 | Satu akun Google satu suara per tautan | Submit kedua dengan akun sama | Submit kedua ditolak | Negatif | `server/tests/test_antispam_security.php` | Terotomasi (main) |
| TM-20 | Registrasi email duplikat & login password salah (level endpoint) | Email terdaftar; password tidak cocok | Ditolak HTTP 400/409 dan 401 | Negatif | — | Belum |

## C. Fondasi kualitas kode (DevOps/QA)

| ID | Skenario | Input | Hasil yang diharapkan | Jenis | Bukti / berkas | Status |
|---|---|---|---|---|---|---|
| TM-21 | Lint klien menangkap pelanggaran aturan | `npm run lint` di `client/` | ESLint selesai tanpa error pada kode bersih | Positif | `client/eslint.config.js` (PR #55), job client CI | Terotomasi (PR #55) |
| TM-22 | Format kode konsisten | `npx prettier --check "src/**/*.{ts,tsx}"` | Berkas sesuai `client/.prettierrc.json` | Positif | `client/.prettierrc.json`, `client/.prettierignore` | Manual |
| TM-23 | Type checking klien | `npx tsc --noEmit` | Tanpa error tipe | Positif | Job client CI (`.github/workflows/ci.yml`) | Terotomasi (main) |
| TM-24 | Build produksi klien | `npm run build` | Bundle Vite terbentuk tanpa error | Positif | Job client CI | Terotomasi (main) |
| TM-25 | Test server berjalan di CI | Push/PR ke `main` | Seluruh `server/tests/*.php` lolos | Positif | Job server CI | Terotomasi (main) |

## Catatan tindak lanjut

1. TM-20 (email duplikat dan password salah pada level endpoint)
   belum memiliki test otomatis; yang sudah teruji adalah lapisan
   sesi/token di bawahnya (TM-14 s.d. TM-19). Test kontrak endpoint
   dijadwalkan pada Sprint 2.
2. Skrip `format`/`format:check` dan dependensi Prettier pada
   `client/package.json` ditambahkan setelah PR #55 di-merge, agar
   tidak bentrok dengan perubahan `package.json`/`package-lock.json`
   pada PR tersebut. Konfigurasi formatnya sudah ditetapkan di
   `client/.prettierrc.json` mulai cabang ini.
3. ID `UT-xx` pada test klien dan ID `TM-xx` pada dokumen ini adalah
   dua penomoran berbeda: `UT-xx` menandai kasus di dalam berkas
   test, `TM-xx` menandai baris skenario pada matriks ini.
