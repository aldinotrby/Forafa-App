import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import { SEARCH_DEBOUNCE_MS, createDebouncer } from './debounce'

describe('createDebouncer', () => {
  beforeEach(() => vi.useFakeTimers())
  afterEach(() => vi.useRealTimers())

  it('UT-43: nilai baru diteruskan setelah jeda berhenti mengetik', () => {
    const seen: string[] = []
    const d = createDebouncer<string>((v) => seen.push(v))
    d.push('taman')
    expect(seen).toEqual([])
    vi.advanceTimersByTime(SEARCH_DEBOUNCE_MS)
    expect(seen).toEqual(['taman'])
  })

  it('UT-44: ketikan cepat hanya menyisakan nilai terakhir', () => {
    const seen: string[] = []
    const d = createDebouncer<string>((v) => seen.push(v))
    for (const q of ['t', 'ta', 'tam', 'tama', 'taman']) {
      d.push(q)
      vi.advanceTimersByTime(50)
    }
    vi.advanceTimersByTime(SEARCH_DEBOUNCE_MS)
    expect(seen).toEqual(['taman'])
  })

  it('UT-45: cancel membatalkan jadwal yang tertunda', () => {
    const seen: string[] = []
    const d = createDebouncer<string>((v) => seen.push(v))
    d.push('posyandu')
    d.cancel()
    vi.advanceTimersByTime(1000)
    expect(seen).toEqual([])
  })

  it('UT-46: jeda kustom dihormati persis di batasnya', () => {
    const seen: number[] = []
    const d = createDebouncer<number>((v) => seen.push(v), 500)
    d.push(1)
    vi.advanceTimersByTime(499)
    expect(seen).toEqual([])
    vi.advanceTimersByTime(1)
    expect(seen).toEqual([1])
  })
})
