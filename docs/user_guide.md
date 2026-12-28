# Panduan Pengguna Forafa-App

Forafa-App dipakai untuk membuat formulir voting, kritik & saran, dan
pesan anonymous, lalu membagikan tautan publiknya kepada pengisi.
Hasilnya dapat dipantau pemilik formulir melalui dashboard analitik.

- Aplikasi online: https://forafa-app.vercel.app
- Aplikasi online (domain lain): https://forafa.vercel.app
- API produksi: https://forafa-app-production.up.railway.app/api/v1

## Pengunjung Publik

Pengunjung publik tidak wajib memiliki akun untuk mengisi formulir.

1. Buka tautan formulir yang dibagikan pemilik, bentuknya `/#/p/{slug}`.
2. Baca judul, keterangan, dan masa aktif formulir.
3. Pilih jawaban atau tulis pesan sesuai jenis formulir.
4. Isi identitas bila diminta. Pada formulir anonymous, identitas tidak
   ditampilkan kepada pemilik formulir.
5. Tekan tombol kirim. Pengiriman ganda dari identitas yang sama ditolak
   oleh server.

## User

1. Daftar dengan email dan kode OTP, atau masuk dengan Google.
2. Buat interaksi baru: voting, kritik & saran, atau pesan anonymous.
3. Atur judul, keterangan, pertanyaan voting, pilihan jawaban, dan masa
   aktif.
4. Bagikan slug publik formulir kepada pengisi.
5. Pantau respons dan statistik pada dashboard.
6. Balas respons atau ubah statusnya, lalu ekspor data ke CSV bila perlu.

## Administrator

Administrator memiliki seluruh kemampuan User, ditambah:

- mengelola daftar pengguna;
- melihat statistik keseluruhan;
- memeriksa kasus identitas kembar atau ambigu;
- menerbitkan dan menyelesaikan peringatan pengguna;
- membaca catatan pelanggaran kebijakan.

## Batasan yang Diketahui

Pengiriman email OTP melalui Gmail SMTP dapat mengalami timeout pada
Railway Free, sehingga pendaftaran dengan OTP dapat gagal di lingkungan
produksi. Bila itu terjadi, gunakan masuk dengan Google atau hubungi
pengelola aplikasi.
