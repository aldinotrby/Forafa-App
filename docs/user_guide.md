# Panduan Pengguna Forafa-App

Forafa-App dipakai untuk membuat formulir voting, kritik & saran, dan
pesan anonymous, lalu membagikan tautan publiknya kepada pengisi.
Hasilnya dapat dipantau pemilik formulir melalui dashboard analitik.

- Aplikasi online: https://forafa.vercel.app
- API produksi: https://forafa-api.vercel.app/api/v1

## Tampilan Dashboard

![Dashboard Forafa-App di produksi](assets/dashboard-produksi.png)

Dashboard pengguna di `forafa.vercel.app`: ringkasan Voting,
Kritik & Saran, dan Pesan Anonim beserta aktivitas terbaru, dengan
sumber data REST API (server).

## Pengunjung Publik

Pengunjung publik tidak wajib memiliki akun untuk mengisi formulir.

1. Buka tautan formulir yang dibagikan pemilik, bentuknya `/#/p/{slug}`.
2. Baca judul, keterangan, dan masa aktif formulir.
3. Pilih jawaban atau tulis pesan sesuai jenis formulir.
4. Isi identitas bila diminta. Pada formulir anonymous, identitas tidak
   ditampilkan kepada pemilik formulir.
5. Tekan tombol kirim. Pengiriman ganda dari identitas yang sama ditolak
   oleh server.

![Formulir publik Forafa-App](assets/formulir-publik.png)

Formulir publik voting: judul, keterangan, masa aktif, dan pilihan
jawaban yang diisi pengunjung, dengan verifikasi Google sebelum kirim.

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

![Panel moderasi admin Forafa-App](assets/panel-admin.png)

Panel admin: statistik keseluruhan, daftar pengguna, dan moderasi
kasus identitas kembar serta peringatan pengguna.

## Batasan yang Diketahui

Backend produksi berjalan sebagai PHP serverless di Vercel
(`forafa-api.vercel.app`) dengan database TiDB, sehingga cold start
dapat membuat permintaan pertama terasa lebih lambat. Pengiriman email
OTP melalui Gmail SMTP juga dapat mengalami timeout; bila pendaftaran
dengan OTP gagal, gunakan masuk dengan Google atau hubungi pengelola
aplikasi.
