import { describe, expect, it } from 'vitest'
import {
  apiErrorDetail,
  buildInteractionResponsesPath,
  buildInteractionsPath,
  buildMyResponsesPath,
  fetchAllPages,
  INITIAL_INTERACTIONS_PAGE_SIZE,
  mapWithConcurrency,
  MAX_CLIENT_LIMIT,
  MAX_LOAD_PAGES,
  parseInteractionsPage,
  parseUserStats,
  RESPONSE_LOAD_CONCURRENCY,
  RESPONSES_PAGE_SIZE,
  shouldSurfaceWriteError,
  writeErrorMessage,
  type InteractionsPage,
} from './serverQuery'

describe('buildInteractionsPath', () => {
  it('UT-53: search/kind/active/page/limit terkirim sebagai query server-side', () => {
    const path = buildInteractionsPath({ search: ' posyandu ', kind: 'feedback', active: true, limit: 6, page: 3 })
    const params = new URLSearchParams(path.split('?')[1])
    expect(path.startsWith('/interactions?')).toBe(true)
    expect(params.get('search')).toBe('posyandu')
    expect(params.get('kind')).toBe('feedback')
    expect(params.get('active')).toBe('1')
    expect(params.get('limit')).toBe('6')
    expect(params.get('page')).toBe('3')
  })

  it('UT-54: filter kosong dihilangkan, active=false terkirim 0, limit/page dijepit ke batas klien', () => {
    const params = new URLSearchParams(
      buildInteractionsPath({ search: '  ', kind: null, active: false, limit: 9999, page: 0 }).split('?')[1],
    )
    expect(params.has('search')).toBe(false)
    expect(params.has('kind')).toBe(false)
    expect(params.get('active')).toBe('0')
    // Klien tidak pernah meminta limit raksasa, walau server mengizinkan
    // lebih besar: batas klien MAX_CLIENT_LIMIT yang berlaku.
    expect(params.get('limit')).toBe(String(MAX_CLIENT_LIMIT))
    expect(MAX_CLIENT_LIMIT).toBeLessThan(500)
    expect(params.get('page')).toBe('1')
  })
})

describe('writeErrorMessage', () => {
  it('UT-55: 422 meneruskan pesan detail server apa adanya', () => {
    const msg = writeErrorMessage('Pembuatan link', 422, { detail: 'Judul formulir interaksi wajib diisi.' })
    expect(msg).toContain('ditolak server')
    expect(msg).toContain('Judul formulir interaksi wajib diisi.')
  })

  it('UT-56: 502 dijelaskan sebagai gangguan server, bukan kesalahan isian', () => {
    const msg = writeErrorMessage('Penyimpanan perubahan', 502, null)
    expect(msg).toContain('gangguan')
    expect(msg).toContain('502')
  })

  it('UT-57: jaringan putus (status null) menyuruh periksa koneksi dan menegaskan data lokal aman', () => {
    const msg = writeErrorMessage('Penghapusan link', null, null)
    expect(msg).toContain('tidak terjangkau')
    expect(msg).toContain('Data lokal')
  })

  it('UT-58: 401 menyuruh login ulang; bentuk message/error tetap terbaca', () => {
    expect(writeErrorMessage('Penyimpanan profil', 401, { message: 'Token kedaluwarsa' })).toContain('Login ulang')
    expect(apiErrorDetail({ error: 'rusak' })).toBe('rusak')
    expect(apiErrorDetail({ detail: '  ' })).toBeNull()
    expect(apiErrorDetail(null)).toBeNull()
  })

  it('UT-59: galat tulis hanya ditampilkan bila ada sesi server (demo/lokal tetap senyap)', () => {
    expect(shouldSurfaceWriteError(true)).toBe(true)
    expect(shouldSurfaceWriteError(false)).toBe(false)
  })
})

describe('parseUserStats', () => {
  it('UT-60: agregat by_kind server terpetakan per jenis', () => {
    const stats = parseUserStats({
      total_interactions: 6,
      by_kind: {
        vote: { total_interactions: 3, total_responses: 20 },
        feedback: { total_interactions: 2, total_responses: 5 },
        anon: { total_interactions: 1, total_responses: 2 },
      },
    })
    expect(stats).toEqual({
      vote: { interactions: 3, responses: 20 },
      feedback: { interactions: 2, responses: 5 },
      anon: { interactions: 1, responses: 2 },
    })
  })

  it('UT-61: bentuk tidak lengkap ditolak supaya statistik lokal tetap dipakai', () => {
    expect(parseUserStats(null)).toBeNull()
    expect(parseUserStats({ by_kind: { vote: { total_interactions: 1, total_responses: 1 } } })).toBeNull()
    expect(parseUserStats({ by_kind: { vote: {}, feedback: {}, anon: {} } })).toBeNull()
  })
})

describe('parseInteractionsPage', () => {
  it('UT-62: envelope {data,pagination} dipetakan dengan total server', () => {
    const parsed = parseInteractionsPage({ data: [{ id: 'a' }], pagination: { page: 1, limit: 6, total: 13, total_pages: 3, has_next: true, has_prev: false } })
    expect(parsed?.rows).toHaveLength(1)
    expect(parsed?.total).toBe(13)
    expect(parsed?.totalPages).toBe(3)
    expect(parsed?.hasNext).toBe(true)
    expect(parseInteractionsPage([{ id: 'a' }])).toBeNull()
  })
})

describe('pemuatan terpaginasi & paralel (pengganti limit raksasa berurutan)', () => {
  it('UT-63: path respons per link & riwayat memakai page + limit halaman wajar, id ter-encode', () => {
    const path = buildInteractionResponsesPath('link/aneh?x', 2)
    expect(path.startsWith('/interactions/link%2Faneh%3Fx/responses?')).toBe(true)
    const params = new URLSearchParams(path.split('?')[1])
    expect(params.get('page')).toBe('2')
    expect(params.get('limit')).toBe(String(RESPONSES_PAGE_SIZE))
    const mine = new URLSearchParams(buildMyResponsesPath(3).split('?')[1])
    expect(mine.get('page')).toBe('3')
    expect(mine.get('limit')).toBe(String(RESPONSES_PAGE_SIZE))
    // Ukuran halaman muat awal wajar (jauh di bawah limit raksasa lama)
    // dan konkurensi respons per link terbatas pada rentang 4-6.
    expect(INITIAL_INTERACTIONS_PAGE_SIZE).toBeLessThanOrEqual(MAX_CLIENT_LIMIT)
    expect(RESPONSES_PAGE_SIZE).toBeLessThanOrEqual(MAX_CLIENT_LIMIT)
    expect(RESPONSE_LOAD_CONCURRENCY).toBeGreaterThanOrEqual(4)
    expect(RESPONSE_LOAD_CONCURRENCY).toBeLessThanOrEqual(6)
  })

  it('UT-64: mapWithConcurrency berjalan paralel tetapi tidak melebihi batas, urutan hasil terjaga', async () => {
    let inFlight = 0
    let peak = 0
    const items = Array.from({ length: 12 }, (_, i) => i)
    const results = await mapWithConcurrency(items, RESPONSE_LOAD_CONCURRENCY, async (item) => {
      inFlight += 1
      peak = Math.max(peak, inFlight)
      // Item awal selesai paling akhir: urutan hasil tidak boleh ikut acak.
      await new Promise((resolve) => setTimeout(resolve, (items.length - item) * 2))
      inFlight -= 1
      return item * 10
    })
    expect(results).toEqual(items.map((i) => i * 10))
    expect(peak).toBeGreaterThan(1)
    expect(peak).toBeLessThanOrEqual(RESPONSE_LOAD_CONCURRENCY)
  })

  it('UT-65: fetchAllPages mengikuti total_pages server dan menggabung baris berurutan halaman', async () => {
    const requested: number[] = []
    const page = (n: number): InteractionsPage<string> => ({
      rows: [`h${n}a`, `h${n}b`],
      total: 5,
      totalPages: 3,
      hasNext: n < 3,
    })
    const rows = await fetchAllPages(async (n) => {
      requested.push(n)
      return page(n)
    }, RESPONSE_LOAD_CONCURRENCY)
    expect(rows).toEqual(['h1a', 'h1b', 'h2a', 'h2b', 'h3a', 'h3b'])
    expect([...requested].sort()).toEqual([1, 2, 3])
  })

  it('UT-66: satu halaman saja tidak memicu permintaan halaman berikutnya', async () => {
    const requested: number[] = []
    const rows = await fetchAllPages(async (n) => {
      requested.push(n)
      return { rows: ['satu'], total: 1, totalPages: 1, hasNext: false }
    })
    expect(rows).toEqual(['satu'])
    expect(requested).toEqual([1])
  })

  it('UT-67: halaman pertama gagal = null (coba lagi), halaman lanjutan gagal = baris parsial dipertahankan', async () => {
    expect(await fetchAllPages(async () => null)).toBeNull()
    const rows = await fetchAllPages(async (n) => {
      if (n === 2) return null
      return { rows: [`h${n}`], total: 3, totalPages: 3, hasNext: n < 3 }
    })
    expect(rows).toEqual(['h1', 'h3'])
  })

  it('UT-68: total_pages raksasa dari metadata rusak dibatasi MAX_LOAD_PAGES', async () => {
    const requested: number[] = []
    const rows = await fetchAllPages(async (n) => {
      requested.push(n)
      return { rows: [n], total: 999_999, totalPages: 999_999, hasNext: true }
    }, RESPONSE_LOAD_CONCURRENCY)
    expect(requested).toHaveLength(MAX_LOAD_PAGES)
    expect(Math.max(...requested)).toBe(MAX_LOAD_PAGES)
    expect(rows).toHaveLength(MAX_LOAD_PAGES)
  })
})
