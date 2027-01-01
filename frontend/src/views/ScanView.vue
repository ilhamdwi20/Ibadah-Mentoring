<script setup lang="ts">
import { computed, onBeforeUnmount, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'

/**
 * P7 Scan absensi (FR-MNT-03, FR-MNT-04, BR-08, BR-09).
 *
 * - Memindai QR di layar pembina memakai kamera perangkat (BarcodeDetector
 *   bila tersedia) atau input kode manual `IHM...`.
 * - Scan sukses → status "Hadir" (tidak ada form tambahan). Pesan
 *   `is_late`/`is_flagged` ditampilkan apa adanya dari server.
 * - QR kedaluwarsa (422 INVALID_QR) → tawarkan "Coba lagi" atau ajukan izin.
 * - Izin kamera ditolak → kartu izin kamera sesuai wireframe.
 *
 * Kamera dimatikan segera saat keluar halaman (privasi).
 */
type ScanState = 'idle' | 'scanning' | 'success' | 'error'

interface ScanResult {
  id: number
  session_id: number
  status: string
  is_late: boolean
  is_flagged: boolean
  already_recorded?: boolean
}

const state = ref<ScanState>('idle')
const message = ref<string | null>(null)
const result = ref<ScanResult | null>(null)
const manualCode = ref('')
const manualError = ref<string | null>(null)
const submitting = ref(false)
const cameraError = ref<string | null>(null)

const videoRef = ref<HTMLVideoElement | null>(null)
let stream: MediaStream | null = null
let detectorTimer: number | null = null

const canUseCamera = computed(
  () => typeof navigator !== 'undefined' && typeof navigator.mediaDevices?.getUserMedia === 'function',
)

const statusLabel = computed(() => {
  if (!result.value) return ''
  const base = result.value.status === 'hadir' ? 'Hadir' : result.value.status
  const flags: string[] = []
  if (result.value.is_late) flags.push('Terlambat')
  if (result.value.is_flagged) flags.push('Perangkat sama terdeteksi')
  return flags.length > 0 ? `${base} · ${flags.join(' · ')}` : base
})

async function submitQr(code: string): Promise<void> {
  const value = code.trim()
  if (!value) {
    manualError.value = 'Kode QR wajib diisi.'
    return
  }
  submitting.value = true
  manualError.value = null
  message.value = null
  try {
    const response = await api.post<ScanResult>('/mentoring/scan', { qr: value })
    result.value = response.data
    state.value = 'success'
  } catch (caught) {
    state.value = 'error'
    result.value = null
    if (caught instanceof ApiError) {
      if (caught.code === 'INVALID_QR') {
        message.value = 'QR kedaluwarsa atau tidak valid. Coba lagi atau minta pembina mencatat kehadiran.'
      } else if (caught.code === 'SESSION_NOT_OPEN') {
        message.value = 'Sesi belum dibuka atau sudah tertutup.'
      } else if (caught.code === 'ATTENDANCE_LOCKED') {
        message.value = 'Status kehadiran Anda sudah dikunci pembina.'
      } else {
        message.value = caught.message
      }
    } else {
      message.value = 'Tidak dapat terhubung ke server.'
    }
  } finally {
    submitting.value = false
  }
}

async function startCamera(): Promise<void> {
  if (!canUseCamera.value) {
    cameraError.value = 'Perangkat ini tidak mendukung kamera.'
    return
  }
  cameraError.value = null
  try {
    stream = await navigator.mediaDevices.getUserMedia({
      video: { facingMode: 'environment' },
      audio: false,
    })
    state.value = 'scanning'
    if (videoRef.value) {
      videoRef.value.srcObject = stream
      await videoRef.value.play().catch(() => undefined)
    }
    startDetector()
  } catch {
    cameraError.value = 'Kamera belum diizinkan. Aktifkan izin kamera untuk memindai QR.'
    state.value = 'idle'
  }
}

function startDetector(): void {
  const BarcodeDetectorCtor = (globalThis as unknown as { BarcodeDetector?: new (opts: { formats: string[] }) => { detect: (source: HTMLVideoElement) => Promise<Array<{ rawValue: string }>> } }).BarcodeDetector
  if (!BarcodeDetectorCtor) return

  const detector = new BarcodeDetectorCtor({ formats: ['qr_code'] })

  const tick = async (): Promise<void> => {
    if (!videoRef.value || state.value !== 'scanning') return
    try {
      const codes = await detector.detect(videoRef.value)
      const raw = codes[0]?.rawValue
      if (raw) {
        await stopCamera()
        await submitQr(raw)
        return
      }
    } catch {
      // Abaikan galat pembacaan per frame.
    }
    detectorTimer = window.setTimeout(() => void tick(), 400)
  }

  void tick()
}

async function stopCamera(): Promise<void> {
  if (detectorTimer !== null) {
    window.clearTimeout(detectorTimer)
    detectorTimer = null
  }
  if (stream) {
    for (const track of stream.getTracks()) track.stop()
    stream = null
  }
  if (videoRef.value) videoRef.value.srcObject = null
}

function retry(): void {
  state.value = 'idle'
  message.value = null
  result.value = null
  manualError.value = null
}

function submitManual(): void {
  void submitQr(manualCode.value)
}

onBeforeUnmount(() => {
  void stopCamera()
})
</script>

<template>
  <section class="page scan">
    <RouterLink class="back-pill scan__back" :to="{ name: 'home' }">‹ Kembali</RouterLink>

    <div>
      <h1 class="scan__title">Scan QR kehadiran</h1>
      <p class="scan__sub">Arahkan kamera ke QR di layar pembina.</p>
    </div>

    <!-- Kartu izin kamera (P7) -->
    <div v-if="state === 'idle'" class="card scan__camera">
      <div class="scan__camera-icon" aria-hidden="true">◎</div>
      <p class="scan__camera-text">
        {{ cameraError ?? 'Kamera belum diizinkan. Aktifkan izin kamera untuk memindai QR.' }}
      </p>
      <button type="button" class="btn btn--block" @click="startCamera">Aktifkan izin kamera</button>
      <p class="scan__camera-note">Izin kamera diperlukan untuk memindai QR.</p>
    </div>

    <div v-if="state === 'scanning'" class="card scan__viewer">
      <video ref="videoRef" class="scan__video" playsinline muted />
      <p class="scan__camera-note">Memindai… arahkan QR ke tengah bingkai.</p>
      <button type="button" class="btn btn--secondary btn--block" @click="stopCamera()">Hentikan kamera</button>
    </div>

    <!-- Status kehadiran -->
    <div v-if="state === 'success' && result" class="card scan__status" role="status">
      <span class="scan__status-icon" aria-hidden="true">✓</span>
      <div>
        <p class="scan__status-title">Berhasil: {{ statusLabel }}</p>
        <p class="scan__status-sub">
          <template v-if="result.already_recorded">Scan ulang tidak menggandakan kehadiran.</template>
          <template v-else>Sesi #{{ result.session_id }} tercatat.</template>
        </p>
      </div>
    </div>

    <StateBlock
      v-if="state === 'error'"
      state="error"
      title="Gagal"
      :message="message ?? 'QR belum terbaca.'"
      action-label="Coba lagi"
      @action="retry"
    />

    <!-- Bantuan -->
    <div class="card scan__help">
      <p class="scan__help-text">
        QR belum terbaca? Coba lagi atau minta pembina mencatat kehadiran.
      </p>
      <div class="row">
        <button type="button" class="btn btn--sm" @click="retry">Coba lagi</button>
        <RouterLink class="btn btn--sm btn--secondary" :to="{ name: 'izin' }">
          Ajukan izin atau sakit
        </RouterLink>
      </div>
    </div>

    <!-- Input kode manual (cadangan bila kamera tidak tersedia) -->
    <div class="card stack--tight">
      <label class="label" for="scan-manual">Kode QR manual</label>
      <input
        id="scan-manual"
        v-model="manualCode"
        class="field"
        type="text"
        placeholder="IHM1.12.a1b2c3d4e5f6"
        autocomplete="off"
        spellcheck="false"
      />
      <p v-if="manualError" class="notice notice--error" role="alert">{{ manualError }}</p>
      <button type="button" class="btn btn--block" :disabled="submitting" @click="submitManual">
        {{ submitting ? 'Memeriksa…' : 'Kirim kode' }}
      </button>
    </div>
  </section>
</template>

<style scoped>
.scan {
  color: var(--text-primary);
}

.scan__back {
  color: var(--accent-primary);
}

.scan__camera {
  display: flex;
  flex-direction: column;
  align-items: center;
  gap: 0.75rem;
  padding: 1.5rem 1rem;
  border-radius: 24px;
  /* Kartu kamera selalu hijau gelap di kedua tema (teks putih di atasnya),
     jadi memakai nilai tetap, bukan --accent-primary yang terang di mode gelap. */
  background: #1b5741;
  border-color: #1b5741;
  color: #ffffff;
  text-align: center;
}

.scan__camera-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 76px;
  height: 76px;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.14);
  color: #ffffff;
  font-size: 30px;
}

.scan__camera-text {
  font-size: var(--font-size-body);
  font-weight: 500;
  color: #ffffff;
}

.scan__camera-note {
  font-size: var(--font-size-tiny);
  /* Di atas hijau gelap: 6,1:1 (token --text-secondary gelap di tema terang
     tidak terbaca di sini). */
  color: #bfe3d5;
  text-align: center;
}

.scan__viewer {
  display: flex;
  flex-direction: column;
  gap: 0.75rem;
  padding: 0.75rem;
}

.scan__video {
  width: 100%;
  border-radius: 18px;
  background: #000;
  aspect-ratio: 1 / 1;
  object-fit: cover;
}

.scan__status {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  background: var(--accent-soft);
  border-color: var(--accent-soft-strong);
}

.scan__status-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 50%;
  background: var(--accent-primary);
  color: var(--text-on-accent);
  font-weight: 700;
  flex: 0 0 auto;
}

.scan__status-title {
  font-size: 14px;
  font-weight: 700;
  color: var(--success-text);
}

.scan__status-sub {
  font-size: var(--font-size-tiny);
  color: var(--text-secondary);
}

.scan__help {
  display: flex;
  flex-direction: column;
  gap: 0.625rem;
}

.scan__help-text {
  font-size: var(--font-size-small);
  color: var(--text-secondary);
}
</style>
