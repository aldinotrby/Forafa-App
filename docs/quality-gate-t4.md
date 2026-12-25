# Uji Quality Gate Tugas 4

Dokumen bukti Peran 3 (QA, DevOps & Integration Specialist) untuk Tugas 4
Software Development (TIF2001): otomasi unit testing dan GitHub Actions CI.

Skenario uji:

1. Commit pertama menambahkan `client/src/services/qualityGate.test.ts`
   dengan satu ekspektasi yang sengaja salah, sehingga job
   "Frontend (React + TypeScript) Quality & Build" gagal dan check pada
   Pull Request berwarna merah.
2. Selama check merah, merge ke `main` harus terblokir oleh aturan
   *Require status checks to pass before merging* pada branch protection
   `main` (tiga job CI dipilih sebagai required status checks).
3. Commit perbaikan mengubah ekspektasi menjadi benar
   (`validateUsername('rina_desa2')` menghasilkan `null`), CI berjalan
   ulang, dan seluruh check kembali hijau sebelum Pull Request ditutup
   atau di-merge.

Pull Request ini adalah demonstrasi terkontrol; test yang sengaja gagal
tidak pernah masuk ke `main`.
