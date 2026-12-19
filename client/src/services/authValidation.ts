/**
 * Validasi form autentikasi (Login & Registrasi) sisi klien.
 *
 * Modul murni tanpa dependensi React: setiap validator menerima nilai
 * kolom dan mengembalikan pesan error (string) atau null bila valid.
 * Dipakai Auth.tsx untuk pesan error per-field (inline) dan sebagai
 * penjaga sebelum kode OTP diminta ke backend. Karena murni, modul ini
 * dapat dipakai ulang di form lain dan diuji terpisah (unit test).
 */

/** Username: 3–20 karakter (aturan produk; kolom DB users.username VARCHAR(50)). */
export const USERNAME_MIN = 3
export const USERNAME_MAX = 20

/** Email: selaras kolom DB users.email VARCHAR(255). */
export const EMAIL_MAX = 255

const USERNAME_PATTERN = /^[a-z0-9_]+$/i
// Domain: label dipisah titik tunggal — menolak titik berurutan
// (rina@desa..id), titik di awal/akhir domain, dan @ ganda.
const EMAIL_PATTERN = /^[^\s@]+@[^\s@.]+(\.[^\s@.]+)+$/

export function validateUsername(value: string): string | null {
  const v = value.trim()
  if (!v) return 'Username wajib diisi.'
  if (v.length < USERNAME_MIN) return `Username minimal ${USERNAME_MIN} karakter.`
  if (v.length > USERNAME_MAX) return `Username maksimal ${USERNAME_MAX} karakter.`
  if (!USERNAME_PATTERN.test(v)) return 'Username hanya boleh huruf, angka, dan underscore.'
  return null
}

export function validateEmail(value: string): string | null {
  const v = value.trim()
  if (!v) return 'Email wajib diisi.'
  if (v.length > EMAIL_MAX) return `Email maksimal ${EMAIL_MAX} karakter.`
  if (!EMAIL_PATTERN.test(v)) return 'Format email tidak valid.'
  return null
}

/** Kolom login menerima email ATAU username, jadi hanya wajib terisi. */
export function validateLoginId(value: string): string | null {
  if (!value.trim()) return 'Email atau username wajib diisi.'
  return null
}
