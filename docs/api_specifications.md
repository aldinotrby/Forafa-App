# Spesifikasi RESTful API Forafa-App

Dokumen kontrak API final Forafa-App v1.0.0, tanggung jawab Peran 2 (Backend & Database Engineer).

## Konvensi Umum

- Base URL produksi: `https://forafa-api.vercel.app/api/v1` (backend mandiri Vercel PHP serverless + TiDB; frontend `forafa.vercel.app` meneruskan `/api` ke alamat ini)
- Base URL lokal: `http://localhost:8000/api/v1`
- Format data: JSON UTF-8, kecuali ekspor CSV (`text/csv`).
- Endpoint terlindungi mewajibkan header `Authorization: Bearer <JWT>` dan sesi server-side yang masih aktif.
- Galat dikembalikan sebagai `{ "detail": "pesan" }` dengan kode HTTP 400/401/403/404/409/422/429 sesuai penyebabnya.

## Daftar Endpoint

| Modul | Endpoint | Akses | Keterangan |
| --- | --- | --- | --- |
| Health check | GET /api/v1 | Publik | Status layanan dan versi API |
| Autentikasi | POST /api/v1/auth/register | Publik | Registrasi, peran selalu dipaksa User di server |
| Autentikasi | POST /api/v1/auth/login | Publik | Login dan penerbitan JWT beserta sesi |
| Autentikasi | POST /api/v1/auth/google | Publik | Tukar ID token Google yang diverifikasi server menjadi JWT |
| Autentikasi | POST /api/v1/auth/logout | Bearer | Pencabutan sesi |
| Autentikasi | POST /api/v1/auth/email-otp/send | Publik | Kirim kode OTP pendaftaran |
| Autentikasi | POST /api/v1/auth/email-otp/verify | Publik | Verifikasi kode OTP |
| Autentikasi | GET /api/v1/auth/me | Bearer | Profil pengguna yang sedang login |
| Autentikasi | GET /api/v1/auth/session | Bearer | Validasi sesi |
| Pengguna | GET /api/v1/users | Bearer/Admin | Daftar pengguna dengan pencarian dan paginasi |
| Pengguna | POST /api/v1/users | Admin | Membuat pengguna |
| Pengguna | GET /api/v1/users/{id} | Bearer/Admin | Detail pengguna |
| Pengguna | PATCH /api/v1/users/{id} | Bearer/Admin | Memperbarui pengguna atau profil |
| Pengguna | DELETE /api/v1/users/{id} | Admin | Menghapus pengguna |
| Interaksi | GET /api/v1/interactions | Bearer | Daftar interaksi, pencarian, filter kind/active, paginasi page/limit |
| Interaksi | POST /api/v1/interactions | Bearer | Membuat formulir interaksi |
| Interaksi | GET /api/v1/interactions/{id} | Bearer | Detail interaksi |
| Interaksi | PATCH /api/v1/interactions/{id} | Bearer | Memperbarui interaksi milik sendiri |
| Interaksi | DELETE /api/v1/interactions/{id} | Bearer | Menghapus interaksi |
| Interaksi | GET /api/v1/interactions/{id}/responses | Bearer | Respons pada satu interaksi, berpaginasi |
| Pertanyaan | GET /api/v1/interactions/{id}/questions | Bearer | Daftar pertanyaan voting |
| Pertanyaan | POST /api/v1/interactions/{id}/questions | Bearer | Menambah pertanyaan voting |
| Pertanyaan | POST /api/v1/interactions/{id}/questions/reorder | Bearer | Mengurutkan ulang pertanyaan |
| Pertanyaan | GET /api/v1/interactions/{id}/questions/{qid} | Bearer | Detail pertanyaan |
| Pertanyaan | PATCH /api/v1/interactions/{id}/questions/{qid} | Bearer | Memperbarui pertanyaan |
| Pertanyaan | DELETE /api/v1/interactions/{id}/questions/{qid} | Bearer | Menghapus pertanyaan |
| Rekomendasi | GET /api/v1/interactions/{id}/recommendation/rules | Bearer | Daftar aturan rekomendasi |
| Rekomendasi | POST /api/v1/interactions/{id}/recommendation/rules | Bearer | Membuat aturan rekomendasi |
| Rekomendasi | PATCH /api/v1/interactions/{id}/recommendation/rules/{rid} | Bearer | Memperbarui aturan |
| Rekomendasi | DELETE /api/v1/interactions/{id}/recommendation/rules/{rid} | Bearer | Menghapus aturan |
| Rekomendasi | GET /api/v1/interactions/{id}/recommendation/results | Bearer | Hasil rekomendasi |
| Respons | GET /api/v1/responses | Bearer | Daftar respons, filter kind/status/identity_status, paginasi |
| Respons | GET /api/v1/responses/mine | Bearer | Respons yang pernah dikirim pengguna login |
| Respons | GET /api/v1/responses/export/csv | Bearer | Ekspor respons ke CSV |
| Respons | PATCH /api/v1/responses/{id} | Bearer | Memperbarui status atau balasan respons |
| Respons | DELETE /api/v1/responses/{id} | Bearer | Menghapus respons |
| Publik | GET /api/v1/public/{slug} | Publik | Detail formulir publik berdasarkan slug |
| Publik | POST /api/v1/public/{slug}/submit | Publik/Bearer | Mengirim respons; identitas Google atau sesi diverifikasi server |
| Identitas | GET /api/v1/identity-reviews | Bearer/Admin | Daftar kasus pemeriksaan identitas |
| Identitas | GET /api/v1/interactions/{id}/identity-reviews | Bearer/Admin | Kasus identitas pada satu interaksi |
| Identitas | GET /api/v1/identity-reviews/{id} | Bearer/Admin | Detail kasus identitas |
| Identitas | PATCH /api/v1/identity-reviews/{id}/resolve | Bearer/Admin | Menyelesaikan kasus identitas |
| Notifikasi | GET /api/v1/notifications | Bearer | Daftar notifikasi pribadi |
| Notifikasi | GET /api/v1/notifications/unread-count | Bearer | Jumlah notifikasi belum dibaca |
| Notifikasi | POST /api/v1/notifications/read-all | Bearer | Menandai semua notifikasi terbaca |
| Notifikasi | POST /api/v1/notifications/{id}/read | Bearer | Menandai satu notifikasi terbaca |
| Media | POST /api/v1/media/sign | Bearer | Tanda tangan unggahan Cloudinary dari server |
| Media | DELETE /api/v1/media | Bearer | Menghapus media Cloudinary |
| Analitik | GET /api/v1/analytics/overview | Admin | Statistik keseluruhan dengan COUNT/GROUP BY di SQL |
| Analitik | GET /api/v1/analytics/user-stats | Bearer | Statistik milik pengguna login |
| Peringatan | GET /api/v1/warnings/me | Bearer | Peringatan milik pengguna login |
| Peringatan | GET /api/v1/warnings/users/{id} | Bearer/Admin | Ringkasan peringatan pengguna |
| Peringatan | GET /api/v1/warnings | Admin | Daftar peringatan |
| Peringatan | POST /api/v1/warnings | Admin | Menerbitkan peringatan |
| Peringatan | PATCH /api/v1/warnings/{id}/resolve | Admin | Menyelesaikan peringatan |
| Kebijakan | GET /api/v1/policy | Publik | Kebijakan platform dan batas input |
| Kebijakan | GET /api/v1/policy/violations | Admin | Catatan pelanggaran kebijakan |

## Contoh Paginasi Server-Side

Permintaan:

```http
GET /api/v1/interactions?search=vote&kind=vote&active=1&page=1&limit=10
Authorization: Bearer <token>
```

Respons:

```json
{
  "data": [{ "id": "i_xxxxxxxx", "kind": "vote", "title": "Contoh Voting" }],
  "pagination": {
    "page": 1,
    "limit": 10,
    "total": 1,
    "total_pages": 1,
    "has_next": false,
    "has_prev": false
  }
}
```

Contoh di atas adalah contoh bentuk respons, bukan data produksi.
Tanpa parameter `page`, respons daftar tetap berupa array polos agar
klien lama tidak pecah.

## Contoh Health Check

```http
GET /api/v1
```

```json
{
  "status": "ok",
  "service": "Forafa-App Backend API",
  "technology": "PHP Native + MySQL",
  "version": "1.0.0",
  "timestamp": "2026-12-26T05:06:54Z"
}
```

Nilai `timestamp` berubah setiap pemanggilan.

## Contoh Endpoint Utama

Contoh berikut adalah contoh bentuk permintaan/respons, bukan data
produksi. Token ditulis sebagai `<token>`, bukan nilai asli.

### Login

```http
POST /api/v1/auth/login
Content-Type: application/json

{ "id": "forafa", "password": "<kata-sandi>" }
```

```json
{
  "token": "<token>",
  "user": { "id": "u_xxxxxxxx", "username": "forafa", "role": "User" }
}
```

### Membuat Interaksi

```http
POST /api/v1/interactions
Authorization: Bearer <token>
Content-Type: application/json

{ "kind": "vote", "title": "Contoh Voting", "description": "Pilih satu" }
```

```json
{ "id": "i_xxxxxxxx", "kind": "vote", "title": "Contoh Voting", "slug": "contoh-voting" }
```

### Formulir Publik

```http
GET /api/v1/public/contoh-voting
```

```json
{ "slug": "contoh-voting", "kind": "vote", "title": "Contoh Voting", "is_open": true }
```

### Mengirim Respons Publik

```http
POST /api/v1/public/contoh-voting/submit
Content-Type: application/json

{ "verification": { "id_token": "<id-token-google>" }, "answers": [] }
```

```json
{ "detail": "Respons terkirim" }
```

Voting tanpa identitas Google terverifikasi atau sesi Bearer ditolak
`422`; suara ganda dari identitas yang sama ditolak `409`.

### Statistik Pengguna

```http
GET /api/v1/analytics/user-stats
Authorization: Bearer <token>
```

```json
{ "interactions": 6, "responses": 18, "by_kind": { "vote": 2, "feedback": 1, "anon": 3 } }
```

### Tanda Tangan Unggahan Media

```http
POST /api/v1/media/sign
Authorization: Bearer <token>
Content-Type: application/json

{ "type": "banner", "mime_type": "image/png", "size": 1024 }
```

```json
{ "cloud_name": "<cloud-name>", "signature": "<tanda-tangan>", "timestamp": 0 }
```

Tanpa token endpoint ini menjawab `401`; tipe atau MIME di luar
JPG/PNG/WebP (maksimal 5 MB) ditolak `422`.

### Galat

```json
{ "detail": "Pesan galat yang dapat ditampilkan ke pengguna" }
```

## Catatan Keamanan

- Peran akun hasil registrasi selalu dipaksa `User` di server.
- ID token Google diverifikasi di server sebelum JWT diterbitkan.
- Identitas pengisi publik diputuskan dari token Google atau sesi Bearer
  yang terverifikasi, bukan dari klaim klien.
- Kata kunci pencarian meng-escape wildcard `%`, `_`, dan `!`.

