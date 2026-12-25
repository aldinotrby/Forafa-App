/**
 * Media Service - unggahan gambar ke Cloudinary (signed, Tugas 5).
 *
 * Alur signed upload:
 * 1. Klien memvalidasi MIME (JPG/PNG/WebP saja) dan ukuran (maks 5MB).
 * 2. Klien meminta parameter bertanda tangan ke backend
 *    (POST /api/v1/media/sign, wajib login). API secret Cloudinary
 *    hanya ada di server; unsigned upload preset tidak dipakai lagi.
 * 3. Klien mengunggah berkas langsung ke Cloudinary dengan parameter
 *    itu. allowed_formats ikut ditandatangani, jadi format berkas
 *    sebenarnya diperiksa Cloudinary dan tidak bisa dilonggarkan klien.
 * 4. Penghapusan nyata lewat DELETE /api/v1/media, server yang
 *    memanggil Cloudinary destroy API.
 *
 * Bila backend belum mengonfigurasi Cloudinary (503) atau pengguna
 * belum login, unggahan jatuh ke base64 lokal (maks 1MB) seperti
 * sebelumnya, supaya fitur tetap jalan di mode demo/lokal.
 */

export interface UploadResponse {
  success: boolean
  url?: string
  publicId?: string
  error?: string
}

export interface MediaAsset {
  id: string
  url: string
  publicId?: string
  type: 'profile' | 'banner'
  uploadedAt: string
  size: number
}

export const MAX_MEDIA_BYTES = 5 * 1024 * 1024 // 5MB
export const ALLOWED_MEDIA_MIME = ['image/jpeg', 'image/png', 'image/webp'] as const

const API_BASE = '/api/v1'

/** Validasi ketat MIME + ukuran. Mengembalikan pesan galat atau null bila valid. */
export function validateMediaFile(file: File | null | undefined): string | null {
  if (!file) return 'File tidak dipilih.'
  if (!(ALLOWED_MEDIA_MIME as readonly string[]).includes(file.type)) {
    return 'Hanya file JPG, PNG, atau WebP yang diizinkan.'
  }
  if (file.size <= 0) return 'File kosong tidak dapat diunggah.'
  if (file.size > MAX_MEDIA_BYTES) return 'Ukuran file maksimal 5MB.'
  return null
}

function authHeaders(): Record<string, string> {
  try {
    const token = typeof sessionStorage !== 'undefined' ? sessionStorage.getItem('fa_token') : null
    return token ? { Authorization: `Bearer ${token}` } : {}
  } catch {
    return {}
  }
}

interface SignedUploadParams {
  cloud_name: string
  api_key: string
  timestamp: number
  signature: string
  public_id: string
  allowed_formats: string
  overwrite: string
  unique_filename: string
}

/**
 * Unggah bertanda tangan ke Cloudinary.
 * Mengembalikan null bila jalur cloud tidak tersedia (belum login /
 * server belum mengonfigurasi Cloudinary) agar pemanggil bisa
 * memakai fallback lokal; galat validasi tetap dilaporkan.
 */
export async function uploadToCloudinary(
  file: File,
  type: 'profile' | 'banner' = 'profile'
): Promise<UploadResponse | null> {
  const validationError = validateMediaFile(file)
  if (validationError) return { success: false, error: validationError }

  const signResponse = await fetch(`${API_BASE}/media/sign`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json', ...authHeaders() },
    body: JSON.stringify({ type, mime_type: file.type, size: file.size }),
  }).catch(() => null)

  if (!signResponse || signResponse.status === 401 || signResponse.status === 503) {
    return null
  }
  if (!signResponse.ok) {
    const data = await signResponse.json().catch(() => null)
    return { success: false, error: data?.detail || 'Server menolak permintaan unggahan.' }
  }

  const params = (await signResponse.json()) as SignedUploadParams
  const formData = new FormData()
  formData.append('file', file)
  formData.append('api_key', params.api_key)
  formData.append('timestamp', String(params.timestamp))
  formData.append('signature', params.signature)
  formData.append('public_id', params.public_id)
  formData.append('allowed_formats', params.allowed_formats)
  formData.append('overwrite', params.overwrite)
  formData.append('unique_filename', params.unique_filename)

  const response = await fetch(
    `https://api.cloudinary.com/v1_1/${params.cloud_name}/image/upload`,
    { method: 'POST', body: formData }
  ).catch(() => null)

  if (!response || !response.ok) {
    return { success: false, error: 'Gagal mengunggah ke Cloudinary. Coba lagi.' }
  }

  const data = await response.json()
  return {
    success: true,
    url: data.secure_url || data.url,
    publicId: data.public_id || params.public_id,
  }
}

/**
 * Unggah media: signed upload ke Cloudinary bila tersedia, selain
 * itu fallback base64 lokal (maks 1MB) untuk mode demo/lokal.
 */
export async function uploadMedia(
  file: File,
  type: 'profile' | 'banner' = 'profile'
): Promise<UploadResponse> {
  const validationError = validateMediaFile(file)
  if (validationError) return { success: false, error: validationError }

  const cloudinaryResult = await uploadToCloudinary(file, type)
  if (cloudinaryResult) return cloudinaryResult

  return new Promise((resolve) => {
    const reader = new FileReader()
    reader.onload = (e) => {
      const base64 = e.target?.result as string
      if (base64.length > 1024 * 1024) {
        resolve({
          success: false,
          error: 'File terlalu besar untuk disimpan lokal. Login dan konfigurasi Cloudinary untuk unggahan cloud.',
        })
      } else {
        resolve({ success: true, url: base64 })
      }
    }
    reader.onerror = () => {
      resolve({ success: false, error: 'Gagal membaca file.' })
    }
    reader.readAsDataURL(file)
  })
}

/**
 * Hapus media sungguhan: backend memanggil Cloudinary destroy API.
 * Mengembalikan true hanya bila server mengonfirmasi terhapus.
 */
export async function deleteMedia(publicId: string): Promise<boolean> {
  if (!publicId) return false
  const response = await fetch(`${API_BASE}/media`, {
    method: 'DELETE',
    headers: { 'Content-Type': 'application/json', ...authHeaders() },
    body: JSON.stringify({ public_id: publicId }),
  }).catch(() => null)
  if (!response || !response.ok) return false
  const data = await response.json().catch(() => null)
  return data?.deleted === true
}

/**
 * Get media assets dari localStorage
 */
export function getMediaAssets(type?: 'profile' | 'banner'): MediaAsset[] {
  try {
    const stored = localStorage.getItem('fa_media')
    const all: MediaAsset[] = stored ? JSON.parse(stored) : []
    return type ? all.filter((m) => m.type === type) : all
  } catch {
    return []
  }
}

/**
 * Save media asset ke localStorage
 */
export function saveMediaAsset(asset: MediaAsset): void {
  const assets = getMediaAssets()
  const existing = assets.find((m) => m.id === asset.id)
  if (existing) {
    Object.assign(existing, asset)
  } else {
    assets.push(asset)
  }
  localStorage.setItem('fa_media', JSON.stringify(assets))
}

/**
 * Generate unique ID untuk media asset lokal (fallback base64).
 * Aset Cloudinary memakai public_id dari server sebagai id.
 */
export function generateMediaId(type: 'profile' | 'banner', userId: string): string {
  return `${type}_${userId}_${Date.now()}`
}
