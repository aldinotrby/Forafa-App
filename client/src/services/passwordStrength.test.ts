/**
 * Unit test syarat & kekuatan password (passwordStrength.ts).
 *
 * Setiap kasus diberi ID (UT-xx) yang sama dengan Tabel Skenario
 * Pengujian pada dokumen Tugas 4, supaya log hasil test dapat
 * ditelusuri satu-satu ke tabel skenario.
 */
import { describe, expect, it } from 'vitest'
import { checkPasswordRequirements, passwordStrength } from './passwordStrength'

describe('checkPasswordRequirements', () => {
  it('UT-16 menerima password yang memenuhi semua syarat', () => {
    expect(checkPasswordRequirements('Rahasia1!')).toEqual({
      minLength: true,
      hasUppercase: true,
      hasNumber: true,
      hasSymbol: true,
      valid: true,
    })
  })

  it('UT-17 menolak password tanpa huruf kapital', () => {
    const r = checkPasswordRequirements('rahasia1!')
    expect(r.hasUppercase).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-18 menolak password tanpa angka', () => {
    const r = checkPasswordRequirements('Rahasia!!')
    expect(r.hasNumber).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-19 menolak password tanpa simbol', () => {
    const r = checkPasswordRequirements('Rahasia12')
    expect(r.hasSymbol).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-20 menolak password 7 karakter (di bawah batas minimal 8)', () => {
    const r = checkPasswordRequirements('Rhsia1!')
    expect(r.minLength).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-21 menerima password tepat 8 karakter yang memenuhi syarat lain', () => {
    expect(checkPasswordRequirements('Rhasia1!').valid).toBe(true)
  })

  it('UT-22 password kosong gagal di semua syarat', () => {
    expect(checkPasswordRequirements('')).toEqual({
      minLength: false,
      hasUppercase: false,
      hasNumber: false,
      hasSymbol: false,
      valid: false,
    })
  })
})

describe('passwordStrength', () => {
  it('UT-23 memberi label lemah bila ada syarat belum terpenuhi', () => {
    expect(passwordStrength('rahasia')).toBe('lemah')
    expect(passwordStrength('Rahasia12')).toBe('lemah') // tanpa simbol
    expect(passwordStrength('')).toBe('lemah')
  })

  it('UT-24 memberi label lumayan untuk password valid 8-11 karakter', () => {
    expect(passwordStrength('Rhasia1!')).toBe('lumayan') // 8 karakter
    expect(passwordStrength('Rahasia1!')).toBe('lumayan') // 9 karakter
    expect(passwordStrength('Rahasia123!')).toBe('lumayan') // 11 karakter
  })

  it('UT-25 memberi label kuat untuk password valid >= 12 karakter', () => {
    expect(passwordStrength('Rahasia1234!')).toBe('kuat') // tepat 12 karakter
    expect(passwordStrength('KataSandiPanjang123!')).toBe('kuat')
  })
})
