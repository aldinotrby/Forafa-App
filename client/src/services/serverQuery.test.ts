import { describe, expect, it } from 'vitest'
import {
  apiErrorDetail,
  buildInteractionsPath,
  parseInteractionsPage,
  parseUserStats,
  shouldSurfaceWriteError,
  writeErrorMessage,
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

  it('UT-54: filter kosong dihilangkan, active=false terkirim 0, limit/page dijepit ke rentang server', () => {
    const params = new URLSearchParams(
      buildInteractionsPath({ search: '  ', kind: null, active: false, limit: 9999, page: 0 }).split('?')[1],
    )
    expect(params.has('search')).toBe(false)
    expect(params.has('kind')).toBe(false)
    expect(params.get('active')).toBe('0')
    expect(params.get('limit')).toBe('500')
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
