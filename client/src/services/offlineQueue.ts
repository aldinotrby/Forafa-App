/**
 * Antrean retry offline untuk operasi tulis klien (issue #61).
 *
 * Operasi tulis (POST/PATCH/DELETE lewat `writeCall` di store) yang
 * gagal karena jaringan putus atau server 5xx tidak lagi hilang
 * setelah banner ditutup: operasi disimpan persisten di localStorage
 * dan dicoba ulang otomatis saat browser kembali online dan secara
 * berkala, dengan backoff eksponensial terbatas. Kegagalan validasi
 * 4xx (422/401/403/404/409 dst.) TIDAK diantrekan — mengulang isian
 * yang ditolak server hanya akan ditolak lagi; kegagalan itu tetap
 * ditampilkan sebagai banner seperti sebelumnya (PR #77).
 *
 * Keamanan penyimpanan:
 * - Token autentikasi tidak pernah ikut disimpan. Header Authorization
 *   selalu diambil segar dari sessionStorage saat pengiriman ulang,
 *   jadi antrean yang bertahan melewati tutup tab tidak membocorkan
 *   kredensial dan tidak bisa dipakai tanpa login ulang.
 * - Badan permintaan yang memuat rahasia (password, token verifikasi
 *   sekali pakai, ID token Google) tidak pernah diantrekan — lihat
 *   {@link isQueueableBody}. Operasi seperti ganti password yang
 *   gagal jaringan tetap hanya banner, pengguna mengulang manual.
 * - Setiap item mencatat pemilik sesi (`ownerId`); pengiriman ulang
 *   hanya untuk item milik pengguna yang sedang login, supaya antrean
 *   pengguna A tidak terkirim atas nama pengguna B di perangkat sama.
 *
 * Idempotensi sebisa mungkin dari sisi klien: setiap item punya id
 * klien yang stabil selama masa antreannya dan dikirim sebagai header
 * `Idempotency-Key` pada setiap percobaan (server yang mendukungnya
 * dapat menolak duplikat; server yang belum mendukung mengabaikan
 * header ini), badan permintaan tidak berubah antarpercobaan
 * (termasuk slug/id buatan klien), dan operasi berikutnya untuk
 * entitas yang sama menggantikan (koalesensi) item lama alih-alih
 * menumpuk — mis. PATCH lalu DELETE link yang sama cukup mengirim
 * DELETE-nya saja.
 */

export interface QueuedWrite {
  /** Id klien stabil item ini; dikirim sebagai Idempotency-Key. */
  id: string
  /**
   * Kunci koalesensi per entitas (mis. `interaction:<id>`). Item baru
   * dengan kunci sama menggantikan item lama. Null = tidak dikoalesensi.
   */
  dedupeKey: string | null
  /** Pemilik sesi saat operasi dibuat; hanya dikirim ulang untuk dia. */
  ownerId: string | null
  /** Label aksi untuk pesan banner, mis. "Pembuatan link". */
  action: string
  path: string
  method: string
  /** Badan JSON apa adanya, atau null untuk operasi tanpa badan. */
  body: string | null
  /** Jumlah percobaan ulang yang sudah gagal (di luar percobaan awal). */
  attempts: number
  createdAt: number
  /** Waktu (epoch ms) percobaan berikutnya boleh dilakukan. */
  nextAttemptAt: number
  /** Status HTTP kegagalan terakhir; null = jaringan putus. */
  lastStatus: number | null
}

export const WRITE_QUEUE_STORAGE_KEY = 'fa_write_queue'
/** Batas item antrean; item tertua dibuang bila penuh. */
export const MAX_QUEUED_WRITES = 50
/** Batas percobaan ulang per item sebelum dinyatakan gagal permanen. */
export const MAX_WRITE_ATTEMPTS = 8
/** Jeda percobaan ulang pertama; digandakan tiap kegagalan. */
export const WRITE_RETRY_BASE_MS = 5_000
/** Jeda maksimum antarpercobaan ulang (5 menit). */
export const WRITE_RETRY_MAX_MS = 300_000

/** Penyimpanan minimal yang dibutuhkan antrean (localStorage / fake test). */
export interface QueueStorage {
  getItem: (key: string) => string | null
  setItem: (key: string, value: string) => void
  removeItem: (key: string) => void
}

const defaultStorage = (): QueueStorage | null => {
  try {
    return typeof localStorage !== 'undefined' ? localStorage : null
  } catch {
    return null
  }
}

/**
 * True bila kegagalan layak dicoba ulang nanti: jaringan putus
 * (status null), server 5xx, atau 408/429 (timeout/rate-limit —
 * sementara, bukan penolakan isian). 4xx lain (422 validasi, 401/403
 * sesi/akses, 404, 409 konflik) permanen untuk isian yang sama.
 */
export function isRetryableWriteStatus(status: number | null): boolean {
  if (status === null) return true
  if (status === 408 || status === 429) return true
  return status >= 500
}

const SENSITIVE_BODY_KEYS = [
  'password',
  'current_password',
  'verification_token',
  'email_verification_token',
  'id_token',
  'credential',
  'access_token',
  'token',
]

/**
 * True bila badan permintaan aman disimpan persisten. Badan yang
 * memuat rahasia (password/token, termasuk bersarang mis.
 * `verification.id_token`) tidak boleh masuk localStorage; badan
 * non-JSON juga ditolak karena tidak bisa diperiksa isinya.
 */
export function isQueueableBody(body: string | null): boolean {
  if (body === null) return true
  let parsed: unknown
  try {
    parsed = JSON.parse(body)
  } catch {
    return false
  }
  const scan = (value: unknown): boolean => {
    if (!value || typeof value !== 'object') return true
    if (Array.isArray(value)) return value.every(scan)
    return Object.entries(value as Record<string, unknown>).every(
      ([key, v]) => !SENSITIVE_BODY_KEYS.includes(key.toLowerCase()) && scan(v),
    )
  }
  return scan(parsed)
}

/** Jeda sebelum percobaan ulang ke-`attempts + 1` (backoff terbatas). */
export function writeRetryDelayMs(attempts: number): number {
  const exp = Math.max(0, Math.floor(attempts) || 0)
  return Math.min(WRITE_RETRY_BASE_MS * 2 ** exp, WRITE_RETRY_MAX_MS)
}

const isQueuedWrite = (value: unknown): value is QueuedWrite => {
  if (!value || typeof value !== 'object') return false
  const v = value as Record<string, unknown>
  return (
    typeof v.id === 'string' &&
    typeof v.action === 'string' &&
    typeof v.path === 'string' &&
    typeof v.method === 'string' &&
    (v.body === null || typeof v.body === 'string') &&
    typeof v.attempts === 'number' &&
    typeof v.nextAttemptAt === 'number'
  )
}

/** Muat antrean dari penyimpanan; data rusak diperlakukan kosong. */
export function loadWriteQueue(storage: QueueStorage | null = defaultStorage()): QueuedWrite[] {
  if (!storage) return []
  try {
    const raw = storage.getItem(WRITE_QUEUE_STORAGE_KEY)
    if (!raw) return []
    const parsed: unknown = JSON.parse(raw)
    if (!Array.isArray(parsed)) return []
    return parsed.filter(isQueuedWrite).slice(0, MAX_QUEUED_WRITES)
  } catch {
    return []
  }
}

/** Simpan antrean; antrean kosong menghapus kuncinya sekalian. */
export function saveWriteQueue(
  queue: readonly QueuedWrite[],
  storage: QueueStorage | null = defaultStorage(),
): void {
  if (!storage) return
  try {
    if (queue.length === 0) storage.removeItem(WRITE_QUEUE_STORAGE_KEY)
    else storage.setItem(WRITE_QUEUE_STORAGE_KEY, JSON.stringify(queue.slice(0, MAX_QUEUED_WRITES)))
  } catch {
    // Penyimpanan penuh/tidak tersedia: antrean sesi ini tetap jalan
    // dari memori pemanggil, hanya tidak bertahan melewati reload.
  }
}

export interface EnqueueWriteInput {
  action: string
  path: string
  method: string
  body?: string | null
  ownerId?: string | null
  dedupeKey?: string | null
  /** Status kegagalan yang memicu pengantrean; null = jaringan putus. */
  lastStatus?: number | null
}

/**
 * Tambahkan operasi gagal ke antrean (fungsi murni: antrean baru
 * dikembalikan, masukan tidak diubah). Mengembalikan null bila operasi
 * tidak layak diantrekan (metode baca, atau badan memuat rahasia).
 * Item dengan `dedupeKey` sama digantikan isinya tetapi id klien dan
 * jumlah percobaannya dipertahankan, supaya Idempotency-Key stabil
 * dan backoff tidak direset oleh edit beruntun saat offline.
 */
export function enqueueWrite(
  queue: readonly QueuedWrite[],
  input: EnqueueWriteInput,
  now: number = Date.now(),
  makeId: () => string = () => Math.random().toString(36).slice(2, 10),
): QueuedWrite[] | null {
  const method = input.method.toUpperCase()
  if (method === 'GET' || method === 'HEAD') return null
  const body = input.body ?? null
  if (!isQueueableBody(body)) return null
  const dedupeKey = input.dedupeKey ?? null
  const existing = dedupeKey ? queue.find((q) => q.dedupeKey === dedupeKey) : undefined
  const item: QueuedWrite = {
    id: existing?.id ?? makeId(),
    dedupeKey,
    ownerId: input.ownerId ?? null,
    action: input.action,
    path: input.path,
    method,
    body,
    attempts: existing?.attempts ?? 0,
    createdAt: existing?.createdAt ?? now,
    nextAttemptAt: now + writeRetryDelayMs(existing?.attempts ?? 0),
    lastStatus: input.lastStatus ?? null,
  }
  const rest = existing ? queue.filter((q) => q.id !== existing.id) : [...queue]
  return [...rest, item].slice(-MAX_QUEUED_WRITES)
}

/** Hasil satu pengiriman: status + badan JSON, atau null bila jaringan putus. */
export type WriteSendResult = { status: number; body: unknown } | null
export type WriteSender = (item: QueuedWrite) => Promise<WriteSendResult>

export interface DroppedWrite {
  item: QueuedWrite
  /** Status penolakan terakhir; null = jaringan putus. */
  status: number | null
  body: unknown
  /** 'permanent' = ditolak 4xx; 'exhausted' = percobaan habis. */
  reason: 'permanent' | 'exhausted'
}

export interface ProcessQueueResult {
  queue: QueuedWrite[]
  /** Jumlah item yang berhasil terkirim pada putaran ini. */
  sent: number
  /** Item yang dibuang permanen — pemanggil menampilkan banner-nya. */
  dropped: DroppedWrite[]
}

/**
 * Satu putaran pengiriman ulang: item milik `ownerId` yang sudah
 * jatuh tempo dikirim berurutan (urutan operasi pengguna dipertahankan,
 * mis. buat link sebelum editnya). Item belum jatuh tempo dan item
 * milik pengguna lain dibiarkan. Kegagalan retryable menjadwalkan
 * ulang dengan backoff sampai {@link MAX_WRITE_ATTEMPTS}; kegagalan
 * 4xx membuang item seketika. Antrean hasil TIDAK disimpan di sini —
 * pemanggil menyimpannya lewat {@link saveWriteQueue} supaya fungsi
 * ini murni dan mudah diuji.
 */
export async function processWriteQueue(
  queue: readonly QueuedWrite[],
  ownerId: string | null,
  send: WriteSender,
  now: number = Date.now(),
): Promise<ProcessQueueResult> {
  const remaining: QueuedWrite[] = []
  const dropped: DroppedWrite[] = []
  let sent = 0
  for (const item of queue) {
    if (item.ownerId !== ownerId || item.nextAttemptAt > now) {
      remaining.push(item)
      continue
    }
    let result: WriteSendResult
    try {
      result = await send(item)
    } catch {
      result = null
    }
    const status = result ? result.status : null
    if (status !== null && status >= 200 && status < 300) {
      sent += 1
      continue
    }
    if (!isRetryableWriteStatus(status)) {
      dropped.push({ item, status, body: result?.body ?? null, reason: 'permanent' })
      continue
    }
    const attempts = item.attempts + 1
    if (attempts >= MAX_WRITE_ATTEMPTS) {
      dropped.push({ item, status, body: result?.body ?? null, reason: 'exhausted' })
      continue
    }
    remaining.push({
      ...item,
      attempts,
      lastStatus: status,
      nextAttemptAt: now + writeRetryDelayMs(attempts),
    })
  }
  return { queue: remaining, sent, dropped }
}

/** Jumlah item antrean milik pengguna ini (untuk indikator UI). */
export function pendingWriteCount(queue: readonly QueuedWrite[], ownerId: string | null): number {
  return queue.filter((q) => q.ownerId === ownerId).length
}
