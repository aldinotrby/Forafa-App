import type { Interaction, Kind, Response, Status } from './store'

/**
 * Integrasi data server ke store klien (Tugas 5).
 *
 * Backend sudah menyediakan GET /interactions (search/kind/limit/skip,
 * hanya milik pengguna yang login) dan GET /interactions/{id}/responses.
 * Modul ini memetakan bentuk JSON backend ke tipe klien dan menggabungkan
 * hasilnya dengan data lokal per id. Semuanya fungsi murni supaya teruji
 * tanpa jaringan.
 *
 * Keputusan penggabungan: baris server menang atas baris lokal dengan id
 * sama, karena server adalah sumber bersama antarperangkat. Baris lokal
 * yang belum ada di server (mis. dibuat saat backend mati) tetap
 * dipertahankan, bukan dibuang diam-diam.
 */

export type DataSource = 'lokal' | 'server' | 'memuat'

const KINDS: Kind[] = ['vote', 'feedback', 'anon']
const STATUSES: Status[] = ['Baru', 'Dibaca', 'Diproses', 'Selesai']

const str = (v: unknown): string => (typeof v === 'string' ? v : '')

/**
 * Petakan satu interaksi backend. `ownerId` sengaja diambil dari akun
 * lokal yang sedang login, bukan `owner_id` server: endpoint daftar
 * hanya mengembalikan milik pemanggilnya, sedangkan id pengguna server
 * dan id lokal belum tentu sama, jadi memakai id server akan membuat
 * link sendiri hilang dari workspace.
 */
export function interactionFromApi(row: unknown, ownerId: string): Interaction | null {
  if (!row || typeof row !== 'object') return null
  const r = row as Record<string, unknown>
  const id = str(r.id)
  const kind = r.kind as Kind
  if (!id || !KINDS.includes(kind) || !str(r.title)) return null
  return {
    id,
    ownerId,
    kind,
    title: str(r.title),
    description: str(r.description),
    slug: str(r.slug),
    active: r.active !== false && r.active !== 0,
    start: str(r.start).slice(0, 10),
    end: str(r.end).slice(0, 10),
    options: Array.isArray(r.options) ? r.options.filter((o): o is string => typeof o === 'string') : [],
    createdAt: str(r.created_at) || new Date(0).toISOString(),
  }
}

export function responseFromApi(row: unknown): Response | null {
  if (!row || typeof row !== 'object') return null
  const r = row as Record<string, unknown>
  const id = str(r.id)
  const iid = str(r.iid) || str(r.interaction_id)
  if (!id || !iid) return null
  const status = STATUSES.includes(r.status as Status) ? (r.status as Status) : 'Baru'
  return {
    id,
    iid,
    ...(str(r.name) ? { name: str(r.name) } : {}),
    ...(str(r.choice) ? { choice: str(r.choice) } : {}),
    ...(str(r.message) ? { message: str(r.message) } : {}),
    ...(str(r.reply) ? { reply: str(r.reply) } : {}),
    status,
    shared: r.shared === true || r.shared === 1,
    anonymous: r.is_anonymous === true || r.is_anonymous === 1,
    at: str(r.at) || str(r.created_at) || new Date(0).toISOString(),
    fromServer: true,
  }
}

/** Gabungkan per id: server menang, baris lokal yang belum tersinkron tetap ada. */
export function mergeById<T extends { id: string }>(local: T[], server: T[]): T[] {
  const serverIds = new Set(server.map((x) => x.id))
  return [...local.filter((x) => !serverIds.has(x.id)), ...server]
}

/**
 * Mode demo hanya aktif bila diminta eksplisit: tombol di halaman login
 * (flag `fa_demo`) atau parameter `?demo=1`. Tanpa itu, kunjungan pertama
 * mulai kosong — tidak ada lagi mock data sebagai isian awal.
 */
export function demoRequested(search: string, storedFlag: string | null): boolean {
  if (storedFlag === '1') return true
  try {
    return new URLSearchParams(search).get('demo') === '1'
  } catch {
    return false
  }
}
