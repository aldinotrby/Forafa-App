import { useEffect, useState } from 'react'

/**
 * Debounce pencarian (Tugas 5): daftar baru disaring setelah pengguna
 * berhenti mengetik selama `delayMs`, bukan pada setiap ketikan. Logika
 * waktunya dipisah sebagai fungsi murni `createDebouncer` supaya bisa
 * diuji dengan fake timer tanpa me-render React.
 */
export const SEARCH_DEBOUNCE_MS = 300

export interface Debouncer<T> {
  /** Jadwalkan nilai terbaru; jadwal sebelumnya yang belum jalan dibatalkan. */
  push: (value: T) => void
  /** Batalkan jadwal yang tertunda (mis. saat komponen dilepas). */
  cancel: () => void
}

export function createDebouncer<T>(onSettle: (value: T) => void, delayMs: number = SEARCH_DEBOUNCE_MS): Debouncer<T> {
  let timer: ReturnType<typeof setTimeout> | null = null
  const cancel = () => {
    if (timer !== null) clearTimeout(timer)
    timer = null
  }
  return {
    push: (value) => {
      cancel()
      timer = setTimeout(() => {
        timer = null
        onSettle(value)
      }, delayMs)
    },
    cancel,
  }
}

/**
 * Kembalikan `value` yang baru berubah setelah berhenti berubah selama
 * `delayMs`. Nilai awal dikembalikan apa adanya, jadi daftar tidak
 * berkedip kosong pada render pertama.
 */
export function useDebouncedValue<T>(value: T, delayMs: number = SEARCH_DEBOUNCE_MS): T {
  const [settled, setSettled] = useState(value)
  useEffect(() => {
    const debouncer = createDebouncer<T>(setSettled, delayMs)
    debouncer.push(value)
    return debouncer.cancel
  }, [value, delayMs])
  return settled
}
