/**
 * Pemutar suara adzan (FR-PRY-04).
 *
 * Berkas `/audio/adzan.wav` adalah placeholder lokal bebas hak cipta; ganti
 * dengan rekaman berizin sebelum rilis (PO-03). Suara hanya diputar saat
 * aplikasi terbuka.
 */

export const ADZAN_AUDIO_URL = '/audio/adzan.wav'

let currentAudio: HTMLAudioElement | null = null

export function stopAdzanAudio(): void {
  if (currentAudio) {
    try {
      currentAudio.pause()
    } catch {
      // Abaikan.
    }
    currentAudio = null
  }
}

export async function playAdzanAudio(url = ADZAN_AUDIO_URL): Promise<boolean> {
  if (typeof Audio === 'undefined') return false

  stopAdzanAudio()

  try {
    const audio = new Audio(url)
    currentAudio = audio
    await audio.play()

    return true
  } catch {
    currentAudio = null

    return false
  }
}
