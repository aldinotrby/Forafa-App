import { describe, expect, it } from 'vitest'
import { validateUsername } from './authValidation'

/**
 * Uji quality gate Tugas 4 (Peran 3, QA/DevOps).
 *
 * Commit pertama sengaja menggagalkan satu kasus untuk membuktikan
 * pipeline CI berwarna merah pada Pull Request. Commit ini adalah
 * perbaikannya: ekspektasi dibetulkan sehingga seluruh check CI
 * kembali hijau sebelum merge ke main dipertimbangkan.
 */
describe('quality gate Tugas 4', () => {
  it('UT-QG-01 username valid diterima', () => {
    expect(validateUsername('rina_desa2')).toBeNull()
  })

  it('UT-QG-02 username dengan simbol ditolak', () => {
    expect(validateUsername('rina!')).toBe(
      'Username hanya boleh huruf, angka, dan underscore.',
    )
  })
})
