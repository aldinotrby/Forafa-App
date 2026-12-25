import * as Sentry from '@sentry/react'

/**
 * Error logging Sentry (Tugas 7, Peran 3 mengelola proyek & DSN).
 * Aktif hanya bila VITE_SENTRY_DSN diisi di environment (Vercel/GitHub
 * Secrets); tanpa DSN aplikasi berjalan seperti biasa tanpa pelacakan.
 * DSN tidak pernah ditulis di kode.
 */
const dsn = import.meta.env.VITE_SENTRY_DSN as string | undefined

export const sentryEnabled = Boolean(dsn)

if (dsn) {
  Sentry.init({
    dsn,
    environment: import.meta.env.MODE,
    tracesSampleRate: 0.1,
    sendDefaultPii: false,
  })
}

/** Error uji terkendali untuk membuktikan stack trace terekam di Sentry. */
export function captureTestError(): void {
  Sentry.captureException(new Error('Forafa-App: error uji Sentry (Tugas 7)'))
}

export { Sentry }
