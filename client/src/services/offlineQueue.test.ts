import { describe, expect, it } from 'vitest'
import {
  enqueueWrite,
  isQueueableBody,
  isRetryableWriteStatus,
  loadWriteQueue,
  MAX_WRITE_ATTEMPTS,
  pendingWriteCount,
  processWriteQueue,
  saveWriteQueue,
  WRITE_QUEUE_STORAGE_KEY,
  WRITE_RETRY_BASE_MS,
  WRITE_RETRY_MAX_MS,
  writeRetryDelayMs,
  type QueueStorage,
  type QueuedWrite,
} from './offlineQueue'

const fakeStorage = (): QueueStorage & { data: Map<string, string> } => {
  const data = new Map<string, string>()
  return {
    data,
    getItem: (k) => data.get(k) ?? null,
    setItem: (k, v) => void data.set(k, v),
    removeItem: (k) => void data.delete(k),
  }
}

const input = {
  action: 'Pembuatan link',
  path: '/interactions',
  method: 'POST',
  body: JSON.stringify({ title: 'Pilih ketua', slug: 'pilih-ketua-abc' }),
  ownerId: 'u2',
  dedupeKey: 'interaction-create:pilih-ketua-abc',
}

describe('isRetryableWriteStatus', () => {
  it('UT-69: jaringan putus dan 5xx diantrekan, 4xx validasi/sesi/konflik tidak', () => {
    expect(isRetryableWriteStatus(null)).toBe(true)
    expect(isRetryableWriteStatus(500)).toBe(true)
    expect(isRetryableWriteStatus(502)).toBe(true)
    expect(isRetryableWriteStatus(503)).toBe(true)
    expect(isRetryableWriteStatus(408)).toBe(true)
    expect(isRetryableWriteStatus(429)).toBe(true)
    expect(isRetryableWriteStatus(422)).toBe(false)
    expect(isRetryableWriteStatus(401)).toBe(false)
    expect(isRetryableWriteStatus(403)).toBe(false)
    expect(isRetryableWriteStatus(404)).toBe(false)
    expect(isRetryableWriteStatus(409)).toBe(false)
  })
})

describe('enqueueWrite + persistensi', () => {
  it('UT-70: operasi gagal jaringan tersimpan persisten tanpa token, bisa dimuat lagi', () => {
    const storage = fakeStorage()
    const queue = enqueueWrite([], { ...input, lastStatus: null }, 1_000, () => 'id-1')
    expect(queue).not.toBeNull()
    saveWriteQueue(queue ?? [], storage)
    const raw = storage.data.get(WRITE_QUEUE_STORAGE_KEY) ?? ''
    expect(raw).not.toContain('Bearer')
    expect(raw).not.toContain('fa_token')
    const loaded = loadWriteQueue(storage)
    expect(loaded).toHaveLength(1)
    expect(loaded[0]).toMatchObject({
      id: 'id-1',
      action: 'Pembuatan link',
      path: '/interactions',
      method: 'POST',
      ownerId: 'u2',
      attempts: 0,
      nextAttemptAt: 1_000 + WRITE_RETRY_BASE_MS,
    })
    expect(pendingWriteCount(loaded, 'u2')).toBe(1)
    expect(pendingWriteCount(loaded, 'pengguna-lain')).toBe(0)
    // Antrean kosong menghapus kunci penyimpanan.
    saveWriteQueue([], storage)
    expect(storage.data.has(WRITE_QUEUE_STORAGE_KEY)).toBe(false)
    expect(loadWriteQueue(storage)).toEqual([])
  })

  it('UT-71: badan memuat password/token tidak pernah diantrekan', () => {
    expect(isQueueableBody(JSON.stringify({ password: 'x', current_password: 'y' }))).toBe(false)
    expect(isQueueableBody(JSON.stringify({ email: 'a@b.id', email_verification_token: 't' }))).toBe(false)
    expect(isQueueableBody(JSON.stringify({ verification: { type: 'google', id_token: 't' } }))).toBe(false)
    expect(isQueueableBody('bukan json')).toBe(false)
    expect(isQueueableBody(null)).toBe(true)
    expect(isQueueableBody(JSON.stringify({ title: 'Halo' }))).toBe(true)
    expect(enqueueWrite([], { ...input, body: JSON.stringify({ password: 'rahasia' }) })).toBeNull()
    expect(enqueueWrite([], { ...input, method: 'GET', body: null })).toBeNull()
  })

  it('UT-72: operasi berikutnya untuk entitas sama menggantikan item lama, id klien tetap', () => {
    const first = enqueueWrite([], input, 1_000, () => 'id-tetap') ?? []
    const second =
      enqueueWrite(
        first,
        { ...input, action: 'Penghapusan link', path: '/interactions/i9', method: 'DELETE', body: null, dedupeKey: 'interaction:i9' },
        2_000,
        () => 'id-baru',
      ) ?? []
    expect(second).toHaveLength(2)
    const coalesced =
      enqueueWrite(
        second,
        { ...input, action: 'Penyimpanan perubahan link', path: '/interactions/i9', method: 'PATCH', body: JSON.stringify({ title: 'Baru' }), dedupeKey: 'interaction:i9' },
        3_000,
        () => 'id-lain',
      ) ?? []
    expect(coalesced).toHaveLength(2)
    const item = coalesced.find((q) => q.dedupeKey === 'interaction:i9')
    expect(item?.method).toBe('PATCH')
    expect(item?.id).toBe('id-baru')
  })

  it('UT-73: data antrean rusak di penyimpanan diperlakukan kosong', () => {
    const storage = fakeStorage()
    storage.setItem(WRITE_QUEUE_STORAGE_KEY, '{rusak')
    expect(loadWriteQueue(storage)).toEqual([])
    storage.setItem(WRITE_QUEUE_STORAGE_KEY, JSON.stringify([{ bukan: 'item' }, 42]))
    expect(loadWriteQueue(storage)).toEqual([])
  })
})

describe('processWriteQueue', () => {
  const due = (patch: Partial<QueuedWrite> = {}): QueuedWrite => ({
    id: 'id-1',
    dedupeKey: null,
    ownerId: 'u2',
    action: 'Pembuatan link',
    path: '/interactions',
    method: 'POST',
    body: input.body,
    attempts: 0,
    createdAt: 0,
    nextAttemptAt: 0,
    lastStatus: null,
    ...patch,
  })

  it('UT-74: sukses 2xx mengeluarkan item dari antrean', async () => {
    const seen: string[] = []
    const result = await processWriteQueue([due()], 'u2', async (item) => {
      seen.push(item.id)
      return { status: 201, body: { id: 'srv1' } }
    }, 10_000)
    expect(seen).toEqual(['id-1'])
    expect(result.sent).toBe(1)
    expect(result.queue).toEqual([])
    expect(result.dropped).toEqual([])
  })

  it('UT-75: gagal 5xx/jaringan dijadwalkan ulang dengan backoff terbatas', async () => {
    expect(writeRetryDelayMs(0)).toBe(WRITE_RETRY_BASE_MS)
    expect(writeRetryDelayMs(1)).toBe(WRITE_RETRY_BASE_MS * 2)
    expect(writeRetryDelayMs(99)).toBe(WRITE_RETRY_MAX_MS)
    const result = await processWriteQueue([due()], 'u2', async () => ({ status: 503, body: null }), 10_000)
    expect(result.sent).toBe(0)
    expect(result.dropped).toEqual([])
    expect(result.queue).toHaveLength(1)
    expect(result.queue[0].attempts).toBe(1)
    expect(result.queue[0].lastStatus).toBe(503)
    expect(result.queue[0].nextAttemptAt).toBe(10_000 + writeRetryDelayMs(1))
    // Jaringan putus (sender mengembalikan null / melempar) sama perlakuannya.
    const offline = await processWriteQueue([due()], 'u2', async () => null, 10_000)
    expect(offline.queue[0].lastStatus).toBeNull()
    const thrown = await processWriteQueue([due()], 'u2', async () => { throw new Error('putus') }, 10_000)
    expect(thrown.queue).toHaveLength(1)
  })

  it('UT-76: penolakan 4xx saat retry dibuang permanen untuk banner', async () => {
    const result = await processWriteQueue(
      [due()],
      'u2',
      async () => ({ status: 422, body: { detail: 'Slug sudah dipakai.' } }),
      10_000,
    )
    expect(result.queue).toEqual([])
    expect(result.dropped).toHaveLength(1)
    expect(result.dropped[0]).toMatchObject({ status: 422, reason: 'permanent' })
    expect(result.dropped[0].body).toEqual({ detail: 'Slug sudah dipakai.' })
  })

  it('UT-77: percobaan habis dibuang sebagai gagal permanen (exhausted)', async () => {
    const result = await processWriteQueue(
      [due({ attempts: MAX_WRITE_ATTEMPTS - 1 })],
      'u2',
      async () => null,
      10_000,
    )
    expect(result.queue).toEqual([])
    expect(result.dropped[0]).toMatchObject({ status: null, reason: 'exhausted' })
  })

  it('UT-78: item belum jatuh tempo dan milik pengguna lain tidak dikirim', async () => {
    let calls = 0
    const result = await processWriteQueue(
      [due({ id: 'belum', nextAttemptAt: 999_999 }), due({ id: 'milik-lain', ownerId: 'u3' })],
      'u2',
      async () => {
        calls += 1
        return { status: 200, body: null }
      },
      10_000,
    )
    expect(calls).toBe(0)
    expect(result.queue.map((q) => q.id)).toEqual(['belum', 'milik-lain'])
  })
})
