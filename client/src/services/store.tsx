import { createContext, useContext, useEffect, useMemo, useRef, useState, type ReactNode } from 'react'
import { disableGoogleAutoSelect, type GoogleProfile } from './googleAuth'
import { BIO_MAX_LENGTH, PROFILE_CHANGE_COOLDOWN_MS, bioLength } from './profile'
import { checkPasswordRequirements, PASSWORD_REQUIREMENTS_MESSAGE } from './passwordStrength'
import { demoRequested, interactionFromApi, mergeById, responseFromApi, type DataSource } from './integration'
import { enqueueWrite, isRetryableWriteStatus, loadWriteQueue, pendingWriteCount, processWriteQueue, saveWriteQueue } from './offlineQueue'
import { buildInteractionResponsesPath, buildInteractionsPath, fetchAllPages, INITIAL_INTERACTIONS_PAGE_SIZE, mapWithConcurrency, parsePageEnvelope, parseUserStats, RESPONSE_LOAD_CONCURRENCY, shouldSurfaceWriteError, writeErrorMessage, type InteractionsQuery, type UserStats, parseInteractionsPage } from './serverQuery'

export type Kind = 'vote' | 'feedback' | 'anon'
export type Status = 'Baru' | 'Dibaca' | 'Diproses' | 'Selesai'
export type Role = 'User' | 'Administrator'
export type AuthProvider = 'password' | 'google'
/** Kondisi tab saat ini: 'online' = tab aktif/terlihat, 'inactive' = tab disembunyikan / jendela tidak fokus. */
export type Presence = 'online' | 'inactive'

export interface User {
  id: string
  username: string
  email: string
  role: Role
  avatar?: string
  /** Bio profil, maksimal 160 karakter. */
  bio?: string
  /** Terakhir kali username diganti (ISO) — ganti berikutnya 7 hari lagi. */
  usernameChangedAt?: string | null
  /** Terakhir kali email diganti (ISO) — ganti berikutnya 7 hari lagi. */
  emailChangedAt?: string | null
  /** Cara pengguna pertama kali masuk: password atau Google. */
  provider?: AuthProvider
  /** Subject ID Google (`sub`), hanya untuk akun Google. */
  googleId?: string
}

/** Informasi sesi login yang sedang berjalan. */
export interface SessionInfo {
  userId: string
  provider: AuthProvider
  /** Waktu login (ISO). */
  loginAt: string
  /** Aktivitas terakhir yang tercatat (ISO). */
  lastSeenAt: string
  /** Waktu tab ini dibuka (ISO). */
  tabOpenedAt: string
}

/** Jejak kondisi akun di luar sesi aktif — ditampilkan juga di halaman login. */
export interface SessionHistory {
  /** Terakhir kali sebuah tab aplikasi ditutup (ISO). */
  lastTabClosedAt: string | null
  /** Terakhir kali pengguna logout (ISO). */
  lastLogoutAt: string | null
}
/** Satu pilihan kandidat di dalam satu pertanyaan voting multi-pertanyaan. */
export interface VoteOption {
  label: string
  /** false = pilihan nonaktif: tampil tapi tidak bisa dipilih pengunjung. */
  active: boolean
}
/** Satu pertanyaan dalam voting multi-pertanyaan (mis. Ketua, Wakil Ketua). */
export interface VoteQuestion {
  id: string
  title: string
  /** false = pertanyaan nonaktif: disembunyikan dari pengunjung & tidak dihitung progres. */
  active: boolean
  options: VoteOption[]
}
export interface Interaction {
  id: string
  ownerId: string
  kind: Kind
  title: string
  description: string
  slug: string
  active: boolean
  start: string
  end: string
  options: string[]
  /**
   * Hanya untuk voting multi-pertanyaan: daftar pertanyaan dalam satu link.
   * Bila kosong/undefined, voting berlaku seperti dulu — satu pertanyaan
   * dengan `options`. `options` tetap diisi gabungan semua label pilihan
   * agar data lama, backend, dan CSV tetap bisa membaca voting ini.
   */
  questions?: VoteQuestion[]
  createdAt: string
  banner?: string
}
export interface Response {
  id: string
  iid: string
  name?: string
  choice?: string
  /** Voting multi-pertanyaan: jawaban per pertanyaan (id pertanyaan → label pilihan). `choice` tetap diisi ringkasannya. */
  choices?: Record<string, string>
  message?: string
  status: Status
  reply?: string
  shared?: boolean
  at: string
  /**
   * true bila pengirim memilih "Isi sebagai Anonymous" di form publik:
   * nama tidak diminta, tidak disimpan, dan ditampilkan sebagai "Anonim".
   * Untuk interaksi jenis 'anon' kolom ini selalu dianggap true.
   */
  anonymous?: boolean
  /**
   * Identitas terverifikasi pengirim voting (1 akun = 1 suara):
   * `google:<sub>` (atau `wa:<nomor62>` untuk data lama dari sebelum
   * metode OTP WhatsApp dihapus). Dipakai untuk menampilkan pesan
   * "sudah pernah voting" bila identitas yang sama mengisi lagi.
   */
  voterKey?: string
  /** Cara voter terverifikasi: Google (atau 'whatsapp' untuk data lama). */
  verifiedVia?: 'google' | 'whatsapp'
  /** Label tampil identitas terverifikasi (email / nomor tersamarkan untuk data lama). */
  verificationLabel?: string
  /**
   * Kiriman dari server (GET /responses/mine), bukan dari localStorage.
   * Judul/slug/jenis link ikut dari backend supaya kiriman yang dibuat di
   * perangkat lain tetap tampil meski linknya tidak ada di perangkat ini.
   */
  fromServer?: boolean
  interactionTitle?: string
  interactionSlug?: string
  interactionKind?: Kind
}

interface Store {
  user: User | null
  users: User[]
  interactions: Interaction[]
  responses: Response[]
  /** Sesi aktif; null bila belum login. */
  session: SessionInfo | null
  /** Kondisi tab saat ini (aktif / tidak aktif). */
  presence: Presence
  /** Status login ringkas: 'masuk' bila ada sesi aktif, selain itu 'keluar'. */
  loginStatus: 'masuk' | 'keluar'
  /** Jejak tab terakhir ditutup & logout terakhir. */
  sessionHistory: SessionHistory
  register: (u: { username: string; email: string; password: string; verificationToken?: string }) => string | null
  login: (id: string, password: string) => string | null
  /** Login/registrasi dengan profil terverifikasi dari Google Sign-In.
      Bila `credential` (ID token GIS) disertakan, token itu ditukar dengan
      JWT backend (POST /auth/google) supaya kiriman saat login tercatat
      user_id-nya dan tampil di riwayat server. */
  loginWithGoogle: (profile: GoogleProfile, credential?: string) => string | null
  logout: () => void
  /**
   * Ubah profil sendiri: foto, bio (maks. 160 karakter), username & email
   * (masing-masing 1x dalam 7 hari). Ganti email wajib menyertakan
   * `emailVerificationToken` — token sekali pakai dari verifikasi kode
   * OTP 5 digit ke email baru (lihat `emailOtpService`). Tanpa token,
   * ganti email ditolak; username/bio/foto tidak kena aturan ini.
   * Mengembalikan pesan error atau null.
   */
  updateProfile: (patch: { username?: string; email?: string; avatar?: string | null; bio?: string; emailVerificationToken?: string }) => string | null
  /**
   * Ganti password akun email (provider 'password'). Akun Google tidak
   * memakai password lokal — kembalikan error untuk akun Google.
   */
  changePassword: (currentPassword: string, newPassword: string) => string | null
  /**
   * Hapus akun sendiri beserta semua link & respons miliknya, lalu logout.
   * Akun email wajib menyertakan password saat ini sebagai konfirmasi.
   */
  deleteOwnAccount: (password?: string) => string | null
  adminCreateUser: (u: { username: string; email: string; password: string; verificationToken?: string }) => string | null
  updateUser: (id: string, patch: { username?: string; email?: string; avatar?: string }) => string | null
  removeUser: (id: string) => void
  addInteraction: (i: Omit<Interaction, 'id' | 'ownerId' | 'slug' | 'createdAt'>, ownerIdOverride?: string) => Interaction
  updateInteraction: (id: string, patch: Partial<Interaction>) => void
  removeInteraction: (id: string) => void
  /**
   * Kirim jawaban publik ke backend dan tunggu hasilnya. Layar
   * "terkirim" hanya boleh tampil bila `ok` — kegagalan (401 token
   * Google kedaluwarsa, 409 sudah voting, 422 verifikasi wajib,
   * jaringan putus) dikembalikan sebagai pesan untuk ditampilkan ke
   * pengisi, dan salinan lokal optimistis dibatalkan. `idToken`
   * adalah ID token Google sesi ini, dikirim sebagai
   * `verification.id_token` (kontrak backend pasca PR #51) dan tidak
   * pernah disimpan ke localStorage.
   */
  submit: (
    r: Omit<Response, 'id' | 'at' | 'status'>,
    opts?: { idToken?: string },
  ) => Promise<{ ok: true } | { ok: false; status?: number; message: string }>
  patchResponse: (id: string, patch: Partial<Response>) => void
  removeResponse: (id: string) => void
  /** true bila data contoh diminta eksplisit (tombol demo / ?demo=1). */
  demoMode: boolean
  /** Masukkan data contoh lokal; satu-satunya jalur seed sejak Tugas 5. */
  enableDemo: () => void
  /** Sumber data workspace terakhir: server, lokal, atau sedang memuat. */
  dataSource: DataSource
  /**
   * Pesan kegagalan sinkronisasi operasi tulis terakhir (422/502/
   * jaringan), ditampilkan sebagai banner yang bisa ditutup. null
   * berarti tidak ada kegagalan yang belum dibaca pengguna.
   */
  syncError: string | null
  clearSyncError: () => void
  /**
   * Jumlah operasi tulis milik pengguna ini yang menunggu di antrean
   * retry offline (gagal jaringan/5xx, dicoba ulang otomatis saat
   * online/berkala — lihat offlineQueue.ts, issue #61).
   */
  pendingWriteCount: number
  /**
   * Satu halaman daftar interaksi dari query server-side
   * (search/kind/active/page/limit). Mengembalikan null bila tidak ada
   * sesi server atau permintaan gagal — pemanggil jatuh kembali ke
   * daftar lokal. Baris hasil ikut digabung ke store supaya halaman
   * detailnya bisa dibuka.
   */
  queryInteractions: (q: InteractionsQuery) => Promise<import('./serverQuery').InteractionsPage<Interaction> | null>
  /** Agregat statistik dasbor dari server; null bila tidak tersedia. */
  fetchUserStats: () => Promise<UserStats | null>
}

const Ctx = createContext<Store>(null as never)
export const useStore = () => useContext(Ctx)

const uid = () => Math.random().toString(36).slice(2, 9)
const ago = (h: number) => new Date(Date.now() - h * 3600_000).toISOString()
const day = (d: number) => new Date(Date.now() + d * 86400_000).toISOString().slice(0, 10)

/**
 * Durasi link voting & saran kritik: paling lama 3 hari sejak link dibuat.
 * Pesan anonim tidak dibatasi. Batas dihitung dari tanggal pembuatan link
 * (createdAt), bukan dari tanggal mulai — link yang dibuat hari ini paling
 * lambat berakhir 3 hari lagi, walau tanggal mulainya diundur.
 */
export const MAX_LINK_DAYS = 3
/** Jenis link yang durasinya dibatasi 3 hari sejak dibuat. */
export const isCappedKind = (kind: Kind) => kind === 'vote' || kind === 'feedback'
/** Tambah N hari ke tanggal 'YYYY-MM-DD' (aritmetika tanggal lokal). */
export const addDays = (dateStr: string, days: number): string => {
  const [y, m, d] = dateStr.split('-').map(Number)
  const dt = new Date(y, m - 1, d + days)
  const p = (n: number) => String(n).padStart(2, '0')
  return `${dt.getFullYear()}-${p(dt.getMonth() + 1)}-${p(dt.getDate())}`
}
/** Tanggal terakhir link boleh berakhir: tanggal dibuat + 3 hari. */
export const linkMaxEndDate = (createdAt: string): string =>
  addDays(createdAt.slice(0, 10), MAX_LINK_DAYS)
/** True bila hari ini sudah lewat 3 hari sejak link dibuat (vote/feedback). */
export const linkPastMaxDuration = (it: Interaction): boolean => {
  if (!isCappedKind(it.kind) || !it.createdAt) return false
  return new Date().toISOString().slice(0, 10) > linkMaxEndDate(it.createdAt)
}

const seedUsers: (User & { password: string })[] = [
  { id: 'u1', username: 'admin', email: 'admin@forafa.app', role: 'Administrator', password: 'admin12345', provider: 'password' },
  { id: 'u2', username: 'forafa', email: 'rina@desa-mekar.id', role: 'User', password: 'forafa123', provider: 'password' },
  { id: 'u3', username: 'budi_rw', email: 'budi@rw05.id', role: 'User', password: 'budi12345', provider: 'password' },
]

const nowIso = () => new Date().toISOString()

function createSession(userId: string, provider: AuthProvider): SessionInfo {
  const now = nowIso()
  return { userId, provider, loginAt: now, lastSeenAt: now, tabOpenedAt: now }
}

/** Username valid (3-20: huruf, angka, underscore) yang diturunkan dari alamat email akun Google. */
function usernameFromEmail(email: string, taken: (candidate: string) => boolean): string {
  const base = (email.split('@')[0].toLowerCase().replace(/[^a-z0-9_]+/g, '_').replace(/^_+|_+$/g, '').slice(0, 20) || 'user').padEnd(3, '_')
  if (!taken(base)) return base
  for (let n = 2; ; n++) {
    const suffix = `_${n}`
    const candidate = base.slice(0, 20 - suffix.length) + suffix
    if (!taken(candidate)) return candidate
  }
}

const seedInteractions: Interaction[] = [
  { id: 'i1', ownerId: 'u2', kind: 'vote', title: 'Pilih nama taman baru RW 05', description: 'Warga memilih satu nama untuk taman yang baru diresmikan.', slug: 'taman-rw05', active: true, start: day(-3), end: day(10), options: ['Taman Mekar Asri', 'Taman Bhineka', 'Taman Sudirman Hijau', 'Taman Cahaya'], createdAt: ago(72) },
  { id: 'i2', ownerId: 'u2', kind: 'feedback', title: 'Kritik & Saran layanan posyandu', description: 'Sampaikan masukan agar layanan posyandu semakin nyaman.', slug: 'posyandu', active: true, start: day(-14), end: day(30), options: ['Jadwal', 'Fasilitas', 'Petugas'], createdAt: ago(200) },
  { id: 'i3', ownerId: 'u2', kind: 'anon', title: 'Kotak suara warga', description: 'Tulis apa saja tanpa menampilkan identitas Anda.', slug: 'kotak-suara', active: true, start: day(-30), end: day(60), options: [], createdAt: ago(400) },
  { id: 'i4', ownerId: 'u3', kind: 'vote', title: 'Pilih ketua RT baru', description: 'Pemilihan ketua RT periode 2026-2028.', slug: 'pilih-ketua-rt', active: true, start: day(-1), end: day(7), options: ['Pak Suryo', 'Bu Ratna', 'Pak Hasan'], createdAt: ago(24) },
  { id: 'i5', ownerId: 'u3', kind: 'feedback', title: 'Masukan kebersihan lingkungan', description: 'Sampaikan saran untuk program kebersihan RW.', slug: 'kebersihan-rw', active: true, start: day(-5), end: day(25), options: ['Jadwal', 'Peralatan', 'Petugas'], createdAt: ago(120) },
  {
    id: 'i6', ownerId: 'u3', kind: 'vote', title: 'Pemilihan pengurus RW 05', description: 'Satu link untuk memilih Ketua, Wakil Ketua, Sekretaris, dan Bendahara periode 2026-2028.',
    slug: 'pemilu-pengurus-rw05', active: true, start: day(-1), end: day(7),
    options: ['Pak Suryo', 'Bu Ratna', 'Pak Hasan', 'Dewi Lestari', 'Agus Santoso', 'Maya Putri', 'Rizal Fahmi', 'Sari Wulandari', 'Hendra Gunawan'],
    questions: [
      { id: 'q1', title: 'Ketua', active: true, options: [{ label: 'Pak Suryo', active: true }, { label: 'Bu Ratna', active: true }, { label: 'Pak Hasan', active: true }] },
      { id: 'q2', title: 'Wakil Ketua', active: true, options: [{ label: 'Dewi Lestari', active: true }, { label: 'Agus Santoso', active: true }] },
      { id: 'q3', title: 'Sekretaris', active: true, options: [{ label: 'Maya Putri', active: true }, { label: 'Rizal Fahmi', active: false }] },
      { id: 'q4', title: 'Bendahara', active: true, options: [{ label: 'Sari Wulandari', active: true }, { label: 'Hendra Gunawan', active: true }] },
    ],
    createdAt: ago(10),
  },
]

const names = ['Budi', 'Sari', 'Dewi', 'Agus', 'Maya', 'Hendra', 'Lina', 'Rizal', 'Tono', 'Putri', 'Yoga', 'Nia']
const seedResponses: Response[] = [
  ...names.map((n, k) => ({ id: 'v' + k, iid: 'i1', name: n, choice: seedInteractions[0].options[[0, 0, 1, 0, 2, 1, 0, 3, 1, 0, 2, 0][k]], status: 'Baru' as Status, at: ago(k * 5 + 1) })),
  { id: 'f1', iid: 'i2', name: 'Bu Ani', message: 'Jadwal posyandu sering bentrok dengan jam kerja, mohon ada sesi sore.', status: 'Baru', at: ago(2) },
  { id: 'f2', iid: 'i2', name: 'Pak Dedi', message: 'Ruang tunggu kurang kursi untuk lansia.', status: 'Dibaca', at: ago(20) },
  { id: 'f3', iid: 'i2', name: 'Mita', message: 'Petugas sangat ramah, terima kasih!', status: 'Selesai', reply: 'Terima kasih atas apresiasinya, Bu Mita.', at: ago(60) },
  { id: 'f4', iid: 'i2', name: 'Joko', message: 'Tolong tambah papan informasi jadwal imunisasi.', status: 'Diproses', reply: 'Sedang kami siapkan minggu ini.', at: ago(90) },
  { id: 'f5', iid: 'i2', name: 'Wati', message: '[Jadwal] Mohon ada sesi sore untuk posyandu.', status: 'Diproses', reply: 'Baik, mulai bulan depan kami buka sesi sore tiap Rabu.', at: ago(120) },
  { id: 'f6', iid: 'i2', name: 'Slamet', message: 'Mohon jadwal ronda malam diumumkan di grup.', status: 'Selesai', reply: 'Sudah diumumkan, terima kasih masukannya.', at: ago(200) },
  { id: 'a1', iid: 'i3', message: 'Lampu jalan di gang mawar sudah seminggu mati.', status: 'Baru', at: ago(4) },
  { id: 'a2', iid: 'i3', message: 'Iuran kebersihan sebaiknya dilaporkan terbuka tiap bulan.', status: 'Dibaca', at: ago(30) },
  { id: 'v30', iid: 'i6', name: 'Wati', choice: 'Ketua: Bu Ratna; Wakil Ketua: Dewi Lestari; Sekretaris: Maya Putri; Bendahara: Sari Wulandari', choices: { q1: 'Bu Ratna', q2: 'Dewi Lestari', q3: 'Maya Putri', q4: 'Sari Wulandari' }, status: 'Baru', at: ago(2) },
  { id: 'v31', iid: 'i6', name: 'Slamet', choice: 'Ketua: Pak Suryo; Wakil Ketua: Agus Santoso; Sekretaris: Maya Putri; Bendahara: Hendra Gunawan', choices: { q1: 'Pak Suryo', q2: 'Agus Santoso', q3: 'Maya Putri', q4: 'Hendra Gunawan' }, status: 'Baru', at: ago(4) },
  { id: 'v20', iid: 'i4', name: 'Wati', choice: 'Bu Ratna', status: 'Baru', at: ago(3) },
  { id: 'v21', iid: 'i4', name: 'Slamet', choice: 'Pak Suryo', status: 'Baru', at: ago(5) },
  { id: 'v22', iid: 'i4', name: 'Dwi', choice: 'Bu Ratna', status: 'Baru', at: ago(8) },
  { id: 'fb10', iid: 'i5', name: 'Pak Bambang', message: 'Perlu tambah tempat sampah di depan masjid.', status: 'Baru', at: ago(6) },
]

const API_BASE = '/api/v1'

const getAuthHeaders = (): Record<string, string> => {
  const token = sessionStorage.getItem('fa_token')
  return token ? { Authorization: `Bearer ${token}` } : {}
}

const apiCall = async (path: string, options: RequestInit = {}) => {
  try {
    return await fetch(`${API_BASE}${path}`, {
      ...options,
      headers: {
        'Content-Type': 'application/json',
        ...getAuthHeaders(),
        ...(options.headers || {}),
      },
    })
  } catch {
    return null
  }
}

/** Simpan JWT backend ke sessionStorage — dipakai semua apiCall
    berikutnya (termasuk submit publik, supaya kiriman tercatat
    user_id-nya). Sesi ini hanya hidup selama tab terbuka: pagehide
    menghapus fa_token (lihat di bawah). */
const storeBackendToken = (accessToken: unknown): boolean => {
  if (typeof accessToken !== 'string' || !accessToken) return false
  try {
    sessionStorage.setItem('fa_token', accessToken)
    return true
  } catch {
    return false
  }
}

/**
 * Tukar kredensial akun dengan JWT backend. Best-effort dan tidak
 * memblokir: backend yang tidak terjangkau, atau akun yang belum ada di
 * backend, tidak mengganggu login lokal — aplikasi tetap jalan penuh
 * dengan data lokal, hanya riwayat server yang tidak tersedia.
 */
const backendLoginPassword = async (id: string, password: string): Promise<boolean> => {
  try {
    const res = await fetch(`${API_BASE}/auth/login`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ id, password }),
    })
    if (!res.ok) return false
    const data = await res.json().catch(() => null)
    return storeBackendToken(data?.access_token)
  } catch {
    return false
  }
}

/** Tukar ID token Google (GIS) dengan JWT backend (POST /auth/google). */
const backendLoginGoogle = async (credential: string): Promise<boolean> => {
  try {
    const res = await fetch(`${API_BASE}/auth/google`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ credential }),
    })
    if (!res.ok) return false
    const data = await res.json().catch(() => null)
    return storeBackendToken(data?.access_token)
  } catch {
    return false
  }
}

/** Buatkan akun yang sama di backend (lalu login) supaya akun baru juga
    punya riwayat server. Best-effort seperti backendLoginPassword. */
const backendRegister = async (u: { username: string; email: string; password: string; verificationToken?: string }): Promise<boolean> => {
  try {
    const res = await fetch(`${API_BASE}/auth/register`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        username: u.username,
        email: u.email,
        password: u.password,
        ...(u.verificationToken ? { verification_token: u.verificationToken } : {}),
      }),
    })
    if (!res.ok) return false
    return backendLoginPassword(u.email, u.password)
  } catch {
    return false
  }
}

function load<T>(key: string, fallback: T, storage: Storage = localStorage): T {
  try {
    const raw = storage.getItem(key)
    return raw ? (JSON.parse(raw) as T) : fallback
  } catch {
    return fallback
  }
}

/**
 * Jenis navigasi pemuatan halaman ini (Navigation Timing API, dengan
 * fallback ke `performance.navigation` lama): `'reload'` bila pengguna
 * memuat ulang halaman (refresh), `'navigate'` untuk pemuatan baru
 * (tab baru/duplikat, ketik URL, datang dari situs lain), dan
 * `'back_forward'` untuk tombol Back/forward. Bila API tidak tersedia,
 * dianggap navigasi baru supaya sesi tetap berakhir (perilaku lama).
 */
function navigationType(): string {
  try {
    const entries = performance.getEntriesByType?.('navigation') as PerformanceNavigationTiming[] | undefined
    if (entries && entries.length > 0 && entries[0].type) return entries[0].type
    const legacy = (performance as unknown as { navigation?: { type?: number } }).navigation
    if (legacy && legacy.type === 1) return 'reload'
    if (legacy && typeof legacy.type === 'number') return 'navigate'
  } catch {
    // API tidak tersedia — diperlakukan sebagai navigasi baru di bawah.
  }
  return 'navigate'
}

export function StoreProvider({ children }: { children: ReactNode }) {
  // Tugas 5: kunjungan pertama mulai KOSONG. Data contoh hanya masuk
  // lewat mode demo eksplisit (tombol di halaman login atau ?demo=1),
  // supaya yang tampil di aplikasi adalah data hasil alur aplikasi
  // sendiri, bukan mock. Data lokal yang sudah ada tidak disentuh.
  const [demoMode, setDemoMode] = useState(() => demoRequested(location.search, localStorage.getItem('fa_demo')))
  const [dataSource, setDataSource] = useState<DataSource>('lokal')
  const [syncError, setSyncError] = useState<string | null>(null)
  const [pendingWrites, setPendingWrites] = useState(0)
  const [users, setUsers] = useState<User[]>(() => load('fa_users', demoMode ? seedUsers : []))
  const [sessionId, setSessionId] = useState<string | null>(() => load('fa_session', null, sessionStorage))
  const [session, setSession] = useState<SessionInfo | null>(() => load('fa_session_info', null, sessionStorage))
  const [sessionHistory, setSessionHistory] = useState<SessionHistory>(() => load('fa_session_history', { lastTabClosedAt: null, lastLogoutAt: null }))
  const [presence, setPresence] = useState<Presence>(() => (typeof document !== 'undefined' && document.visibilityState === 'visible' ? 'online' : 'inactive'))
  const [interactions, setInteractions] = useState(() => load('fa_inter', demoMode ? seedInteractions : []))
  const [responses, setResponses] = useState(() => load('fa_resp', demoMode ? seedResponses : []))
  const tabInitRef = useRef(false)

  useEffect(() => localStorage.setItem('fa_users', JSON.stringify(users)), [users])
  // Sesi disimpan di sessionStorage. Memuat ulang halaman (refresh)
  // TIDAK mengakhiri sesi — sesi dipulihkan dari sessionStorage saat
  // halaman dimuat lagi (lihat kondisi tab di bawah). Yang mengakhiri
  // sesi: menutup tab (sessionStorage ikut terhapus), pindah ke situs
  // lain lalu kembali lewat navigasi baru, tab duplikat, dan tombol
  // Back/forward (lihat penanganan pageshow).
  useEffect(() => sessionStorage.setItem('fa_session', JSON.stringify(sessionId)), [sessionId])
  useEffect(() => {
    if (session) sessionStorage.setItem('fa_session_info', JSON.stringify(session))
    else sessionStorage.removeItem('fa_session_info')
  }, [session])
  // Bersihkan sesi warisan versi lama yang tersimpan permanen di localStorage,
  // agar tidak ada sesi lama yang hidup lagi setelah perubahan ini.
  useEffect(() => {
    try {
      localStorage.removeItem('fa_session')
      localStorage.removeItem('fa_session_info')
      localStorage.removeItem('fa_token')
    } catch {
      // Penyimpanan tidak tersedia — tidak ada yang perlu dibersihkan.
    }
  }, [])
  useEffect(() => localStorage.setItem('fa_session_history', JSON.stringify(sessionHistory)), [sessionHistory])
  useEffect(() => localStorage.setItem('fa_inter', JSON.stringify(interactions)), [interactions])
  useEffect(() => localStorage.setItem('fa_resp', JSON.stringify(responses)), [responses])

  // --- Kondisi akun saat tab dibuka / ditutup ---------------------------------
  // Memuat ulang halaman (refresh) TIDAK mengakhiri sesi: pemuatan dengan
  // jenis navigasi 'reload' memulihkan sesi dari sessionStorage (hanya
  // stempel waktunya disegarkan, seperti dulu). Sebaliknya, pemuatan baru
  // — tab baru/duplikat, ketik URL, datang dari situs lain, atau tombol
  // Back/forward — mengakhiri sesi: kunci sesi dihapus dan pengguna harus
  // login kembali. Blok ini hanya berjalan sekali saat provider dipasang
  // (tab dibuka / halaman dimuat), dan membuatkan info sesi bila ID sesi
  // ada tetapi info sesinya belum ada.
  useEffect(() => {
    if (tabInitRef.current) return
    tabInitRef.current = true
    if (navigationType() !== 'reload' && sessionId) {
      // Bukan refresh: sesi dari pemuatan sebelumnya sudah berakhir.
      try {
        sessionStorage.removeItem('fa_session')
        sessionStorage.removeItem('fa_session_info')
        sessionStorage.removeItem('fa_token')
      } catch {
        // Penyimpanan tidak tersedia — tidak ada sesi yang perlu diakhiri.
      }
      disableGoogleAutoSelect()
      setSessionId(null)
      setSession(null)
      return
    }
    const openedAt = nowIso()
    setSession((prev) => {
      if (!sessionId) return prev
      if (prev && prev.userId === sessionId) {
        return { ...prev, tabOpenedAt: openedAt, lastSeenAt: openedAt }
      }
      const u = users.find((x) => x.id === sessionId)
      if (!u) return prev
      return { ...createSession(u.id, u.provider ?? 'password'), tabOpenedAt: openedAt }
    })
    // Hanya dijalankan sekali saat provider dipasang (tab dibuka).
    // eslint-disable-next-line react-hooks/exhaustive-deps
  }, [])

  // Tab terlihat / disembunyikan, jendela fokus / tidak fokus → presence + lastSeen.
  // Halaman dibongkar (pagehide/beforeunload: tab ditutup, halaman dimuat
  // ulang, atau pindah ke situs lain) → catat waktu tutupnya ke localStorage
  // secara sinkron. Sesi TIDAK dihapus di sini: kunci sesi dibiarkan di
  // sessionStorage, dan pemuatan berikutnya yang memutuskan — refresh
  // ('reload') memulihkan sesi, pemuatan baru mengakhirinya (lihat kondisi
  // tab di atas). Menutup tab tetap mengakhiri sesi karena browser
  // menghapus sessionStorage tab itu. Pengecualian: bila halaman hanya
  // masuk back-forward cache (pagehide dengan persisted=true), penghapusan
  // ditunda sampai halaman dipulihkan lagi (lihat onPageShow), karena
  // halaman yang sama akan hidup kembali.
  useEffect(() => {
    const markSeen = (p: Presence) => {
      setPresence(p)
      if (p === 'online') setSession((prev) => (prev ? { ...prev, lastSeenAt: nowIso() } : prev))
    }
    const onVisibility = () => markSeen(document.visibilityState === 'visible' ? 'online' : 'inactive')
    const onFocus = () => markSeen('online')
    const onBlur = () => markSeen('inactive')
    const endSessionNow = () => {
      try {
        sessionStorage.removeItem('fa_session')
        sessionStorage.removeItem('fa_session_info')
        sessionStorage.removeItem('fa_token')
      } catch {
        // Penyimpanan tidak tersedia — tidak ada sesi yang perlu diakhiri.
      }
    }
    const onPageHide = (e: Event) => {
      const closedAt = nowIso()
      const persisted = (e as PageTransitionEvent).persisted === true
      try {
        const history = load<SessionHistory>('fa_session_history', { lastTabClosedAt: null, lastLogoutAt: null })
        localStorage.setItem('fa_session_history', JSON.stringify({ ...history, lastTabClosedAt: closedAt }))
        if (persisted) {
          const info = load<SessionInfo | null>('fa_session_info', null, sessionStorage)
          if (info) sessionStorage.setItem('fa_session_info', JSON.stringify({ ...info, lastSeenAt: closedAt }))
        }
      } catch {
        // Penyimpanan tidak tersedia — kondisi tab tidak tercatat.
      }
      // Kunci sesi sengaja dibiarkan di sessionStorage (lihat komentar di
      // atas): pemuatan berikutnya yang memutuskan berdasarkan jenis
      // navigasinya — refresh memulihkan sesi, pemuatan baru mengakhirinya.
      setSessionHistory((prev) => ({ ...prev, lastTabClosedAt: closedAt }))
    }
    const onPageShow = (e: Event) => {
      if ((e as PageTransitionEvent).persisted !== true) return
      // Halaman dipulihkan dari back-forward cache (mis. lewat tombol Back):
      // pengguna sudah meninggalkan aplikasi, jadi sesi dianggap berakhir —
      // bersihkan sesi dan keluarkan pengguna ke halaman login.
      endSessionNow()
      disableGoogleAutoSelect()
      setSession(null)
      setSessionId(null)
    }
    document.addEventListener('visibilitychange', onVisibility)
    window.addEventListener('focus', onFocus)
    window.addEventListener('blur', onBlur)
    window.addEventListener('pagehide', onPageHide)
    window.addEventListener('beforeunload', onPageHide)
    window.addEventListener('pageshow', onPageShow)
    return () => {
      document.removeEventListener('visibilitychange', onVisibility)
      window.removeEventListener('focus', onFocus)
      window.removeEventListener('blur', onBlur)
      window.removeEventListener('pagehide', onPageHide)
      window.removeEventListener('beforeunload', onPageHide)
      window.removeEventListener('pageshow', onPageShow)
    }
  }, [])

  // Sinkronisasi antar-tab: data pengguna tersinkron lewat localStorage.
  // Sesi TIDAK ikut tersinkron — sesi tersimpan di sessionStorage yang
  // terpisah untuk tiap tab, jadi setiap tab mempunyai sesinya sendiri dan
  // login/logout di satu tab tidak memengaruhi tab lain.
  useEffect(() => {
    const onStorage = (e: StorageEvent) => {
      if (e.key === 'fa_users' && e.newValue) setUsers(JSON.parse(e.newValue) as typeof users)
    }
    window.addEventListener('storage', onStorage)
    return () => window.removeEventListener('storage', onStorage)
  }, [])

  // Bersihkan info sesi bila ID sesi hilang (logout / akun dihapus).
  useEffect(() => {
    if (!sessionId) setSession((prev) => (prev ? null : prev))
  }, [sessionId])


  // --- Antrean retry offline operasi tulis (issue #61) --------------------
  // Operasi tulis yang gagal jaringan/5xx disimpan persisten tanpa token
  // (offlineQueue.ts) dan dikirim ulang di sini: saat provider dipasang,
  // saat browser kembali online, dan berkala tiap 15 detik (backoff per
  // item tetap dihormati processWriteQueue). Hanya item milik pengguna
  // yang sedang login dan hanya bila ada token server — header
  // Authorization diambil segar oleh apiCall dari sessionStorage, tidak
  // pernah dari antrean. Item yang akhirnya ditolak permanen (4xx) atau
  // kehabisan percobaan ditampilkan sebagai banner, tidak hilang senyap.
  const flushingWritesRef = useRef(false)
  useEffect(() => {
    setPendingWrites(pendingWriteCount(loadWriteQueue(), sessionId))
    if (!sessionId) return
    let cancelled = false
    const flush = async () => {
      if (flushingWritesRef.current || cancelled) return
      if (!sessionStorage.getItem('fa_token')) return
      const snapshot = loadWriteQueue()
      if (pendingWriteCount(snapshot, sessionId) === 0) return
      flushingWritesRef.current = true
      try {
        const result = await processWriteQueue(snapshot, sessionId, async (item) => {
          const res = await apiCall(item.path, {
            method: item.method,
            headers: { 'Idempotency-Key': item.id },
            ...(item.body !== null ? { body: item.body } : {}),
          })
          if (!res) return null
          return { status: res.status, body: await res.json().catch(() => null) }
        })
        // Gabungkan dengan antrean terkini: item yang masuk/berubah
        // selama pengiriman berjalan tidak boleh tertimpa hasil putaran ini.
        const current = loadWriteQueue()
        const snapshotById = new Map(snapshot.map((q) => [q.id, q]))
        const changedDuringFlush = current.filter((q) => {
          const before = snapshotById.get(q.id)
          return !before || before.body !== q.body || before.path !== q.path || before.method !== q.method
        })
        const changedIds = new Set(changedDuringFlush.map((q) => q.id))
        const merged = [...result.queue.filter((q) => !changedIds.has(q.id)), ...changedDuringFlush]
        saveWriteQueue(merged)
        if (!cancelled) {
          setPendingWrites(pendingWriteCount(merged, sessionId))
          const firstDropped = result.dropped[0]
          if (firstDropped) {
            const base = writeErrorMessage(firstDropped.item.action, firstDropped.status, firstDropped.body)
            setSyncError(
              firstDropped.reason === 'exhausted'
                ? `${base} Operasi ini sudah dicoba ulang berkali-kali dari antrean offline dan akhirnya dihentikan; periksa data Anda lalu simpan ulang bila perlu.`
                : base,
            )
          }
        }
      } finally {
        flushingWritesRef.current = false
      }
    }
    void flush()
    const timer = setInterval(() => void flush(), 15_000)
    const onOnline = () => void flush()
    window.addEventListener('online', onOnline)
    return () => {
      cancelled = true
      clearInterval(timer)
      window.removeEventListener('online', onOnline)
    }
  }, [sessionId])

  // --- Muat link & respons pemilik dari REST API (Tugas 5) -----------------
  // Token backend didapat tak serempak setelah login, jadi pemuatan dicoba
  // beberapa kali dengan jeda pendek. Hasil server digabung per id (server
  // menang); baris lokal yang belum tersinkron tetap dipertahankan. Bila
  // server tidak terjangkau atau token tidak ada, dataSource tetap 'lokal'
  // dan antarmuka menyatakannya terbuka — tidak ada klaim cloud palsu.
  useEffect(() => {
    if (!sessionId) { setDataSource('lokal'); return }
    let cancelled = false
    const loadFromApi = async (): Promise<boolean> => {
      if (!sessionStorage.getItem('fa_token')) return false
      setDataSource('memuat')
      // Muat awal ini untuk detail, notifikasi, dan respons pemilik.
      // Pencarian/filter/paginasi daftar TIDAK lagi bergantung padanya:
      // Listing memakai query server-side per halaman (queryInteractions)
      // dan statistik dasbor memakai agregat /analytics/user-stats.
      // Tidak ada lagi satu permintaan ber-limit raksasa: daftar link
      // diikuti halaman demi halaman (page/limit/total_pages server,
      // halaman lanjutan paralel terbatas), lalu respons tiap link
      // dimuat paralel dengan konkurensi terbatas — bukan berurutan
      // satu per satu — dan tiap link mengikuti paginasi responsnya
      // sendiri. Link yang responsnya gagal dimuat dilewati (data
      // lokalnya tetap tampil), sama seperti perilaku sebelumnya.
      const rows = await fetchAllPages(async (page) => {
        const res = await apiCall(buildInteractionsPath({ limit: INITIAL_INTERACTIONS_PAGE_SIZE, page }))
        if (!res || !res.ok) return null
        return parseInteractionsPage<unknown>(await res.json().catch(() => null))
      }, RESPONSE_LOAD_CONCURRENCY)
      if (!rows || cancelled) return false
      const serverInteractions = rows
        .map((r) => interactionFromApi(r, sessionId))
        .filter((x): x is Interaction => x !== null)
      const responsesPerLink = await mapWithConcurrency(
        serverInteractions,
        RESPONSE_LOAD_CONCURRENCY,
        async (it): Promise<Response[]> => {
          const linkRows = await fetchAllPages(async (page) => {
            const rr = await apiCall(buildInteractionResponsesPath(it.id, page))
            if (!rr || !rr.ok) return null
            return parsePageEnvelope<unknown>(await rr.json().catch(() => null))
          })
          if (!linkRows) return []
          return linkRows
            .map((row) => responseFromApi(row))
            .filter((x): x is Response => x !== null)
        },
      )
      const serverResponses = responsesPerLink.flat()
      if (cancelled) return true
      setInteractions((prev) => mergeById(prev, serverInteractions))
      setResponses((prev) => mergeById(prev, serverResponses))
      setDataSource('server')
      return true
    }
    // Jendela coba ulang harus lebih panjang dari latensi login backend
    // produksi (teramati belasan detik): token yang tiba sesudah jendela
    // habis membuat workspace selamanya mengklaim sumber lokal padahal
    // sesi server ada. Berhenti mencoba begitu satu muatan berhasil.
    let loaded = false
    const timers = [0, 800, 2000, 5000, 10000, 20000, 35000].map((ms) => setTimeout(() => {
      if (loaded || cancelled) return
      void loadFromApi().then((ok) => {
        if (ok) loaded = true
        else if (!cancelled && ms === 35000) setDataSource('lokal')
      })
    }, ms))
    return () => { cancelled = true; timers.forEach(clearTimeout) }
  }, [sessionId])

  const store = useMemo<Store>(() => {
    /**
     * Periksa hasil operasi tulis ke server dan tampilkan kegagalannya.
     * Sebelumnya hasil apiCall tulis diabaikan (best-effort senyap),
     * sehingga penolakan 422 tampil seperti berhasil padahal data hanya
     * ada lokal. Tanpa token server (mode lokal/demo yang sah) kegagalan
     * tetap senyap — lihat shouldSurfaceWriteError.
     */
    const reportWrite = async (
      action: string,
      pending: Promise<Awaited<ReturnType<typeof fetch>> | null>,
      queueInput?: { path: string; method: string; body: string | null; dedupeKey?: string },
    ): Promise<void> => {
      if (!shouldSurfaceWriteError(Boolean(sessionStorage.getItem('fa_token')))) return
      const res = await pending
      if (res?.ok) return
      const status = res ? res.status : null
      const body = res ? await res.json().catch(() => null) : null
      // Gagal jaringan/5xx: simpan ke antrean retry offline (tanpa
      // token; badan berrahasia seperti password ditolak enqueueWrite)
      // dan beri tahu pengguna operasinya akan dicoba ulang otomatis,
      // bukan hilang. Penolakan 4xx tetap banner seperti sebelumnya.
      if (queueInput && isRetryableWriteStatus(status)) {
        const queued = enqueueWrite(loadWriteQueue(), {
          action,
          path: queueInput.path,
          method: queueInput.method,
          body: queueInput.body,
          ownerId: sessionId,
          dedupeKey: queueInput.dedupeKey ?? null,
          lastStatus: status,
        })
        if (queued) {
          saveWriteQueue(queued)
          const count = pendingWriteCount(queued, sessionId)
          setPendingWrites(count)
          setSyncError(
            `${action} belum tersimpan di server (${status === null ? 'server tidak terjangkau' : `HTTP ${status}`}). ` +
              `Operasi disimpan di antrean offline perangkat ini (${count} menunggu) dan akan dicoba ulang otomatis saat koneksi pulih. Data lokal Anda tidak hilang.`,
          )
          return
        }
      }
      setSyncError(writeErrorMessage(action, status, body))
    }
    const writeCall = (action: string, path: string, options: RequestInit = {}, dedupeKey?: string): void => {
      void reportWrite(action, apiCall(path, options), {
        path,
        method: options.method ?? 'GET',
        body: typeof options.body === 'string' ? options.body : null,
        dedupeKey,
      })
    }

    const user = users.find((u) => u.id === sessionId) ?? null
    const startSession = (u: User) => {
      setSessionId(u.id)
      setSession(createSession(u.id, u.provider ?? 'password'))
    }
    return {
      user,
      users,
      interactions,
      responses,
      session: session && session.userId === sessionId ? session : null,
      presence,
      loginStatus: user ? 'masuk' : 'keluar',
      sessionHistory,
      demoMode,
      dataSource,
      syncError,
      clearSyncError: () => setSyncError(null),
      pendingWriteCount: pendingWrites,
      queryInteractions: async (q) => {
        if (!sessionStorage.getItem('fa_token') || !sessionId) return null
        const res = await apiCall(buildInteractionsPath(q))
        if (!res || !res.ok) return null
        const parsed = parseInteractionsPage<unknown>(await res.json().catch(() => null))
        if (!parsed) return null
        const mapped = parsed.rows
          .map((r) => interactionFromApi(r, sessionId))
          .filter((x): x is Interaction => x !== null)
        setInteractions((prev) => mergeById(prev, mapped))
        return { ...parsed, rows: mapped }
      },
      fetchUserStats: async () => {
        if (!sessionStorage.getItem('fa_token')) return null
        const res = await apiCall('/analytics/user-stats')
        if (!res || !res.ok) return null
        return parseUserStats(await res.json().catch(() => null))
      },
      enableDemo: () => {
        try { localStorage.setItem('fa_demo', '1') } catch { /* abaikan */ }
        setDemoMode(true)
        setUsers((prev) => mergeById(seedUsers, prev))
        setInteractions((prev) => mergeById(seedInteractions, prev))
        setResponses((prev) => mergeById(seedResponses, prev))
      },
      register: ({ username, email, password, verificationToken }) => {
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return 'Format email tidak valid.'
        if (!/^[a-z0-9_]{3,20}$/i.test(username)) return 'Username 3-20 karakter: huruf, angka, underscore.'
        if (!checkPasswordRequirements(password).valid) return PASSWORD_REQUIREMENTS_MESSAGE
        // Pendaftaran email wajib lewat verifikasi OTP: token sekali pakai
        // dari POST /auth/email-otp/verify (kode 5 digit dari
        // forafagroup@gmail.com). Tanpa token, akun tidak dibuat — tidak
        // ada jalur demo. Akun Google tidak lewat sini (loginWithGoogle).
        if (!verificationToken) return 'Verifikasi email wajib: minta kode 5 digit ke email Anda dan verifikasi dulu sebelum daftar.'
        if (users.some((u) => u.email === email || u.username.toLowerCase() === username.toLowerCase())) return 'Email atau username sudah terdaftar.'
        const u = { id: uid(), username, email, role: 'User' as Role, password, provider: 'password' as AuthProvider }
        setUsers((p) => [...p, u])
        startSession(u)
        // Buatkan akun yang sama di backend (best-effort) supaya riwayat
        // server tersedia untuk akun ini — lihat backendRegister.
        void backendRegister({ username, email, password, verificationToken })
        return null
      },
      login: (id, password) => {
        const u = users.find((x) => (x.email === id || x.username === id) && (x as never as { password: string }).password === password)
        if (!u) return 'Email/username atau password salah.'
        startSession(u)
        // Tukar kredensial dengan JWT backend (best-effort): tanpa ini,
        // kiriman tidak tercatat user_id-nya dan riwayat server kosong.
        void backendLoginPassword(id, password)
        return null
      },
      loginWithGoogle: (profile, credential) => {
        if (!profile.email || !profile.googleId) return 'Profil Google tidak lengkap (email tidak tersedia).'
        if (!profile.emailVerified) return 'Email Google Anda belum terverifikasi.'
        const existing = users.find((u) => u.googleId === profile.googleId || u.email.toLowerCase() === profile.email.toLowerCase())
        if (existing) {
          // Tautkan akun lama dengan Google & lengkapi foto profil bila belum ada.
          const linked: User = { ...existing, provider: 'google', googleId: profile.googleId, avatar: existing.avatar ?? profile.picture }
          setUsers((p) => p.map((u) => (u.id === existing.id ? { ...u, provider: 'google', googleId: profile.googleId, avatar: u.avatar ?? profile.picture } : u)))
          startSession(linked)
          if (credential) void backendLoginGoogle(credential)
          return null
        }
        const username = usernameFromEmail(profile.email, (c) => users.some((u) => u.username.toLowerCase() === c.toLowerCase()))
        // Akun Google tidak memakai password lokal: isi dengan nilai acak yang
        // tidak diketahui siapa pun agar login password tidak bisa menebaknya.
        const u = { id: uid(), username, email: profile.email, role: 'User' as Role, password: `google:${uid()}${uid()}${uid()}`, provider: 'google' as AuthProvider, googleId: profile.googleId, avatar: profile.picture }
        setUsers((p) => [...p, u])
        startSession(u)
        if (credential) void backendLoginGoogle(credential)
        return null
      },
      logout: () => {
        disableGoogleAutoSelect()
        try {
          sessionStorage.removeItem('fa_token')
        } catch {
          // Penyimpanan tidak tersedia — tidak ada token yang perlu dihapus.
        }
        setSessionHistory((prev) => ({ ...prev, lastLogoutAt: nowIso() }))
        setSession(null)
        setSessionId(null)
      },
      updateProfile: (patch) => {
        const me = users.find((u) => u.id === sessionId)
        if (!me) return 'Anda belum login.'
        const { username, email, avatar, bio, emailVerificationToken } = patch
        const now = Date.now()
        const nextDate = (changedAt?: string | null) =>
          changedAt ? new Date(new Date(changedAt).getTime() + PROFILE_CHANGE_COOLDOWN_MS) : null
        if (username !== undefined && username !== me.username) {
          if (!/^[a-z0-9_]{3,20}$/i.test(username)) return 'Username 3-20 karakter: huruf, angka, underscore.'
          if (users.some((u) => u.id !== me.id && u.username.toLowerCase() === username.toLowerCase())) return 'Username sudah digunakan.'
          const next = nextDate(me.usernameChangedAt)
          if (next && now < next.getTime()) {
            return `Username baru bisa diganti lagi pada ${next.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })} (1x dalam 7 hari).`
          }
        }
        if (email !== undefined && email !== me.email) {
          if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return 'Format email tidak valid.'
          if (users.some((u) => u.id !== me.id && u.email === email)) return 'Email sudah digunakan.'
          const next = nextDate(me.emailChangedAt)
          if (next && now < next.getTime()) {
            return `Email baru bisa diganti lagi pada ${next.toLocaleDateString('id-ID', { day: 'numeric', month: 'short', year: 'numeric' })} (1x dalam 7 hari).`
          }
          // Ganti email wajib membuktikan kepemilikan email baru: token
          // sekali pakai dari verifikasi kode OTP 5 digit yang dikirim
          // ke email baru (tanpa kode demo). Tanpa token, email tidak
          // diganti — username/bio/foto tetap bisa disimpan terpisah.
          if (!emailVerificationToken) {
            return 'Ganti email wajib verifikasi: minta kode 5 digit ke email baru Anda dan verifikasi dulu sebelum menyimpan.'
          }
        }
        if (bio !== undefined && bioLength(bio) > BIO_MAX_LENGTH) return `Bio maksimal ${BIO_MAX_LENGTH} karakter.`
        const applied: Partial<User> = {}
        if (username !== undefined && username !== me.username) {
          applied.username = username
          applied.usernameChangedAt = new Date(now).toISOString()
        }
        if (email !== undefined && email !== me.email) {
          applied.email = email
          applied.emailChangedAt = new Date(now).toISOString()
        }
        if (avatar !== undefined) applied.avatar = avatar ?? undefined
        if (bio !== undefined) applied.bio = bio.trim() === '' ? undefined : bio.trim()
        if (Object.keys(applied).length === 0) return 'Tidak ada perubahan untuk disimpan.'
        setUsers((p) => p.map((u) => (u.id === me.id ? { ...u, ...applied } : u)))

        // Sinkronisasi ke backend (PATCH /users/{id} menegakkan aturan
        // yang sama: cooldown 7 hari, bio maks. 160 karakter, dan ganti
        // email wajib token verifikasi OTP bila SMTP dikonfigurasi).
        writeCall('Penyimpanan profil', `/users/${me.id}`, {
          method: 'PATCH',
          body: JSON.stringify({
            ...(applied.username ? { username: applied.username } : {}),
            ...(applied.email ? { email: applied.email, ...(emailVerificationToken ? { email_verification_token: emailVerificationToken } : {}) } : {}),
            ...(avatar !== undefined ? { avatar: avatar ?? null } : {}),
            ...(bio !== undefined ? { bio: applied.bio ?? null } : {}),
          }),
        }, `user:${me.id}`)

        return null
      },
      changePassword: (currentPassword, newPassword) => {
        const me = users.find((u) => u.id === sessionId)
        if (!me) return 'Anda belum login.'
        if (me.provider !== 'password') return 'Akun ini login dengan Google, jadi tidak punya password lokal. Password diatur di akun Google Anda.'
        if ((me as never as { password: string }).password !== currentPassword) return 'Password lama salah.'
        if (!checkPasswordRequirements(newPassword).valid) return PASSWORD_REQUIREMENTS_MESSAGE
        if (newPassword === currentPassword) return 'Password baru harus berbeda dari password lama.'
        setUsers((p) => p.map((u) => (u.id === me.id ? { ...u, password: newPassword } : u)))

        // Sinkronisasi ke backend (wajib menyertakan password lama).
        writeCall('Penggantian password', `/users/${me.id}`, {
          method: 'PATCH',
          body: JSON.stringify({ password: newPassword, current_password: currentPassword }),
        }, `user:${me.id}`)

        return null
      },
      deleteOwnAccount: (password) => {
        const me = users.find((u) => u.id === sessionId)
        if (!me) return 'Anda belum login.'
        if (me.provider === 'password' && (me as never as { password: string }).password !== password) {
          return 'Password salah. Penghapusan akun dibatalkan.'
        }
        const userInteractionIds = interactions.filter((i) => i.ownerId === me.id).map((i) => i.id)
        setUsers((p) => p.filter((u) => u.id !== me.id))
        setInteractions((p) => p.filter((i) => i.ownerId !== me.id))
        setResponses((p) => p.filter((r) => !userInteractionIds.includes(r.iid)))
        setSession(null)
        setSessionId(null)

        // Sinkronisasi ke backend (DELETE /users/{id} mengizinkan hapus akun sendiri).
        writeCall('Penghapusan akun', `/users/${me.id}`, { method: 'DELETE' }, `user:${me.id}`)

        return null
      },
      adminCreateUser: ({ username, email, password, verificationToken }) => {
        if (!/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return 'Format email tidak valid.'
        if (!/^[a-z0-9_]{3,20}$/i.test(username)) return 'Username 3-20 karakter: huruf, angka, underscore.'
        if (!checkPasswordRequirements(password).valid) return PASSWORD_REQUIREMENTS_MESSAGE
        if (users.some((u) => u.email === email || u.username.toLowerCase() === username.toLowerCase())) return 'Email atau username sudah terdaftar.'
        const u = { id: uid(), username, email, role: 'User' as Role, password, provider: 'password' as AuthProvider }
        setUsers((p) => [...p, u])

        // Simpan ke backend (token verifikasi email diteruskan supaya
        // backend bisa memastikan email calon pengguna sudah terverifikasi).
        // Bila berhasil, pakai id backend untuk pengguna ini supaya edit
        // dan hapus berikutnya mengenai record yang sama — id lokal acak
        // tidak ada di backend, jadi tanpa ini edit/hapus hanya jalan
        // lokal (backend mengembalikan 404 yang selama ini diam-diam
        // diabaikan).
        void apiCall('/users', {
          method: 'POST',
          body: JSON.stringify({
            username,
            email,
            password,
            role: 'User',
            ...(verificationToken ? { email_verification_token: verificationToken } : {}),
          }),
        }).then(async (res) => {
          if (!res || !res.ok) {
            void reportWrite('Pembuatan pengguna', Promise.resolve(res))
            return
          }
          try {
            const data = (await res.json()) as { id?: unknown }
            if (typeof data.id === 'string' && data.id !== u.id) {
              setUsers((p) => p.map((x) => (x.id === u.id ? { ...x, id: data.id as string } : x)))
            }
          } catch {
            // Abaikan — pengguna tetap bisa dipakai secara lokal.
          }
        })

        return null
      },
      updateUser: (id, patch) => {
        const { username, email } = patch
        if (email && !/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(email)) return 'Format email tidak valid.'
        if (username && !/^[a-z0-9_]{3,20}$/i.test(username)) return 'Username 3-20 karakter: huruf, angka, underscore.'
        if (users.some((u) => u.id !== id && ((email && u.email === email) || (username && u.username.toLowerCase() === username.toLowerCase())))) return 'Email atau username sudah digunakan.'
        setUsers((p) => p.map((u) => (u.id === id ? { ...u, ...patch } : u)))

        // Asynchronously update in backend
        writeCall('Penyimpanan pengguna', `/users/${id}`, {
          method: 'PATCH',
          body: JSON.stringify(patch),
        }, `user:${id}`)

        return null
      },
      removeUser: (id) => {
        const userInteractionIds = interactions.filter((i) => i.ownerId === id).map((i) => i.id)
        setUsers((p) => p.filter((u) => u.id !== id))
        setInteractions((p) => p.filter((i) => i.ownerId !== id))
        setResponses((p) => p.filter((r) => !userInteractionIds.includes(r.iid)))
        if (sessionId === id) setSessionId(null)

        // Asynchronously delete in backend
        writeCall('Penghapusan pengguna', `/users/${id}`, { method: 'DELETE' }, `user:${id}`)
      },
      addInteraction: (i, ownerIdOverride) => {
        const createdAt = new Date().toISOString()
        // Voting & saran kritik: berakhir kosong = pakai batas 3 hari sejak
        // dibuat; bila diisi lebih lama, potong ke batas itu.
        const end = isCappedKind(i.kind)
          ? (!i.end || i.end > linkMaxEndDate(createdAt) ? linkMaxEndDate(createdAt) : i.end)
          : i.end
        const n: Interaction = {
          ...i,
          end,
          id: uid(),
          ownerId: ownerIdOverride ?? sessionId ?? '',
          slug: (i.title.toLowerCase().replace(/[^a-z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 24) || 'link') + '-' + uid().slice(0, 3),
          createdAt,
        }
        setInteractions((p) => [n, ...p])

        // Asynchronously persist in backend
        writeCall('Pembuatan link', '/interactions', {
          method: 'POST',
          body: JSON.stringify({
            kind: n.kind,
            title: n.title,
            description: n.description,
            slug: n.slug,
            start: n.start,
            end: n.end,
            options: n.options,
            questions: n.questions,
            active: n.active,
          }),
        }, `interaction-create:${n.slug}`)

        return n
      },
      updateInteraction: (id, patch) => {
        // Voting & saran kritik: tanggal berakhir tidak boleh lewat 3 hari
        // sejak link dibuat — potong ke batas itu sebelum disimpan (lokal
        // maupun backend), supaya aturan berlaku juga untuk edit.
        const current = interactions.find((x) => x.id === id)
        const clamped: Partial<Interaction> = { ...patch }
        if (current && isCappedKind(current.kind) && patch.end && patch.end > linkMaxEndDate(current.createdAt)) {
          clamped.end = linkMaxEndDate(current.createdAt)
        }
        setInteractions((p) => p.map((x) => (x.id === id ? { ...x, ...clamped } : x)))

        // Asynchronously update in backend
        writeCall('Penyimpanan perubahan link', `/interactions/${id}`, {
          method: 'PATCH',
          body: JSON.stringify(clamped),
        }, `interaction:${id}`)
      },
      removeInteraction: (id) => {
        setInteractions((p) => p.filter((x) => x.id !== id))
        setResponses((p) => p.filter((x) => x.iid !== id))

        // Asynchronously delete in backend
        writeCall('Penghapusan link', `/interactions/${id}`, { method: 'DELETE' }, `interaction:${id}`)
      },
      submit: async (r, opts) => {
        const n: Response = { ...r, id: uid(), status: 'Baru', at: new Date().toISOString() }
        setResponses((p) => [n, ...p])

        const targetInter = interactions.find((it) => it.id === r.iid)
        if (!targetInter?.slug) {
          return { ok: true }
        }
        // Kontrak backend pasca PR #51: identitas Google hanya diterima
        // dari verification.id_token yang diverifikasi server (atau sesi
        // Bearer); voterKey mentah tidak lagi dipercaya. Respons WAJIB
        // diperiksa — sebelumnya diabaikan, sehingga penolakan server
        // (422/409) tampil ke pengisi sebagai "terkirim" dan datanya
        // hilang tanpa jejak.
        const res = await apiCall(`/public/${targetInter.slug}/submit`, {
          method: 'POST',
          body: JSON.stringify({
            name: r.name,
            choice: r.choice,
            choices: r.choices,
            message: r.message,
            is_anonymous: r.anonymous ?? false,
            verification: opts?.idToken
              ? { type: 'google', id_token: opts.idToken }
              : undefined,
          }),
        })
        if (res?.ok) return { ok: true }
        // Server menolak / tidak terjangkau: batalkan salinan lokal
        // optimistis supaya UI tidak mengklaim kiriman tercatat.
        setResponses((p) => p.filter((x) => x.id !== n.id))
        if (!res) {
          return {
            ok: false,
            message: 'Server tidak terjangkau. Periksa koneksi internet Anda, lalu coba kirim lagi.',
          }
        }
        const data = await res.json().catch(() => null)
        const detail = typeof data?.detail === 'string' && data.detail ? data.detail : null
        return {
          ok: false,
          status: res.status,
          message: detail ?? `Server menolak kiriman (HTTP ${res.status}). Coba lagi beberapa saat.`,
        }
      },
      patchResponse: (id, patch) => {
        setResponses((p) => p.map((x) => (x.id === id ? { ...x, ...patch } : x)))

        // Asynchronously update in backend
        writeCall('Penyimpanan respons', `/responses/${id}`, {
          method: 'PATCH',
          body: JSON.stringify(patch),
        }, `response:${id}`)
      },
      removeResponse: (id) => {
        setResponses((p) => p.filter((x) => x.id !== id))

        // Asynchronously delete in backend
        writeCall('Penghapusan respons', `/responses/${id}`, { method: 'DELETE' }, `response:${id}`)
      },
    }
  }, [users, sessionId, interactions, responses, session, presence, sessionHistory, demoMode, dataSource, syncError, pendingWrites])

  return (
    <Ctx.Provider value={store}>
      {syncError && (
        <div role="alert" className="fixed inset-x-3 top-3 z-50 mx-auto flex max-w-xl items-start gap-3 rounded-xl border border-red-200 bg-red-50 px-4 py-3 text-sm text-red-800 shadow-lg">
          <span className="flex-1">{syncError}</span>
          <button type="button" aria-label="Tutup pesan galat" className="shrink-0 font-bold" onClick={() => setSyncError(null)}>✕</button>
        </div>
      )}
      {pendingWrites > 0 && (
        <div role="status" className="fixed bottom-3 left-3 z-50 flex items-center gap-2 rounded-full border border-amber-200 bg-amber-50 px-3 py-1.5 text-xs font-medium text-amber-900 shadow">
          <span aria-hidden="true" className="inline-block h-2 w-2 animate-pulse rounded-full bg-amber-500" />
          {pendingWrites} perubahan menunggu terkirim — dicoba ulang otomatis saat online
        </div>
      )}
      {children}
    </Ctx.Provider>
  )
}
