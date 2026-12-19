/**
 * Unit test validasi form autentikasi (authValidation.ts).
 *
 * Setiap kasus diberi ID (UT-xx) yang sama dengan Tabel Skenario
 * Pengujian pada dokumen Tugas 4, supaya log hasil test dapat
 * ditelusuri satu-satu ke tabel skenario. Setiap ID menguji tepat
 * satu perilaku (atomik) dengan klasifikasi positif/negatif yang
 * tegas, supaya kegagalan terisolasi pada satu skenario.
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
    expect(validateUsername('rina_desa2')).toBeNull()
  })

  it('UT-02 menolak username kosong', () => {
    expect(validateUsername('')).toBe('Username wajib diisi.')
  })

  it('UT-03 menolak username yang hanya berisi spasi', () => {
    expect(validateUsername('   ')).toBe('Username wajib diisi.')
  })

  it(`UT-04 menolak username di bawah batas minimal (${USERNAME_MIN - 1} karakter)`, () => {
    expect(validateUsername('ab')).toBe(`Username minimal ${USERNAME_MIN} karakter.`)
  })

  it(`UT-05 menerima username tepat pada batas minimal (${USERNAME_MIN} karakter)`, () => {
    expect(validateUsername('abc')).toBeNull()
  })

  it(`UT-06 menerima username tepat pada batas maksimal (${USERNAME_MAX} karakter)`, () => {
    expect(validateUsername('a'.repeat(USERNAME_MAX))).toBeNull()
  })

  it(`UT-07 menolak username di atas batas maksimal (${USERNAME_MAX + 1} karakter)`, () => {
    expect(validateUsername('a'.repeat(USERNAME_MAX + 1))).toBe(
      `Username maksimal ${USERNAME_MAX} karakter.`,
    )
  })

  it('UT-08 menolak username dengan simbol', () => {
    expect(validateUsername('rina!')).toBe('Username hanya boleh huruf, angka, dan underscore.')
  })

  it('UT-09 menolak username dengan spasi di tengah', () => {
    expect(validateUsername('rina desa')).toBe('Username hanya boleh huruf, angka, dan underscore.')
  })

  it('UT-10 menolak username dengan tanda hubung', () => {
    expect(validateUsername('rina-desa')).toBe('Username hanya boleh huruf, angka, dan underscore.')
  })

  it('UT-11 mengabaikan spasi di tepi username (trim)', () => {
    expect(validateUsername('  rina_desa  ')).toBeNull()
  })
})

describe('validateEmail', () => {
  it('UT-12 menerima email valid', () => {
    expect(validateEmail('rina@desa-mekar.id')).toBeNull()
  })

  it('UT-13 menolak email kosong', () => {
    expect(validateEmail('')).toBe('Email wajib diisi.')
  })

  it('UT-14 menolak email yang hanya berisi spasi', () => {
    expect(validateEmail('   ')).toBe('Email wajib diisi.')
  })

  it('UT-15 menolak email tanpa titik pada domain', () => {
    expect(validateEmail('rina@desa')).toBe('Format email tidak valid.')
  })

  it('UT-16 menolak email tanpa tanda @', () => {
    expect(validateEmail('rina.desa.id')).toBe('Format email tidak valid.')
  })

  it('UT-17 menolak email dengan tanda @ ganda', () => {
    expect(validateEmail('rina@@desa.id')).toBe('Format email tidak valid.')
  })

  it('UT-18 menolak email dengan titik berurutan pada domain', () => {
    expect(validateEmail('rina@desa..id')).toBe('Format email tidak valid.')
  })

  it('UT-19 menolak email dengan spasi di tengah', () => {
    expect(validateEmail('rina @desa.id')).toBe('Format email tidak valid.')
  })

  it('UT-20 mengabaikan spasi di tepi email (trim)', () => {
    expect(validateEmail('  rina@desa-mekar.id  ')).toBeNull()
  })

  it(`UT-21 menerima email tepat pada batas maksimal (${EMAIL_MAX} karakter)`, () => {
    const email = `${'a'.repeat(EMAIL_MAX - '@contoh.id'.length)}@contoh.id`
    expect(email).toHaveLength(EMAIL_MAX)
    expect(validateEmail(email)).toBeNull()
  })

  it(`UT-22 menolak email di atas batas maksimal (${EMAIL_MAX + 1} karakter)`, () => {
    const email = `${'a'.repeat(EMAIL_MAX + 1 - '@contoh.id'.length)}@contoh.id`
    expect(email).toHaveLength(EMAIL_MAX + 1)
    expect(validateEmail(email)).toBe(`Email maksimal ${EMAIL_MAX} karakter.`)
  })
})

describe('validateLoginId', () => {
  it('UT-23 kolom login menerima email', () => {
    expect(validateLoginId('rina@desa-mekar.id')).toBeNull()
  })

  it('UT-24 kolom login menerima username', () => {
    expect(validateLoginId('rina_desa')).toBeNull()
  })

  it('UT-25 kolom login menolak isian kosong', () => {
    expect(validateLoginId('')).toBe('Email atau username wajib diisi.')
  })

  it('UT-26 kolom login menolak isian yang hanya berisi spasi', () => {
    expect(validateLoginId('   ')).toBe('Email atau username wajib diisi.')
  })
})
