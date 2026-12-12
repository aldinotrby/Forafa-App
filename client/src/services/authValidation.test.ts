/**
 * Unit test validasi form autentikasi (authValidation.ts).
 *
 * Setiap kasus diberi ID (UT-xx) yang sama dengan Tabel Skenario
 * Pengujian pada dokumen Tugas 4, supaya log hasil test dapat
 * ditelusuri satu-satu ke tabel skenario.
 */
import { describe, expect, it } from 'vitest'
import {
  EMAIL_MAX,
  USERNAME_MAX,
  USERNAME_MIN,
  validateEmail,
  validateLoginId,
  validateUsername,
} from './authValidation'

describe('validateUsername', () => {
  it('UT-01 menerima username valid (huruf, angka, underscore)', () => {
    // DEMO QUALITY GATE (Tugas 4): ekspektasi ini SENGAJA dibuat salah
    // untuk membuktikan PR dengan test gagal terkunci tombol merge-nya.
    // Komit berikutnya memulihkan ekspektasi yang benar (toBeNull).
    expect(validateUsername('rina_desa2')).toBe('sengaja gagal untuk demo quality gate')
  })

  it('UT-02 menolak username kosong atau hanya spasi', () => {
    expect(validateUsername('')).toBe('Username wajib diisi.')
    expect(validateUsername('   ')).toBe('Username wajib diisi.')
  })

  it(`UT-03 menolak username di bawah batas minimal (${USERNAME_MIN - 1} karakter)`, () => {
    expect(validateUsername('ab')).toBe(`Username minimal ${USERNAME_MIN} karakter.`)
  })

  it(`UT-04 menerima username tepat pada batas minimal (${USERNAME_MIN} karakter)`, () => {
    expect(validateUsername('abc')).toBeNull()
  })

  it(`UT-05 menerima username tepat pada batas maksimal (${USERNAME_MAX} karakter)`, () => {
    expect(validateUsername('a'.repeat(USERNAME_MAX))).toBeNull()
  })

  it(`UT-06 menolak username di atas batas maksimal (${USERNAME_MAX + 1} karakter)`, () => {
    expect(validateUsername('a'.repeat(USERNAME_MAX + 1))).toBe(
      `Username maksimal ${USERNAME_MAX} karakter.`,
    )
  })

  it('UT-07 menolak username dengan karakter terlarang', () => {
    expect(validateUsername('rina!')).toBe('Username hanya boleh huruf, angka, dan underscore.')
    expect(validateUsername('rina desa')).toBe('Username hanya boleh huruf, angka, dan underscore.')
    expect(validateUsername('rina-desa')).toBe('Username hanya boleh huruf, angka, dan underscore.')
  })

  it('UT-08 mengabaikan spasi di tepi username (trim)', () => {
    expect(validateUsername('  rina_desa  ')).toBeNull()
  })
})

describe('validateEmail', () => {
  it('UT-09 menerima email valid', () => {
    expect(validateEmail('rina@desa-mekar.id')).toBeNull()
  })

  it('UT-10 menolak email kosong', () => {
    expect(validateEmail('')).toBe('Email wajib diisi.')
    expect(validateEmail('   ')).toBe('Email wajib diisi.')
  })

  it('UT-11 menolak email tanpa titik pada domain', () => {
    expect(validateEmail('rina@desa')).toBe('Format email tidak valid.')
  })

  it('UT-12 menolak email tanpa tanda @', () => {
    expect(validateEmail('rina.desa.id')).toBe('Format email tidak valid.')
  })

  it(`UT-13 menerima email tepat pada batas maksimal (${EMAIL_MAX} karakter)`, () => {
    const email = `${'a'.repeat(EMAIL_MAX - '@contoh.id'.length)}@contoh.id`
    expect(email).toHaveLength(EMAIL_MAX)
    expect(validateEmail(email)).toBeNull()
  })

  it(`UT-14 menolak email di atas batas maksimal (${EMAIL_MAX + 1} karakter)`, () => {
    const email = `${'a'.repeat(EMAIL_MAX + 1 - '@contoh.id'.length)}@contoh.id`
    expect(email).toHaveLength(EMAIL_MAX + 1)
    expect(validateEmail(email)).toBe(`Email maksimal ${EMAIL_MAX} karakter.`)
  })
})

describe('validateLoginId', () => {
  it('UT-15 kolom login menerima email maupun username, menolak yang kosong', () => {
    expect(validateLoginId('rina@desa-mekar.id')).toBeNull()
    expect(validateLoginId('rina_desa')).toBeNull()
    expect(validateLoginId('')).toBe('Email atau username wajib diisi.')
    expect(validateLoginId('   ')).toBe('Email atau username wajib diisi.')
  })
})
