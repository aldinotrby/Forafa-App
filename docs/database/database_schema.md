# 🗄️ Forafa-App — Database Schema & Data Dictionary

Dokumen kamus data (*Data Dictionary*) dan spesifikasi skema relasional untuk basis data **Forafa-App**.

---

## 📐 Ringkasan Relasi Antar Tabel (Entity Relationship)

```
[ users ] (1) <────── (N) [ sessions ]
   id                        user_id

[ users ] (1) <────── (N) [ interactions ] (1) <────── (N) [ voting_questions ]
   id                        owner_id      │                     interaction_id
                                           │                           │
                                           │ (1)                       │ (1)
                                           ▼ (N)                       ▼ (N)
                                    [ responses ] (1) <────── (N) [ voting_answers ]
                                       │    id                         response_id
                                       │
                                       │ (1)
                                       ▼ (1)
                             [ response_identities ]
                                   response_id
```

* **1 User -> Many Sessions**: Satu pengguna dapat memiliki banyak session aktif (multi-device) dengan regenerasi session dan pencabutan hak akses (*revocation*).
* **1 User -> Many Interactions**: Satu pengguna (User/Admin) dapat membuat banyak formulir interaksi.
* **1 Interaction -> Many Voting Questions**: Satu link interaksi voting dapat menampung beberapa pertanyaan bertingkat/percabangan (Ketua, Wakil, Sekretaris, Bendahara, dll).
* **1 Interaction -> Many Responses**: Satu formulir interaksi menampung banyak respon dari pengunjung.
* **1 Response -> 1 Response Identity (Pemisahan Identitas)**: Memisahkan data jawaban voting dari identitas pengisi untuk menjamin kerahasiaan (*secret ballot*).
* **1 Response -> Many Voting Answers**: Menampung jawaban granular per pertanyaan dalam satu paket respon voting.
* **On Delete Cascade**: Jika user/interaksi dihapus, seluruh pertanyaan, respon, identitas, dan jawaban terkait terhapus otomatis.

---

## 📋 1. Tabel: `users`
Menyimpan akun pengguna platform (Administrator dan Pengguna Biasa).

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `u1` atau `u_[hex]` |
| `username` | `VARCHAR(50)` | NO | - | **Unique Index** (`uk_users_username`). 3-20 karakter |
| `email` | `VARCHAR(255)` | NO | - | **Unique Index** (`uk_users_email`). Format email valid |
| `password_hash` | `VARCHAR(255)` | NO | - | Hash Bcrypt (`$2y$...`) |
| `role` | `VARCHAR(20)` | NO | `'User'` | Peran pengguna: `'Administrator'` atau `'User'` |
| `bio` | `VARCHAR(160)` | YES | `NULL` | Bio profil pengguna (maks. 160 karakter) |
| `avatar` | `TEXT` | YES | `NULL` | URL foto profil (Cloudinary atau lokal) |
| `username_changed_at` | `DATETIME` | YES | `NULL` | Terakhir ganti username (cooldown 1x dalam 7 hari) |
| `email_changed_at` | `DATETIME` | YES | `NULL` | Terakhir ganti email (cooldown 1x dalam 7 hari) |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pendaftaran |

---

## 📋 2. Tabel: `sessions`
Menyimpan session aktif pengguna untuk pengelolaan autentikasi, validasi tab, regenerasi session, dan pencabutan hak akses (*revocation*) saat logout.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(64)` | NO | - | **Primary Key**. ID Session unik (Format: `sess_[hex]`) |
| `user_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `users(id)` ON DELETE CASCADE. Indeks: `idx_sessions_user_id` |
| `token_hash` | `VARCHAR(64)` | NO | - | **Unique Index** (`uk_sessions_token_hash`). SHA-256 hash dari bearer token |
| `ip_address` | `VARCHAR(45)` | YES | `NULL` | Alamat IPv4/IPv6 client untuk audit keamanan |
| `user_agent` | `TEXT` | YES | `NULL` | Browser dan perangkat client |
| `payload` | `JSON` | YES | `NULL` | Metadata session tambahan (role, device info) |
| `last_activity_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu aktivitas terakhir untuk menghitung *idle timeout* |
| `expires_at` | `DATETIME` | NO | - | Batas waktu kedaluwarsa absolut session. Indeks: `idx_sessions_expires_at` |
| `is_active` | `TINYINT(1)` | NO | `1` | Status session (1 = Aktif, 0 = Dicabut/Keluar/Regenerasi) |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan session |

---

## 📋 3. Tabel: `interactions`
Menyimpan data master entitas bisnis utama: formulir partisipasi publik (Voting, Kritik & Saran, dan Pesan Anonim).

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `i1` atau `i_[hex]` |
| `owner_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `users(id)` ON DELETE CASCADE. Indeks: `idx_interactions_owner_id` |
| `kind` | `VARCHAR(20)` | NO | - | Tipe formulir: `'vote'`, `'feedback'`, atau `'anon'` |
| `title` | `VARCHAR(255)` | NO | - | Judul formulir interaksi |
| `description` | `TEXT` | NO | - | Deskripsi lengkap formulir |
| `slug` | `VARCHAR(100)` | NO | - | **Unique Index** (`uk_interactions_slug`). URL slug ramah publik |
| `active` | `TINYINT(1)` | NO | `1` | Status aktif formulir (1 = Aktif, 0 = Nonaktif) |
| `start` | `VARCHAR(30)` | YES | `NULL` | Tanggal mulai aktif (Format: `YYYY-MM-DD`) |
| `end` | `VARCHAR(30)` | YES | `NULL` | Tanggal berakhir aktif (Format: `YYYY-MM-DD`) |
| `start_at` | `DATETIME` | YES | `NULL` | Waktu mulai voting presisi detik (UTC). Indeks: `idx_interactions_period` |
| `end_at` | `DATETIME` | YES | `NULL` | Waktu berakhir voting presisi detik (UTC). Indeks: `idx_interactions_period` |
| `options` | `JSON` | NO | `[]` | Opsi pilihan voting atau kategori default (JSON array) |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan formulir |

---

## 📋 4. Tabel: `voting_questions`
Menyimpan struktur pertanyaan bertingkat dan percabangan dalam satu link voting (misal relasi pemilihan Ketua, Wakil, Sekretaris, Bendahara, dll).

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `vq_[hex]` |
| `interaction_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `interactions(id)` ON DELETE CASCADE. Indeks: `idx_voting_questions_interaction` |
| `role_key` | `VARCHAR(50)` | NO | `'custom'` | Posisi/jabatan: `'ketua'`, `'wakil'`, `'sekretaris'`, `'bendahara'`, `'custom'` |
| `title` | `VARCHAR(255)` | NO | - | Judul pertanyaan (misal: "Pilih Ketua RT") |
| `description` | `TEXT` | YES | `NULL` | Deskripsi atau petunjuk pemilihan |
| `options` | `JSON` | NO | - | Daftar pilihan kandidat (JSON array) |
| `sort_order` | `INT` | NO | `1` | Nomor urut penampilan pertanyaan. Indeks: `idx_voting_questions_sort_order` |
| `is_active` | `TINYINT(1)` | NO | `1` | Kondisi pertanyaan aktif (1 = Ditampilkan & Wajib diisi, 0 = Nonaktif). Indeks: `idx_voting_questions_is_active` |
| `depends_on_question_id` | `VARCHAR(50)` | YES | `NULL` | **Foreign Key** -> `voting_questions(id)` ON DELETE SET NULL. Relasi dependensi/hierarki pertanyaan |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan pertanyaan |

---

## 📋 5. Tabel: `responses`
Menyimpan data masukan suara, aspirasi, atau pesan anonim dari masyarakat publik (Data Jawaban Voting).

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `r_[hex]` |
| `interaction_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `interactions(id)` ON DELETE CASCADE. Indeks: `idx_responses_interaction_id` |
| `name` | `VARCHAR(100)` | YES | `NULL` | Nama pengirim (bernilai `NULL` jika memilih anonymous) |
| `choice` | `VARCHAR(255)` | YES | `NULL` | Pilihan vote yang dipilih atau ringkasan pilihan kepengurusan |
| `message` | `TEXT` | YES | `NULL` | Pesan aspirasi atau saran (untuk `'feedback'` & `'anon'`) |
| `status` | `VARCHAR(30)` | NO | `'Baru'` | Status tindak lanjut: `'Baru'`, `'Dibaca'`, `'Diproses'`, `'Selesai'` |
| `reply` | `TEXT` | YES | `NULL` | Balasan atau tanggapan resmi dari pemilik formulir |
| `shared` | `TINYINT(1)` | NO | `0` | Apakah balasan dipublikasikan (1 = Ya, 0 = Tidak) |
| `is_anonymous` | `TINYINT(1)` | NO | `0` | Pilihan privasi: 1 = Anonymous, 0 = Nama Asli. Indeks: `idx_responses_is_anonymous` |
| `user_id` | `VARCHAR(50)` | YES | `NULL` | **Foreign Key** -> `users(id)` ON DELETE SET NULL. Id akun pengirim bila submit saat login (untuk `GET /responses/mine`). Indeks: `idx_responses_user_id` |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu submit respon oleh pengunjung |

---

## 📋 6. Tabel: `response_identities`
Menyimpan data identitas peserta pemilih secara terpisah dari tabel jawaban voting untuk menegakkan privasi (*secret ballot*) sekaligus menangani kasus identitas kembar / nama yang sama. Kolom `name` dan `normalized_name` **tidak bersifat unik** agar dua orang bernama sama tetap dapat berpartisipasi menggunakan identitas platform unik masing-masing.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `ri_[hex]` |
| `response_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `responses(id)` ON DELETE CASCADE. **Unique Index** (`uk_response_identities_response`) |
| `interaction_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `interactions(id)` ON DELETE CASCADE. Indeks: `idx_response_identities_interaction` |
| `unique_identity_key` | `VARCHAR(128)` | YES | `NULL` | Kunci identitas unik sesuai aturan platform (`google:<hash>`, `whatsapp:<hash>`, `user:<id>`). **Unique Index** (`uk_ri_platform_identity`) |
| `identity_provider` | `VARCHAR(30)` | NO | `'unverified'` | Sumber identitas: `'google'`, `'whatsapp'`, `'user'`, `'unverified'`, `'anonymous_unverified'` |
| `name` | `VARCHAR(100)` | YES | `NULL` | Nama asli yang dimasukkan responden (TIDAK unik) |
| `normalized_name` | `VARCHAR(100)` | YES | `NULL` | Nama ternormalisasi (*lowercase*, *collapsed spaces*) untuk deteksi data sama (TIDAK unik). Indeks: `idx_ri_normalized_name` |
| `is_anonymous` | `TINYINT(1)` | NO | `0` | Status privasi pemilih (1 = Memilih Anonymous, 0 = Memperlihatkan Nama). Indeks: `idx_response_identities_is_anonymous` |
| `ip_hash` | `VARCHAR(64)` | YES | `NULL` | Hash SHA-256 alamat IP client |
| `device_fingerprint` | `VARCHAR(64)` | YES | `NULL` | Hash SHA-256 sidik jari perangkat / User-Agent |
| `extra_attributes` | `JSON` | YES | `NULL` | Atribut pendukung opsional (misal: `birth_date`, `rt_rw`) |
| `verification_status` | `VARCHAR(30)` | NO | `'verified'` | Status verifikasi: `'verified'`, `'needs_manual_review'`, `'confirmed_distinct'`, `'confirmed_duplicate'` |
| `duplicate_reason` | `VARCHAR(255)` | YES | `NULL` | Penjelasan deteksi kembar / duplikasi |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pencatatan identitas |

---

## 📋 7. Tabel: `voting_answers`
Menyimpan rincian pilihan jawaban pemilih untuk masing-masing pertanyaan bertingkat dalam satu paket respon.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `va_[hex]` |
| `response_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `responses(id)` ON DELETE CASCADE. Indeks: `idx_voting_answers_response` |
| `question_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `voting_questions(id)` ON DELETE CASCADE. Indeks: `idx_voting_answers_question` |
| `role_key` | `VARCHAR(50)` | NO | - | Posisi kepengurusan yang dipilih (`ketua`, `wakil`, `sekretaris`, `bendahara`) |
| `choice` | `VARCHAR(255)` | NO | - | Nama kandidat yang dipilih untuk posisi tersebut |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu penyimpanan jawaban |

---

## 📋 8. Tabel: `email_otps`
Menyimpan kode verifikasi 5 digit yang dikirim ke email untuk pendaftaran akun, ganti email, dan penambahan pengguna oleh admin. Kode disimpan sebagai hash SHA-256; setelah verifikasi berhasil, diterbitkan token sekali pakai (`verification_token`, berlaku 15 menit) yang dihanguskan saat dipakai.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `eotp_[hex]` |
| `email` | `VARCHAR(255)` | NO | - | Alamat email tujuan kode verifikasi. Indeks: `idx_email_otps_email` |
| `otp_hash` | `VARCHAR(64)` | NO | - | Hash SHA-256 dari kode 5 digit |
| `verification_token` | `VARCHAR(64)` | YES | `NULL` | Token sekali pakai hasil verifikasi kode. Indeks: `idx_email_otps_token` |
| `token_expires_at` | `DATETIME` | YES | `NULL` | Batas berlaku token verifikasi (15 menit) |
| `attempts` | `INT` | NO | `0` | Jumlah percobaan kode salah (maks. 3x, lalu diblokir) |
| `status` | `VARCHAR(20)` | NO | `'pending'` | Status: `'pending'`, `'verified'`, `'consumed'`, `'expired'`, `'blocked'` |
| `expires_at` | `DATETIME` | NO | - | Batas berlaku kode OTP (10 menit). Indeks: `idx_email_otps_expires` |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pengiriman kode |

---

## 📋 9. Tabel: `interaction_participants`
Mencatat identitas pengisi yang sudah mengisi sebuah link, untuk menegakkan aturan satu identitas = satu pengisian per link (duplikat ditolak 409). Identitas disimpan sebagai hash, bukan nilai aslinya.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `pt_[hex]` |
| `interaction_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `interactions(id)` ON DELETE CASCADE. Indeks: `idx_participants_interaction` |
| `participant_type` | `VARCHAR(20)` | NO | - | Jenis identitas: `'google'`, `'user'`, `'ip'` |
| `identifier_hash` | `VARCHAR(64)` | NO | - | Hash SHA-256 dari identifier (mis. `google:<sub>` atau id akun). **Unique Index** (`uk_participant`) bersama `interaction_id` + `participant_type` |
| `response_id` | `VARCHAR(50)` | YES | `NULL` | **Foreign Key** -> `responses(id)` ON DELETE SET NULL. Indeks: `idx_participants_response` |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pencatatan partisipasi |

---

## 📋 10. Tabel: `recommendation_rules`
Menyimpan aturan IF-ELSE rekomendasi voting: bila jawaban pada pertanyaan kriteria cocok dengan kondisi, posisi target diisi otomatis dengan pilihan yang direkomendasikan.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `rr_[hex]` |
| `interaction_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `interactions(id)` ON DELETE CASCADE. Indeks: `idx_recommendation_rules_interaction` |
| `target_question_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `voting_questions(id)` ON DELETE CASCADE. Pertanyaan yang posisinya direkomendasikan. Indeks: `idx_recommendation_rules_target` |
| `conditions` | `JSON` | NO | - | Kondisi IF-ELSE pada jawaban pertanyaan kriteria (JSON) |
| `recommended_choice` | `VARCHAR(255)` | NO | - | Pilihan yang direkomendasikan untuk pertanyaan target |
| `priority` | `INT` | NO | `0` | Prioritas aturan (lebih tinggi didahulukan). Indeks: `idx_recommendation_rules_priority` |
| `is_active` | `TINYINT(1)` | NO | `1` | Status aturan aktif (1 = Aktif, 0 = Nonaktif) |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan aturan |

---

## 📋 11. Tabel: `recommendation_results`
Menyimpan hasil penerapan rekomendasi pada setiap pengisian voting (mode manual atau rekomendasi, aturan yang cocok, dan pilihan hasil rekomendasinya).

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `rrs_[hex]` |
| `response_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `responses(id)` ON DELETE CASCADE. **Unique Index** (`uk_recommendation_results_response`) |
| `interaction_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `interactions(id)` ON DELETE CASCADE. Indeks: `idx_recommendation_results_interaction` |
| `mode` | `VARCHAR(20)` | NO | `'manual'` | Mode pengisian: `'manual'` atau `'recommendation'` |
| `recommendations` | `JSON` | YES | `NULL` | Pilihan hasil rekomendasi per posisi target (JSON) |
| `matched_rule_ids` | `JSON` | YES | `NULL` | Daftar id aturan yang cocok (JSON array) |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu penyimpanan hasil |

---

## 📋 12. Tabel: `rate_limits`
Menyimpan counter rate limiting pengiriman publik (maks. 5 kiriman per menit per kunci) untuk anti-spam.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `key_hash` | `VARCHAR(64)` | NO | - | **Primary Key**. Hash dari kunci pembatas (mis. alamat IP + endpoint) |
| `hits` | `INT` | NO | `1` | Jumlah kiriman dalam jendela berjalan |
| `reset_at` | `DATETIME` | NO | - | Waktu reset jendela. Indeks: `idx_rate_limits_reset` |


---

## 📋 13. Tabel: `notifications`
Menyimpan notifikasi balasan untuk pengisi: saat pembuat link membalas kiriman, pengisi mendapat notifikasi yang tampil di dashboard pengisi.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `nt_[hex]` |
| `user_id` | `VARCHAR(50)` | NO | - | **Foreign Key** -> `users(id)` ON DELETE CASCADE. Indeks: `idx_notifications_user` |
| `response_id` | `VARCHAR(50)` | YES | `NULL` | **Foreign Key** -> `responses(id)` ON DELETE CASCADE |
| `interaction_id` | `VARCHAR(50)` | YES | `NULL` | **Foreign Key** -> `interactions(id)` ON DELETE SET NULL |
| `type` | `VARCHAR(30)` | NO | `'reply'` | Jenis notifikasi (mis. `'reply'` untuk balasan pembuat link) |
| `title` | `VARCHAR(255)` | NO | - | Judul notifikasi |
| `message` | `TEXT` | YES | `NULL` | Isi pesan notifikasi |
| `is_read` | `TINYINT(1)` | NO | `0` | Status dibaca (1 = Sudah dibaca, 0 = Belum). Indeks: `idx_notifications_is_read` |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pembuatan notifikasi |

---

## 📋 14. Tabel: `user_violations`
Mencatat riwayat pelanggaran kebijakan platform per pengguna terdaftar maupun aktor publik (otomatis maupun manual oleh Administrator).

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `uv_[hex]` |
| `user_id` | `VARCHAR(50)` | YES | `NULL` | **Foreign Key** -> `users(id)` ON DELETE SET NULL |
| `actor_key` | `VARCHAR(128)` | NO | - | Kunci aktor (`user:<id>` atau `ip:<hash>`) |
| `violation_type` | `VARCHAR(60)` | NO | - | Jenis pelanggaran (`ai_prohibited`, `spam_honeypot`, `time_manipulation`, `spam_rate_limit`, dll.) |
| `severity` | `VARCHAR(20)` | NO | `'medium'` | Tingkat keparahan: `'low'` (1p), `'medium'` (2p), `'high'` (3p), `'critical'` (5p) |
| `points` | `INT` | NO | `2` | Bobot poin pelanggaran |
| `warning_level_at_event` | `INT` | NO | `0` | Snapshot tingkat peringatan (0-4) saat kejadian |
| `consequence_applied` | `VARCHAR(60)` | NO | `'none'` | Konsekuensi (`none`, `warning_notice`, `cooldown_15m`, `suspend_24h`, `permanent_ban`) |
| `endpoint` | `VARCHAR(150)` | YES | `NULL` | Endpoint tempat pelanggaran terjadi |
| `description` | `TEXT` | NO | - | Keterangan pelanggaran |
| `issued_by` | `VARCHAR(50)` | YES | `NULL` | ID Admin penerbit sanksi manual (`NULL` jika otomatis sistem) |
| `is_resolved` | `TINYINT(1)` | NO | `0` | Status pemulihan pelanggaran (1 = Dicabut/Selesai, 0 = Aktif) |
| `resolved_note` | `TEXT` | YES | `NULL` | Catatan penyelesaian/banding |
| `resolved_at` | `DATETIME` | YES | `NULL` | Waktu penyelesaian |
| `expires_at` | `DATETIME` | YES | `NULL` | Batas masa berlaku poin pelanggaran |
| `created_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pelanggaran tercatat |

---

## 📋 15. Tabel: `user_sanctions`
Menyimpan status tingkat peringatan aktif dan masa berlaku konsekuensi untuk setiap pengguna atau aktor.

| Nama Kolom | Tipe Data | Nullable | Default | Keterangan & Constraints |
| :--- | :--- | :--- | :--- | :--- |
| `id` | `VARCHAR(50)` | NO | - | **Primary Key**. Format: `us_[hex]` |
| `user_id` | `VARCHAR(50)` | YES | `NULL` | **Foreign Key** -> `users(id)` ON DELETE CASCADE |
| `actor_key` | `VARCHAR(128)` | NO | - | **Unique Index** (`uk_us_actor_key`) |
| `total_points` | `INT` | NO | `0` | Akumulasi poin pelanggaran aktif |
| `warning_level` | `INT` | NO | `0` | Tingkat peringatan (`0` = Normal, `1` = Warned, `2` = Restricted, `3` = Suspended, `4` = Banned) |
| `sanction_status` | `VARCHAR(30)` | NO | `'active'` | `'active'`, `'warned'`, `'restricted'`, `'suspended'`, `'banned'` |
| `restricted_until` | `DATETIME` | YES | `NULL` | Batas akhir pembatasan fitur (Level 2) |
| `suspended_until` | `DATETIME` | YES | `NULL` | Batas akhir penangguhan sementara (Level 3) |
| `last_violation_at` | `DATETIME` | YES | `NULL` | Waktu pelanggaran terakhir |
| `updated_at` | `DATETIME` | NO | `CURRENT_TIMESTAMP` | Waktu pembaruan status sanksi |


---

## Pembaruan Skema Final v1.0.0 (18 Tabel)

Skema final `server/database.sql` terdiri dari 18 tabel. Dua tabel sistem peringatan berikut melengkapi kamus data ini.

### Tabel `user_violations`

Mencatat setiap pelanggaran pengguna/aktor: `id`, `user_id` (FK ke `users`), `actor_key`, `violation_type`, `severity` (default `medium`), `points` (default 2), `warning_level_at_event`, `consequence_applied` (default `none`), `endpoint`, `description`, `issued_by`, `is_resolved`, `resolved_note`, `resolved_at`, `expires_at`, `created_at`.

### Tabel `user_sanctions`

Menyimpan akumulasi sanksi per aktor: `id`, `user_id` (FK ke `users`, ON DELETE CASCADE), `actor_key` (unik), `total_points`, `warning_level`, `sanction_status` (default `active`), `restricted_until`, `suspended_until`, `last_violation_at`, `updated_at`.

### Kolom Peringatan pada Tabel `users`

Tabel `users` memiliki kolom `warning_points` INT NOT NULL DEFAULT 0 dan `warning_level` INT NOT NULL DEFAULT 0 untuk akumulasi poin dan level peringatan pengguna.
