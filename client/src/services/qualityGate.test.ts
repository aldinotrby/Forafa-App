import { describe, expect, it } from 'vitest'
import { validateUsername } from './authValidation'

/**
 * Uji quality gate Tugas 4 (Peran 3, QA/DevOps).
 *
 * Commit pertama SENGAJA menggagalkan satu kasus untuk membuktikan
 * pipeline CI berwarna merah dan merge ke main terblokir oleh
 * required status checks. Commit perbaikan berikutnya mengubah
 * ekspektasi menjadi benar sehingga seluruh check kembali hijau.
 */
describe('quality gate Tugas 4', () => {
  it('UT-QG username valid diterima', () => {
    // SENGAJA SALAH pada commit uji: username valid harusnya null.
    expect(validateUsername('rina_desa2')).toBe('sengaja digagalkan untuk uji quality gate')
  })
})
