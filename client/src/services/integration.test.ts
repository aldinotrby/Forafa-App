import { describe, expect, it } from 'vitest'
import { demoRequested, interactionFromApi, mergeById, responseFromApi } from './integration'

describe('interactionFromApi', () => {
  const row = {
    id: 'srv1', owner_id: 'id-server', kind: 'vote', title: 'Pilih ketua',
    description: 'Periode baru', slug: 'pilih-ketua', active: true,
    start: '2026-12-21', end: '2026-12-24', options: ['A', 'B', 7],
    created_at: '2026-12-21T10:00:00Z',
  }

  it('UT-47: bentuk backend terpetakan, owner diambil dari akun lokal', () => {
    const it1 = interactionFromApi(row, 'u-lokal')
    expect(it1).toMatchObject({ id: 'srv1', ownerId: 'u-lokal', kind: 'vote', slug: 'pilih-ketua', createdAt: '2026-12-21T10:00:00Z' })
    expect(it1?.options).toEqual(['A', 'B'])
  })

  it('UT-48: baris tanpa id, jenis asing, atau tanpa judul ditolak', () => {
    expect(interactionFromApi({ ...row, id: '' }, 'u')).toBeNull()
    expect(interactionFromApi({ ...row, kind: 'polling' }, 'u')).toBeNull()
    expect(interactionFromApi({ ...row, title: '' }, 'u')).toBeNull()
    expect(interactionFromApi(null, 'u')).toBeNull()
  })
})

describe('responseFromApi', () => {
  it('UT-49: respons server terpetakan dan ditandai fromServer', () => {
    const r = responseFromApi({ id: 'r1', iid: 'srv1', name: 'Wati', choice: 'A', status: 'Dibaca', at: '2026-12-21T11:00:00Z', is_anonymous: false })
    expect(r).toMatchObject({ id: 'r1', iid: 'srv1', name: 'Wati', status: 'Dibaca', fromServer: true })
  })

  it('UT-50: status asing jatuh ke Baru, baris tanpa interaksi ditolak', () => {
    expect(responseFromApi({ id: 'r2', interaction_id: 'srv1', status: 'Aneh' })?.status).toBe('Baru')
    expect(responseFromApi({ id: 'r3' })).toBeNull()
  })
})

describe('mergeById', () => {
  it('UT-51: server menang atas id sama, lokal yang belum tersinkron tetap ada', () => {
    const merged = mergeById(
      [{ id: 'a', v: 'lokal' }, { id: 'b', v: 'lokal' }],
      [{ id: 'a', v: 'server' }, { id: 'c', v: 'server' }],
    )
    expect(merged).toEqual([{ id: 'b', v: 'lokal' }, { id: 'a', v: 'server' }, { id: 'c', v: 'server' }])
  })
})

describe('demoRequested', () => {
  it('UT-52: demo hanya bila flag tersimpan atau ?demo=1', () => {
    expect(demoRequested('', null)).toBe(false)
    expect(demoRequested('?demo=0', null)).toBe(false)
    expect(demoRequested('?demo=1', null)).toBe(true)
    expect(demoRequested('', '1')).toBe(true)
  })
})
