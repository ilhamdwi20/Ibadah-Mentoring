/**
 * Pemutar suara adzan (FR-PRY-04).
 *
 * Berkas `/audio/adzan.wav` adalah placeholder lokal bebas hak cipta; ganti
 * dengan rekaman berizin sebelum rilis (PO-03). Suara hanya diputar saat
 * aplikasi terbuka.
 */

export const ADZAN_AUDIO_URL = '/audio/adzan.wav'

let audioElement: HTMLAudioElement | null = null

function getAudio(url: string): HTMLAudioElement | null {
  if (typeof Audio === 'undefined') return null

  if (audioElement === null) {
    audioElement = new Audio(url)
  }

  return audioElement
}

export function stopAdzanAudio(): void {
  if (audioElement) {
    try {
      audioElement.pause()
      audioElement.currentTime = 0
    } catch {
      // Abaikan.
    }
  }
}

/**
 * Buka kunci autoplay pada satu elemen audio yang sama. Harus dipanggil dari
 * gesture pengguna (mis. saat tombol suara adzan dinyalakan) agar pemutaran
 * terjadwal dari timer tidak diblokir iOS Safari/Chrome.
 */
export async function primeAdzanAudio(url = ADZAN_AUDIO_URL): Promise<boolean> {
  const audio = getAudio(url)

  if (!audio) return false

  try {
    audio.muted = true
    await audio.play()
    audio.pause()
    audio.currentTime = 0
    audio.muted = false

    return true
  } catch {
    audio.muted = false

    return false
  }
}

export async function playAdzanAudio(url = ADZAN_AUDIO_URL): Promise<boolean> {
  const audio = getAudio(url)

  if (!audio) return false

  stopAdzanAudio()

  try {
    await audio.play()

    return true
  } catch {
    return false
  }
}
