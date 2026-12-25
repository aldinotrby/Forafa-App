import type { Kind } from './store'

/**
 * Query server-side daftar interaksi + pemetaan galat operasi tulis.
 *
 * Kontrak backend (server/src/controllers/InteractionController.php
 * `list()`): GET /interactions menerima `search` (judul/deskripsi/slug),
 * `kind` (vote|feedback|anon), `active` (1|0), `page` (>=1) dan
 * `limit` (1..500), urut created_at DESC. Dengan `page`, server
 * mengembalikan envelope { data, pagination: { page, limit, total,
 * total_pages, has_next, has_prev } } (server/src/utils/Pagination.php),
 * jadi total halaman yang ditampilkan UI adalah angka COUNT(*) server,
 * bukan karangan klien.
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

/** Bangun path GET /interactions dengan parameter yang didukung server saja. */
export function buildInteractionsPath(q: InteractionsQuery): string {
  const params = new URLSearchParams()
  const search = q.search?.trim()
  if (search) params.set('search', search)
  if (q.kind) params.set('kind', q.kind)
  if (q.active === true) params.set('active', '1')
  else if (q.active === false) params.set('active', '0')
  params.set('limit', String(Math.max(1, Math.min(500, Math.floor(q.limit) || 1))))
  params.set('page', String(Math.max(1, Math.floor(q.page) || 1)))
  return `/interactions?${params.toString()}`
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
export function parseInteractionsPage<T>(body: unknown): InteractionsPage<T> | null {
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
