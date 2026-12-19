/**
 * Unit test syarat & kekuatan password (passwordStrength.ts).
 *
 * Setiap kasus diberi ID (UT-xx) yang sama dengan Tabel Skenario
 * Pengujian pada dokumen Tugas 4, supaya log hasil test dapat
 * ditelusuri satu-satu ke tabel skenario. Setiap ID menguji tepat
 * satu perilaku (atomik) dengan klasifikasi positif/negatif yang
 * tegas, supaya kegagalan terisolasi pada satu skenario.
 */
import { describe, expect, it } from 'vitest'
import { checkPasswordRequirements, passwordStrength } from './passwordStrength'

describe('checkPasswordRequirements', () => {
  it('UT-27 menerima password yang memenuhi semua syarat', () => {
    expect(checkPasswordRequirements('Rahasia1!')).toEqual({
      minLength: true,
      hasUppercase: true,
      hasNumber: true,
      hasSymbol: true,
      valid: true,
    })
  })

  it('UT-28 menolak password tanpa huruf kapital', () => {
    const r = checkPasswordRequirements('rahasia1!')
    expect(r.hasUppercase).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-29 menolak password tanpa angka', () => {
    const r = checkPasswordRequirements('Rahasia!!')
    expect(r.hasNumber).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-30 menolak password tanpa simbol', () => {
    const r = checkPasswordRequirements('Rahasia12')
    expect(r.hasSymbol).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-31 menolak password 7 karakter (di bawah batas minimal 8)', () => {
    const r = checkPasswordRequirements('Rhsia1!')
    expect(r.minLength).toBe(false)
    expect(r.valid).toBe(false)
  })

  it('UT-32 menerima password tepat 8 karakter yang memenuhi syarat lain', () => {
    expect(checkPasswordRequirements('Rhasia1!').valid).toBe(true)
  })

  it('UT-33 password kosong gagal di semua syarat', () => {
    expect(checkPasswordRequirements('')).toEqual({
      minLength: false,
      hasUppercase: false,
      hasNumber: false,
      hasSymbol: false,
      valid: false,
    })
  })

  it('UT-34 spasi dihitung sebagai simbol (bukan huruf/angka)', () => {
    const r = checkPasswordRequirements('Rahasia1 ')
    expect(r.hasSymbol).toBe(true)
    expect(r.valid).toBe(true)
  })

  it('UT-35 huruf kapital Unicode di luar A-Z tidak memenuhi syarat kapital', () => {
    const r = checkPasswordRequirements('ÉÉÉÉÉÉ1!')
    expect(r.hasUppercase).toBe(false)
    expect(r.valid).toBe(false)
  })
})

describe('passwordStrength', () => {
  it('UT-36 memberi label lemah untuk password huruf kecil saja', () => {
    expect(passwordStrength('rahasia')).toBe('lemah')
  })

  it('UT-37 memberi label lemah untuk password tanpa simbol', () => {
    expect(passwordStrength('Rahasia12')).toBe('lemah')
  })

  it('UT-38 memberi label lemah untuk password kosong', () => {
    expect(passwordStrength('')).toBe('lemah')
  })

  it('UT-39 memberi label lumayan untuk password valid tepat 8 karakter', () => {
    expect(passwordStrength('Rhasia1!')).toBe('lumayan')
  })

  it('UT-40 memberi label lumayan untuk password valid 11 karakter', () => {
    expect(passwordStrength('Rahasia123!')).toBe('lumayan')
  })

  it('UT-41 memberi label kuat untuk password valid tepat 12 karakter', () => {
    expect(passwordStrength('Rahasia1234!')).toBe('kuat')
  })

  it('UT-42 memberi label kuat untuk password valid di atas 12 karakter', () => {
    expect(passwordStrength('KataSandiPanjang123!')).toBe('kuat')
  })
})
