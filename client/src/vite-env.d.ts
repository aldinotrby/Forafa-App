/// <reference types="vite/client" />

interface ImportMetaEnv {
  /** Google OAuth 2.0 Client ID (Web) untuk tombol "Lanjutkan dengan Google". */
  readonly VITE_GOOGLE_CLIENT_ID?: string
}

interface ImportMeta {
  readonly env: ImportMetaEnv
}
