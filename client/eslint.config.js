// Konfigurasi ESLint (flat config) untuk klien Forafa-App.
// Dijalankan di CI (job client-ci) sebelum unit test: menangkap
// pelanggaran aturan React Hooks dan masalah kualitas kode TypeScript
// lebih awal (fail-fast), melengkapi pemeriksaan tipe `tsc --noEmit`.
import js from '@eslint/js'
import reactHooks from 'eslint-plugin-react-hooks'
import tseslint from 'typescript-eslint'

export default tseslint.config(
  { ignores: ['dist/**'] },
  js.configs.recommended,
  ...tseslint.configs.recommended,
  {
    files: ['src/**/*.{ts,tsx}'],
    plugins: { 'react-hooks': reactHooks },
    rules: {
      ...reactHooks.configs.recommended.rules,
      // Aturan React Compiler baru (eslint-plugin-react-hooks v7)
      // diaktifkan bertahap: kode lama masih memakai pola setState
      // di effect untuk sinkronisasi sesi, jadi aturan ini belum
      // dijadikan error agar CI tidak memblokir pekerjaan lain.
      // rules-of-hooks & exhaustive-deps tetap aktif penuh.
      'react-hooks/set-state-in-effect': 'off',
      'react-hooks/refs': 'off',
      'react-hooks/immutability': 'off',
      // Variabel/argumen berawalan _ memang sengaja tidak dipakai
      // (mis. hasil destrukturisasi yang dibuang).
      '@typescript-eslint/no-unused-vars': [
        'error',
        { argsIgnorePattern: '^_', varsIgnorePattern: '^_' },
      ],
    },
  },
)
