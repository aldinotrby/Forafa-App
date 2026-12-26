import type { Kind } from './store'

/**
 * Query server-side daftar interaksi + pemetaan galat operasi tulis.
 *
 * Kontrak backend (server/src/controllers/InteractionController.php
 * `list()`): GET /interactions menerima `search` (judul/deskripsi/slug),
 * `kind` (vote|feedback|anon), `active` (1|0), `page` (>=1) dan
 * `limit`, urut created_at DESC. Dengan `page`, server
 * mengembalikan envelope { data, pagination: { page, limit, total,
 * total_pages, has_next, has_prev } } (server/src/utils/Pagination.php),
 * jadi total halaman yang ditampilkan UI adalah angka COUNT(*) server,
 * bukan karangan klien. Kontrak yang sama berlaku untuk
 * GET /interactions/{id}/responses (InteractionController::getResponses)
 * dan GET /responses/mine (ResponseController::mine).
 *
 * Klien tidak lagi menarik data dengan satu permintaan ber-limit raksasa:
 * muat awal mengikuti paginasi server halaman demi halaman dengan ukuran
 * halaman wajar (lihat konstanta di bawah), dan respons per link dimuat
 * paralel dengan konkurensi terbatas, bukan berurutan satu per satu.
 *
 * Galat backend berbentuk `{ detail: string }`
 * (server/src/utils/Response.php `ApiResponse::error`), mis. 422 untuk
 * input tidak valid. Bentuk lain (`message`/`error`) tetap dibaca
 * supaya pesan server tidak hilang bila kontrak berubah.
 */

export interface InteractionsQuery {
  search?: string
  kind?: Kind | null
  /** true = hanya aktif, false = hanya nonaktif, null/undefined = semua. */
  active?: boolean | null
  limit: number
  /** Halaman 1-based untuk mode paginasi server. */
  page: number
}

/**
 * Ukuran halaman muat awal daftar interaksi pemilik (untuk detail &
 * notifikasi). Daftar workspace sendiri memakai query per halaman
 * tampilan (6 baris); muat awal ini mengikuti total_pages server
 * sampai habis, jadi ukuran halaman tidak membatasi jumlah data.
 */
export const INITIAL_INTERACTIONS_PAGE_SIZE = 50
/** Ukuran halaman respons per link dan riwayat pengisi. */
export const RESPONSES_PAGE_SIZE = 50
/**
 * Batas permintaan respons per link yang berjalan bersamaan. Paralel
 * supaya total waktu muat tidak lagi sebanding jumlah link (N+1
 * berurutan), tetapi dibatasi supaya tidak membanjiri backend.
 */
export const RESPONSE_LOAD_CONCURRENCY = 5
/**
 * Pengaman jumlah halaman yang diikuti muat awal (50 × 40 = 2000
 * baris). Melindungi dari metadata paginasi server yang rusak
 * (total_pages raksasa) yang membuat klien meminta halaman tanpa
 * henti; data selebihnya tetap bisa dijangkau lewat pencarian/
 * paginasi daftar server-side.
 */
export const MAX_LOAD_PAGES = 40
/** Limit terbesar yang pernah diminta klien dalam satu permintaan. */
export const MAX_CLIENT_LIMIT = 100

const clampLimit = (limit: number): number =>
  Math.max(1, Math.min(MAX_CLIENT_LIMIT, Math.floor(limit) || 1))
const clampPage = (page: number): number => Math.max(1, Math.floor(page) || 1)

/** Bangun path GET /interactions dengan parameter yang didukung server saja. */
export function buildInteractionsPath(q: InteractionsQuery): string {
  const params = new URLSearchParams()
  const search = q.search?.trim()
  if (search) params.set('search', search)
  if (q.kind) params.set('kind', q.kind)
  if (q.active === true) params.set('active', '1')
  else if (q.active === false) params.set('active', '0')
  params.set('limit', String(clampLimit(q.limit)))
  params.set('page', String(clampPage(q.page)))
  return `/interactions?${params.toString()}`
}

/** Path satu halaman respons sebuah link (mode page, envelope server). */
export function buildInteractionResponsesPath(interactionId: string, page: number, limit: number = RESPONSES_PAGE_SIZE): string {
  const params = new URLSearchParams()
  params.set('limit', String(clampLimit(limit)))
  params.set('page', String(clampPage(page)))
  return `/interactions/${encodeURIComponent(interactionId)}/responses?${params.toString()}`
}

/** Path satu halaman riwayat pengisi milik akun login (mode page). */
export function buildMyResponsesPath(page: number, limit: number = RESPONSES_PAGE_SIZE): string {
  const params = new URLSearchParams()
  params.set('limit', String(clampLimit(limit)))
  params.set('page', String(clampPage(page)))
  return `/responses/mine?${params.toString()}`
}

/** Ambil pesan galat dari badan JSON backend, bila ada. */
export function apiErrorDetail(body: unknown): string | null {
  if (!body || typeof body !== 'object') return null
  const b = body as Record<string, unknown>
  for (const key of ['detail', 'message', 'error']) {
    const v = b[key]
    if (typeof v === 'string' && v.trim()) return v.trim()
  }
  return null
}

/**
 * Pesan yang ditampilkan ke pengguna saat operasi tulis gagal di
 * server. `status` null berarti fetch gagal total (jaringan putus /
 * server tidak terjangkau). Pesan server (mis. alasan 422) selalu
 * diteruskan apa adanya; 502/503/5xx dijelaskan sebagai gangguan
 * server, bukan kesalahan isian pengguna.
 */
export function writeErrorMessage(action: string, status: number | null, body: unknown): string {
  const detail = apiErrorDetail(body)
  if (status === null) {
    return `${action} belum tersimpan di server: server tidak terjangkau. Periksa koneksi internet Anda, lalu coba lagi. Data lokal di perangkat ini tidak hilang.`
  }
  if (status === 422) {
    return `${action} ditolak server: ${detail ?? 'isian tidak valid (HTTP 422). Periksa kembali isian Anda.'}`
  }
  if (status === 401 || status === 403) {
    return `${action} belum tersimpan di server: sesi server berakhir atau akses ditolak (HTTP ${status}). Login ulang, lalu coba lagi.${detail ? ` (${detail})` : ''}`
  }
  if (status === 502 || status === 503) {
    return `${action} belum tersimpan di server: server sedang gangguan (HTTP ${status}). Coba lagi beberapa saat.${detail ? ` (${detail})` : ''}`
  }
  if (status >= 500) {
    return `${action} belum tersimpan di server: server bermasalah (HTTP ${status}). Coba lagi beberapa saat.${detail ? ` (${detail})` : ''}`
  }
  return `${action} ditolak server (HTTP ${status})${detail ? `: ${detail}` : '. Coba lagi beberapa saat.'}`
}

/**
 * Galat tulis hanya ditampilkan bila memang ada sesi server (token
 * backend). Tanpa token aplikasi berjalan lokal/demo secara sah —
 * menampilkan galat 401 untuk setiap simpan lokal hanya membingungkan.
 */
export function shouldSurfaceWriteError(hasServerToken: boolean): boolean {
  return hasServerToken
}

export interface KindStats {
  interactions: number
  responses: number
}

export type UserStats = Record<Kind, KindStats>

const KINDS: Kind[] = ['vote', 'feedback', 'anon']

/**
 * Petakan GET /analytics/user-stats (AnalyticsController::userStats):
 * agregat seluruh interaksi milik pengguna per jenis, supaya statistik
 * dasbor tidak ikut menyusut mengikuti satu halaman daftar.
 */
export function parseUserStats(body: unknown): UserStats | null {
  if (!body || typeof body !== 'object') return null
  const byKind = (body as Record<string, unknown>).by_kind
  if (!byKind || typeof byKind !== 'object') return null
  const out = {} as UserStats
  for (const k of KINDS) {
    const row = (byKind as Record<string, unknown>)[k]
    if (!row || typeof row !== 'object') return null
    const r = row as Record<string, unknown>
    const interactions = Number(r.total_interactions)
    const responses = Number(r.total_responses)
    if (!Number.isFinite(interactions) || !Number.isFinite(responses)) return null
    out[k] = { interactions, responses }
  }
  return out
}

export interface InteractionsPage<T> {
  rows: T[]
  total: number
  totalPages: number
  hasNext: boolean
}

/** Petakan envelope paginasi server { data, pagination } (mode page). */
export function parsePageEnvelope<T>(body: unknown): InteractionsPage<T> | null {
  if (!body || typeof body !== 'object') return null
  const b = body as Record<string, unknown>
  if (!Array.isArray(b.data)) return null
  const pg = (b.pagination ?? {}) as Record<string, unknown>
  const total = Number(pg.total)
  const totalPages = Number(pg.total_pages)
  return {
    rows: b.data as T[],
    total: Number.isFinite(total) ? total : (b.data as unknown[]).length,
    totalPages: Number.isFinite(totalPages) ? totalPages : 1,
    hasNext: pg.has_next === true,
  }
}

/** Alias khusus daftar interaksi dari {@link parsePageEnvelope}. */
export function parseInteractionsPage<T>(body: unknown): InteractionsPage<T> | null {
  return parsePageEnvelope<T>(body)
}

/**
 * Petakan item dengan konkurensi terbatas: paling banyak `concurrency`
 * panggilan `fn` berjalan bersamaan, urutan hasil mengikuti urutan
 * masukan (bukan urutan selesai), supaya penggabungan per id di store
 * deterministik. Galat satu item diteruskan ke pemanggil — pemanggil
 * yang memutuskan item gagal diperlakukan sebagai kosong.
 */
export async function mapWithConcurrency<T, R>(
  items: readonly T[],
  concurrency: number,
  fn: (item: T, index: number) => Promise<R>,
): Promise<R[]> {
  const results = new Array<R>(items.length)
  const workerCount = Math.max(1, Math.min(Math.floor(concurrency) || 1, items.length))
  let next = 0
  const worker = async (): Promise<void> => {
    while (next < items.length) {
      const index = next
      next += 1
      results[index] = await fn(items[index], index)
    }
  }
  await Promise.all(Array.from({ length: workerCount }, () => worker()))
  return results
}

/**
 * Ikuti paginasi server sampai halaman terakhir: halaman pertama
 * menentukan `total_pages` dari COUNT(*) server, halaman berikutnya
 * diminta (paralel terbatas bila `concurrency` > 1) dan barisnya
 * digabung berurutan halaman. Mengembalikan null hanya bila halaman
 * pertama gagal — pemanggil memperlakukannya sebagai "server belum
 * terjangkau" dan mencoba lagi. Kegagalan halaman lanjutan tidak
 * membuang baris yang sudah didapat: hasil parsial tetap dipakai dan
 * kekurangan datanya tertutup muat berikutnya / query daftar.
 * Jumlah halaman dibatasi {@link MAX_LOAD_PAGES} sebagai pengaman.
 */
export async function fetchAllPages<T>(
  fetchPage: (page: number) => Promise<InteractionsPage<T> | null>,
  concurrency = 1,
): Promise<T[] | null> {
  const first = await fetchPage(1)
  if (!first) return null
  const totalPages = Math.max(1, Math.min(Math.floor(first.totalPages) || 1, MAX_LOAD_PAGES))
  if (totalPages === 1 || !first.hasNext) return [...first.rows]
  const restPages = Array.from({ length: totalPages - 1 }, (_, i) => i + 2)
  const rest = await mapWithConcurrency(restPages, concurrency, async (page) => {
    const parsed = await fetchPage(page).catch(() => null)
    return parsed ? parsed.rows : []
  })
  return [...first.rows, ...rest.flat()]
}
