import { afterEach, describe, expect, it, vi } from 'vitest'
import {
  MAX_MEDIA_BYTES,
  deleteMedia,
  uploadToCloudinary,
  validateMediaFile,
} from './mediaService'

function fileOf(type: string, size = 1024): File {
  return new File([new Uint8Array(size)], 'gambar', { type })
}

afterEach(() => {
  vi.unstubAllGlobals()
  vi.restoreAllMocks()
})

describe('mediaService signed upload', () => {
  it('UT-53: hanya JPG/PNG/WebP maksimal 5MB yang lolos validasi MIME', () => {
    expect(validateMediaFile(fileOf('image/jpeg'))).toBeNull()
    expect(validateMediaFile(fileOf('image/png'))).toBeNull()
    expect(validateMediaFile(fileOf('image/webp', MAX_MEDIA_BYTES))).toBeNull()
    expect(validateMediaFile(fileOf('image/svg+xml'))).toMatch(/JPG, PNG, atau WebP/)
    expect(validateMediaFile(fileOf('image/gif'))).toMatch(/JPG, PNG, atau WebP/)
    expect(validateMediaFile(fileOf('image/png', MAX_MEDIA_BYTES + 1))).toMatch(/5MB/)
    expect(validateMediaFile(null)).toMatch(/tidak dipilih/)
  })

  it('UT-54: unggahan meminta tanda tangan backend lalu mengunggah tanpa upload_preset', async () => {
    vi.stubGlobal('sessionStorage', { getItem: () => 'jwt-uji' })
    const calls: Array<{ url: string; init?: RequestInit }> = []
    vi.stubGlobal(
      'fetch',
      vi.fn(async (url: string, init?: RequestInit) => {
        calls.push({ url, init })
        if (url === '/api/v1/media/sign') {
          return {
            ok: true,
            status: 200,
            json: async () => ({
              cloud_name: 'forafa-uji',
              api_key: 'kunci-uji',
              timestamp: 1700000000,
              signature: 'tanda-tangan-uji',
              public_id: 'forafa/profile/u7_1700000000_abc123',
              allowed_formats: 'jpg,png,webp',
              overwrite: 'false',
              unique_filename: 'false',
            }),
          }
        }
        return {
          ok: true,
          status: 200,
          json: async () => ({
            secure_url: 'https://res.cloudinary.com/forafa-uji/image/upload/x.jpg',
            public_id: 'forafa/profile/u7_1700000000_abc123',
          }),
        }
      })
    )

    const result = await uploadToCloudinary(fileOf('image/jpeg'), 'profile')
    expect(result?.success).toBe(true)
    expect(result?.publicId).toBe('forafa/profile/u7_1700000000_abc123')
    expect(calls[0].url).toBe('/api/v1/media/sign')
    expect(calls[1].url).toBe('https://api.cloudinary.com/v1_1/forafa-uji/image/upload')
    const sent = calls[1].init?.body as FormData
    expect(sent.get('signature')).toBe('tanda-tangan-uji')
    expect(sent.get('allowed_formats')).toBe('jpg,png,webp')
    expect(sent.get('upload_preset')).toBeNull()
  })

  it('UT-55: deleteMedia benar-benar memanggil DELETE backend dan menghormati konfirmasinya', async () => {
    vi.stubGlobal('sessionStorage', { getItem: () => 'jwt-uji' })
    const fetchMock = vi
      .fn()
      .mockResolvedValueOnce({ ok: true, status: 200, json: async () => ({ deleted: true }) })
      .mockResolvedValueOnce({ ok: false, status: 404, json: async () => ({ detail: 'tidak ada' }) })
    vi.stubGlobal('fetch', fetchMock)

    await expect(deleteMedia('forafa/profile/u7_1700000000_abc123')).resolves.toBe(true)
    expect(fetchMock.mock.calls[0][0]).toBe('/api/v1/media')
    expect(fetchMock.mock.calls[0][1].method).toBe('DELETE')
    await expect(deleteMedia('forafa/profile/u7_tidak_ada')).resolves.toBe(false)
    await expect(deleteMedia('')).resolves.toBe(false)
  })
})
