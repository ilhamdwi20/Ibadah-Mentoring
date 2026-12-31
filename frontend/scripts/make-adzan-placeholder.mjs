// Membuat nada pengganti adzan (placeholder) tanpa bahan berhak cipta.
// Ganti berkas public/audio/adzan.wav dengan rekaman adzan berizin sebelum rilis
// (PRD PO-03, FR-PRY-04). Jalankan: node scripts/make-adzan-placeholder.mjs
import { mkdirSync, writeFileSync } from 'node:fs'
import { dirname, resolve } from 'node:path'
import { fileURLToPath } from 'node:url'

const sampleRate = 22050
const notes = [
  { freq: 440, duration: 0.7 },
  { freq: 554.37, duration: 0.7 },
  { freq: 659.25, duration: 0.7 },
  { freq: 880, duration: 1.2 },
  { freq: 659.25, duration: 0.9 },
]
const gap = 0.12

const totalSeconds = notes.reduce((sum, note) => sum + note.duration + gap, 0)
const totalSamples = Math.floor(totalSeconds * sampleRate)
const samples = new Float32Array(totalSamples)

let cursor = 0
for (const note of notes) {
  const count = Math.floor(note.duration * sampleRate)
  for (let i = 0; i < count; i++) {
    const t = i / sampleRate
    const attack = Math.min(1, i / (0.04 * sampleRate))
    const release = Math.min(1, (count - i) / (0.25 * sampleRate))
    const envelope = attack * release
    const tone =
      Math.sin(2 * Math.PI * note.freq * t) +
      0.35 * Math.sin(2 * Math.PI * note.freq * 2 * t) +
      0.12 * Math.sin(2 * Math.PI * note.freq * 3 * t)
    samples[cursor + i] = (tone / 1.47) * envelope * 0.55
  }
  cursor += count + Math.floor(gap * sampleRate)
}

const dataSize = totalSamples * 2
const buffer = Buffer.alloc(44 + dataSize)
buffer.write('RIFF', 0)
buffer.writeUInt32LE(36 + dataSize, 4)
buffer.write('WAVE', 8)
buffer.write('fmt ', 12)
buffer.writeUInt32LE(16, 16)
buffer.writeUInt16LE(1, 20)
buffer.writeUInt16LE(1, 22)
buffer.writeUInt32LE(sampleRate, 24)
buffer.writeUInt32LE(sampleRate * 2, 28)
buffer.writeUInt16LE(2, 32)
buffer.writeUInt16LE(16, 34)
buffer.write('data', 36)
buffer.writeUInt32LE(dataSize, 40)

for (let i = 0; i < totalSamples; i++) {
  buffer.writeInt16LE(Math.max(-1, Math.min(1, samples[i])) * 32767, 44 + i * 2)
}

const target = resolve(dirname(fileURLToPath(import.meta.url)), '..', 'public', 'audio', 'adzan.wav')
mkdirSync(dirname(target), { recursive: true })
writeFileSync(target, buffer)
console.log(`Placeholder adzan ditulis: ${target} (${buffer.length} byte)`)
