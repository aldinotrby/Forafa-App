import { defineConfig } from 'vitest/config'

// Konfigurasi unit test klien. Coverage diukur pada modul logika
// murni di src/services (lapisan yang memang diuji unit test);
// komponen UI React belum tercakup component test (pekerjaan
// lanjutan), jadi tidak dimasukkan agar angka coverage jujur
// terhadap cakupan pengujian saat ini.
export default defineConfig({
  test: {
    coverage: {
      provider: 'v8',
      reporter: ['text', 'html'],
      include: ['src/services/*.ts'],
      exclude: ['src/services/*.test.ts'],
    },
  },
})
