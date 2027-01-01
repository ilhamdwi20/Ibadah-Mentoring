<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { PRAYER_LABELS, PRAYER_ORDER } from '@/lib/prayer'
import { formatDayLabel } from '@/lib/dayLabel'
import { useAuthStore } from '@/stores/auth'
import { usePrayerStore } from '@/stores/prayer'
import { usePrefsStore } from '@/stores/prefs'

/**
 * P2 Beranda (FR-PRY-01, FR-PRY-02, FR-MNT-01).
 *
 * Struktur mengikuti Figma:
 *  1. Sapaan + subjudul tanggal & kelompok, chip "Pilih kota".
 *  2. Kartu hijau "Shalat berikutnya" dengan waktu besar 28/700, chip
 *     hitung mundur, dan label kota · zona.
 *  3. Kartu "Jadwal shalat hari ini" (4 baris + baris aktif + baris terakhir
 *     aktif setelah waktunya tiba).
 *  4. Tombol "Aktifkan Suara Adzan" + keterangan.
 *  5. Kartu "Sesi mentoring" (tautan ke izin/sakit saat ada sesi berjalan).
 */
const auth = useAuthStore()
const prayer = usePrayerStore()
const prefs = usePrefsStore()

const consentNoticeDismissed = ref(false)

const greeting = computed(() => {
  const name = auth.user?.name ?? ''
  if (!name) return "Assalamu'alaikum"
  // Figma: "Assalamu’alaikum, Ahmad" (nama pertama saja).
  const first = name.trim().split(/\s+/)[0] ?? name
  return `Assalamu'alaikum, ${first}`
})

const todayLabel = computed(() => formatDayLabel(prayer.todayDate))

const cityLabel = computed(() => prayer.selectedCity?.name ?? 'Pilih kota')
const cityMeta = computed(() =>
  prayer.selectedCity ? `${prayer.selectedCity.name} · ${prayer.selectedCity.zone}` : 'Belum dipilih',
)

const nextPrayer = computed(() => prayer.nextPrayer)

const countdownLabel = computed(() => prayer.countdown)

const scheduleRows = computed(() => {
  const day = prayer.todaySchedule
  if (!day) return []
  return PRAYER_ORDER.map((key) => ({
    key,
    label: PRAYER_LABELS[key],
    time: (day[key] ?? '—').replace(':', '.'),
    active: nextPrayer.value?.key === key && nextPrayer.value.date === day.date,
  }))
})

const needsPrivacyConsent = computed(() => auth.consents?.privacy === false && !consentNoticeDismissed.value)
const needsPasswordChange = computed(() => auth.needsPasswordChange)

const hasSchedule = computed(() => prayer.todaySchedule !== null)
const scheduleLoading = computed(() => prayer.scheduleLoading && !hasSchedule.value)

function toggleAdzan(): void {
  prayer.setAdzanEnabled(!prefs.adzanEnabled)
}

function retrySchedule(): void {
  void prayer.loadSchedule()
}

onMounted(async () => {
  await prayer.initialize()
})
</script>

<template>
  <section class="home page">
    <!-- 1. Sapaan -->
    <header class="home__head">
      <div class="home__head-text">
        <h1 class="home__greeting">{{ greeting }}</h1>
        <p class="home__sub">
          Semoga harimu dimudahkan · {{ todayLabel }}
        </p>
      </div>
      <RouterLink class="chip home__city" :to="{ name: 'city' }">
        {{ cityLabel }} ▾
      </RouterLink>
    </header>

    <p v-if="needsPrivacyConsent" class="notice notice--warning home__notice" role="status">
      <strong>Persetujuan privasi diperlukan.</strong>
      <RouterLink to="/privasi"> Baca pemberitahuan privasi →</RouterLink>
    </p>

    <p v-if="needsPasswordChange" class="notice home__notice" role="status">
      <RouterLink to="/ganti-password">Ganti password sementara Anda →</RouterLink>
    </p>

    <!-- 2. Shalat berikutnya -->
    <StateBlock v-if="scheduleLoading" state="loading" :skeleton-rows="2" title="Memuat jadwal shalat" />

    <div v-else-if="prayer.scheduleError && !hasSchedule" class="card">
      <StateBlock
        state="error"
        :message="prayer.scheduleError"
        action-label="Coba lagi"
        @action="retrySchedule"
      />
    </div>

    <template v-else>
      <div class="card card--accent home__next">
        <div class="home__next-deco home__next-deco--a" aria-hidden="true" />
        <div class="home__next-deco home__next-deco--b" aria-hidden="true" />
        <p class="home__next-label">Shalat berikutnya</p>
        <p class="home__next-time">
          <template v-if="nextPrayer">
            {{ nextPrayer.label }} {{ nextPrayer.time.replace(':', '.') }}
          </template>
          <template v-else>Jadwal belum tersedia</template>
        </p>
        <p class="home__next-meta">
          <span v-if="countdownLabel" class="home__countdown">Hitung mundur {{ countdownLabel }}</span>
        </p>
        <p class="home__next-city">{{ cityMeta }}</p>
      </div>

      <!-- 3. Jadwal shalat hari ini -->
      <div class="card card--flat home__schedule">
        <div class="list-row">
          <span class="card__label">Jadwal shalat hari ini</span>
          <span class="tiny">{{ todayLabel }}</span>
        </div>
        <ul class="home__schedule-list">
          <li
            v-for="row in scheduleRows"
            :key="row.key"
            class="home__schedule-row"
            :class="{ 'home__schedule-row--active': row.active }"
          >
            <span class="home__schedule-name">{{ row.label }}</span>
            <span class="home__schedule-time">{{ row.time }}</span>
          </li>
        </ul>
        <div class="list-row">
          <RouterLink class="tiny home__all-link" :to="{ name: 'ibadah' }">Jadwal lengkap &amp; kalender →</RouterLink>
        </div>
      </div>

      <!-- 4. Adzan -->
      <button
        type="button"
        class="btn btn--block"
        :aria-pressed="prefs.adzanEnabled"
        @click="toggleAdzan"
      >
        {{ prefs.adzanEnabled ? 'Matikan Suara Adzan' : 'Aktifkan Suara Adzan' }}
      </button>
      <p class="tiny home__adzan-note">Adzan berbunyi saat aplikasi terbuka.</p>
    </template>

    <!-- 5. Sesi mentoring -->
    <div class="card stack--tight">
      <div class="row row--between row--nowrap">
        <div class="row row--nowrap">
          <span class="home__dot" aria-hidden="true" />
          <p class="card__title">Sesi mentoring</p>
        </div>
        <span class="chip chip--accent">Adzan &amp; Izin</span>
      </div>
      <p class="tiny">
        Sesi dibuka pembina: scan QR untuk hadir, atau ajukan izin/sakit sebelum sesi dimulai.
      </p>
      <div class="row">
        <RouterLink class="btn btn--soft btn--sm" :to="{ name: 'izin' }">Ajukan izin/sakit</RouterLink>
        <RouterLink class="btn btn--ghost btn--sm" :to="{ name: 'rekap' }">Lihat rekap</RouterLink>
      </div>
    </div>

    <div class="card stack--tight">
      <p class="card__title">Yaumiyah hari ini</p>
      <p class="tiny">Catat amalan harian Anda: jamaah, qiyam, dhuha, rawatib, Ma'tsurat, puasa, tilawah.</p>
      <div class="row">
        <RouterLink class="btn btn--sm" :to="{ name: 'yaumiyah' }">Isi yaumiyah</RouterLink>
        <RouterLink class="btn btn--ghost btn--sm" :to="{ name: 'target' }">Target pekanan</RouterLink>
      </div>
    </div>
  </section>
</template>

<style scoped>
.home__head {
  display: flex;
  align-items: flex-start;
  justify-content: space-between;
  gap: 0.75rem;
}

.home__head-text {
  min-width: 0;
}

.home__greeting {
  font-size: var(--font-size-greeting);
  font-weight: 700;
  margin: 0;
}

.home__sub {
  font-size: var(--font-size-tiny);
  color: var(--text-secondary);
  margin-top: 0.125rem;
}

.home__city {
  flex: 0 0 auto;
  font-size: 12px;
  min-height: 32px;
  padding: 0 0.8125rem;
  color: var(--text-primary);
}

.home__notice {
  font-size: var(--font-size-small);
}

.home__next {
  position: relative;
  overflow: hidden;
  padding: 1rem 1.125rem 1.125rem;
}

.home__next-label {
  font-size: var(--font-size-small);
  font-weight: 500;
  color: var(--text-on-accent-muted);
}

.home__next-time {
  font-size: var(--font-size-display);
  font-weight: 700;
  line-height: 1.15;
  color: #ffffff;
  margin-top: 0.125rem;
}

.home__next-meta {
  margin-top: 0.5rem;
}

.home__countdown {
  display: inline-flex;
  align-items: center;
  min-height: 28px;
  padding: 0 0.875rem;
  border-radius: 14px;
  background: rgba(255, 255, 255, 0.14);
  color: #ffffff;
  font-size: var(--font-size-tiny);
  font-weight: 600;
}

.home__next-city {
  position: absolute;
  right: 1rem;
  bottom: 0.875rem;
  font-size: 10px;
  font-weight: 500;
  color: var(--text-on-accent-muted);
}

.home__next-deco {
  position: absolute;
  border-radius: 50%;
  pointer-events: none;
}

.home__next-deco--a {
  width: 92px;
  height: 92px;
  right: 14px;
  top: 12px;
  background: var(--accent-decor);
}

.home__next-deco--b {
  width: 46px;
  height: 46px;
  right: 6px;
  top: 6px;
  background: rgba(46, 139, 110, 0.55);
}

.home__schedule {
  padding: 0;
}

.home__all-link {
  display: inline-flex;
  align-items: center;
  /* WCAG 2.2 2.5.8: target sentuh minimal 24x24 px. */
  min-height: 24px;
}

.home__schedule-list {
  list-style: none;
  margin: 0;
  padding: 0 0.375rem 0.5rem;
}

.home__schedule-row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 28px;
  padding: 0.25rem 0.75rem;
  border-radius: 10px;
}

.home__schedule-row + .home__schedule-row {
  margin-top: 0.25rem;
}

.home__schedule-row--active {
  background: var(--accent-soft);
}

.home__schedule-name {
  font-size: var(--font-size-body);
  font-weight: 500;
  color: var(--text-body);
}

.home__schedule-time {
  font-size: var(--font-size-body);
  font-weight: 600;
  color: var(--text-primary);
}

.home__schedule-row--active .home__schedule-name,
.home__schedule-row--active .home__schedule-time {
  color: var(--accent-primary-strong);
  font-weight: 700;
}

.home__adzan-note {
  margin-top: -0.5rem;
}

.home__dot {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 8px;
  height: 8px;
  border-radius: 50%;
  background: var(--accent-mid-soft);
  box-shadow: inset 0 0 0 2px rgba(255, 255, 255, 0.55);
}
</style>
