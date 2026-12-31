<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import IbadahSettings from '@/components/IbadahSettings.vue'
import { PRAYER_LABELS, PRAYER_ORDER } from '@/lib/prayer'
import { useAuthStore } from '@/stores/auth'
import { usePrayerStore } from '@/stores/prayer'
import { usePrefsStore } from '@/stores/prefs'
import type { PrayerTimeKey } from '@/types/ibadah'

/**
 * Jadwal sholat, countdown, adzan, Hijriah, dan pengingat puasa
 * (FR-PRY-01..07, FR-QRN-08).
 */
const auth = useAuthStore()
const prayer = usePrayerStore()
const prefs = usePrefsStore()

const province = ref(prayer.selectedCity?.province ?? '')
const cityCode = ref(prayer.selectedCity?.code ?? '')

const citiesInProvince = computed(() =>
  prayer.cities.filter((city) => city.province === province.value),
)

const prayerColumns = PRAYER_ORDER.map((key) => ({ key, label: PRAYER_LABELS[key] }))

const todayRow = computed(() => prayer.todaySchedule)
const todayHighlight = computed(() => {
  const next = prayer.nextPrayer
  const row = todayRow.value

  return {
    active: next !== null && row !== null && next.date === row.date ? next.key : null,
  }
})

const hijriOffset = computed(() => prayer.hijriPayload?.offset ?? prefs.hijriOffset)

watch(
  () => prayer.selectedCity?.code,
  (code) => {
    cityCode.value = code ?? ''
    province.value = prayer.selectedCity?.province ?? ''
  },
)

onMounted(async () => {
  await prayer.initialize()
  province.value = prayer.selectedCity?.province ?? ''
  cityCode.value = prayer.selectedCity?.code ?? ''
})

function onProvinceChange(): void {
  cityCode.value = ''

  if (prayer.selectedCity && prayer.selectedCity.province !== province.value) {
    void prayer.setCity(null)
  }
}

async function onCityChange(): Promise<void> {
  const city = prayer.cities.find((item) => item.code === cityCode.value) ?? null
  await prayer.setCity(city)
}

function isHighlighted(key: PrayerTimeKey): boolean {
  return todayHighlight.value.active === key
}

function displayTime(time: string | null): string {
  return time && time.length > 0 ? time : '—'
}

function toggleAdzan(): void {
  prayer.setAdzanEnabled(!prefs.adzanEnabled)
}
</script>

<template>
  <section class="prayer stack">
    <div class="card stack">
      <div>
        <h1>Jadwal Sholat</h1>
        <p class="muted">
          Sumber jadwal: EQuran.id (metode Kemenag RI). Pilih provinsi lalu kabupaten/kota.
        </p>
      </div>

      <div class="prayer__picker row">
        <div class="prayer__field">
          <label class="label" for="province">Provinsi</label>
          <select
            id="province"
            v-model="province"
            class="field"
            data-testid="province-select"
            :disabled="prayer.citiesLoading && prayer.cities.length === 0"
            @change="onProvinceChange"
          >
            <option value="">Pilih provinsi</option>
            <option v-for="name in prayer.provinces" :key="name" :value="name">{{ name }}</option>
          </select>
        </div>

        <div class="prayer__field">
          <label class="label" for="city">Kabupaten/Kota</label>
          <select
            id="city"
            v-model="cityCode"
            class="field"
            data-testid="city-select"
            :disabled="province === '' || citiesInProvince.length === 0"
            @change="onCityChange"
          >
            <option value="">Pilih kabupaten/kota</option>
            <option v-for="city in citiesInProvince" :key="city.code" :value="city.code">
              {{ city.name }} ({{ city.zone }})
            </option>
          </select>
        </div>
      </div>

      <p v-if="prayer.citiesLoading && prayer.cities.length === 0" class="muted">
        Memuat daftar kota…
      </p>
      <p v-if="prayer.citiesError" class="notice" role="status">
        {{ prayer.citiesError }}
        <button class="chip" type="button" @click="prayer.loadCities(true)">Coba lagi</button>
      </p>
      <p v-if="!prayer.citiesLoading && prayer.citiesLoaded && prayer.cities.length === 0" class="muted">
        Daftar kota belum tersedia di server.
      </p>
    </div>

    <section v-if="!prayer.selectedCity" class="card stack" data-testid="prayer-empty">
      <h2>Belum ada kota dipilih</h2>
      <p class="muted">
        Pilih provinsi dan kabupaten/kota untuk melihat jadwal sholat serta countdown ke
        waktu sholat berikutnya. Pilihan Anda sebagai tamu tersimpan di perangkat ini.
      </p>
      <p v-if="prayer.hijriPayload" class="muted">
        Tanggal Hijriah hari ini: <strong>{{ prayer.hijri.formatted }}</strong>
        <template v-if="hijriOffset !== 0"> (offset {{ hijriOffset > 0 ? '+' : '' }}{{ hijriOffset }})</template>
      </p>
    </section>

    <template v-else>
      <section class="card stack" aria-label="Countdown waktu sholat">
        <div class="row prayer__city-head">
          <div>
            <h2>{{ prayer.selectedCity.name }}</h2>
            <p class="muted">
              {{ prayer.selectedCity.province }} · Zona {{ prayer.selectedCity.zone }}
              ({{ prayer.selectedCity.timezone }})
            </p>
          </div>
          <span class="chip" aria-pressed="true">{{ prayer.selectedCity.zone }}</span>
        </div>

        <p v-if="prayer.scheduleLoading && !todayRow" class="notice" role="status">
          Memuat jadwal sholat…
        </p>
        <p v-if="prayer.scheduleError" class="notice notice--error" role="alert">
          {{ prayer.scheduleError }}
          <button class="chip" type="button" @click="prayer.loadSchedule()">Coba lagi</button>
        </p>
        <p v-if="prayer.scheduleNotice" class="notice" role="status" data-testid="stale-notice">
          {{ prayer.scheduleNotice }}
        </p>

        <template v-if="prayer.nextPrayer">
          <p class="prayer__next-label">
            Menuju {{ prayer.nextPrayer.label }}
            <template v-if="prayer.nextPrayer.isTomorrow"> (besok)</template>
            pukul {{ prayer.nextPrayer.time }} {{ prayer.selectedCity.zone }}
          </p>
          <p class="prayer__countdown" data-testid="prayer-countdown">{{ prayer.countdown }}</p>
          <p class="muted">Countdown dihitung menurut zona waktu kota, bukan zona waktu perangkat.</p>
        </template>
        <p v-else-if="!prayer.scheduleLoading" class="muted">
          Countdown belum tersedia. Jadwal bulan ini dan bulan depan belum termuat.
        </p>

        <div class="prayer__hijri">
          <span class="muted">Tanggal Hijriah:</span>
          <strong>{{ prayer.hijri.formatted }}</strong>
          <span v-if="hijriOffset !== 0" class="muted">
            (offset {{ hijriOffset > 0 ? '+' : '' }}{{ hijriOffset }})
          </span>
        </div>
      </section>

      <section
        v-if="prayer.showFastingBanner && prayer.fastingBannerMessage"
        class="card prayer__fasting"
        role="status"
        data-testid="fasting-banner"
      >
        <h2>Pengingat puasa sunnah</h2>
        <p>{{ prayer.fastingBannerMessage }}</p>
        <p class="muted">
          Pengingat tampil setelah Maghrib untuk puasa besok. Tanggal yang dikecualikan
          (Ramadhan, Idul Fitri, dan 10–13 Dzulhijjah) tidak pernah diingatkan.
        </p>
      </section>

      <section class="card stack" aria-label="Jadwal hari ini">
        <h2>Jadwal hari ini</h2>
        <p v-if="!todayRow && prayer.scheduleLoading" class="muted">Memuat…</p>
        <template v-else-if="todayRow">
          <p class="muted">{{ todayRow.date }} · {{ prayer.selectedCity.zone }}</p>
          <div class="prayer__table-wrap">
            <table class="prayer__table">
              <thead>
                <tr>
                  <th scope="col">Waktu</th>
                  <th scope="col">Jam</th>
                </tr>
              </thead>
              <tbody>
                <tr>
                  <th scope="row">Imsak</th>
                  <td>{{ displayTime(todayRow.imsak) }}</td>
                </tr>
                <tr
                  v-for="column in prayerColumns"
                  :key="column.key"
                  :class="{ 'prayer__row--next': isHighlighted(column.key) }"
                >
                  <th scope="row">{{ column.label }}</th>
                  <td>{{ displayTime(todayRow[column.key]) }}</td>
                </tr>
                <tr>
                  <th scope="row">Terbit</th>
                  <td>{{ displayTime(todayRow.sunrise) }}</td>
                </tr>
              </tbody>
            </table>
          </div>
          <p class="muted prayer__source">Sumber: EQuran.id (Bimas Islam Kemenag RI).</p>
        </template>
        <p v-else class="muted">Jadwal hari ini belum tersedia.</p>
      </section>

      <section class="card stack" aria-label="Suara adzan">
        <h2>Suara adzan</h2>
        <div class="row">
          <button
            class="btn"
            :class="{ 'btn--secondary': prefs.adzanEnabled }"
            type="button"
            data-testid="adzan-toggle"
            :aria-pressed="prefs.adzanEnabled"
            @click="toggleAdzan"
          >
            {{ prefs.adzanEnabled ? 'Suara Adzan Aktif' : 'Aktifkan Suara Adzan' }}
          </button>
          <button
            v-if="prefs.adzanEnabled"
            class="chip"
            type="button"
            data-testid="adzan-test"
            @click="prayer.replayAdzan()"
          >
            Uji suara adzan
          </button>
        </div>
        <p class="muted">
          Adzan berbunyi saat aplikasi terbuka. Tidak bersuara saat aplikasi ditutup.
        </p>
        <p v-if="prayer.adzanNotice" class="notice" role="status">{{ prayer.adzanNotice }}</p>
        <p v-if="prayer.lastAdzanError" class="notice notice--error" role="alert">
          {{ prayer.lastAdzanError }}
        </p>
      </section>
    </template>

    <div class="row">
      <RouterLink class="chip" to="/ibadah/quran">Baca Al-Qur'an</RouterLink>
      <RouterLink class="chip" to="/ibadah/dzikir">Doa, Al-Ma'tsurat &amp; Tasbih</RouterLink>
    </div>

    <p v-if="!auth.isAuthenticated" class="muted">
      Sebagai tamu, pilihan kota hanya tersimpan di perangkat ini.
      <RouterLink :to="{ name: 'login', query: { next: '/ibadah' } }">Masuk</RouterLink>
      agar pilihan kota dan bookmark tersinkron di semua perangkat.
    </p>
    <p v-if="auth.isAuthenticated && prayer.preferenceError" class="notice" role="status">
      {{ prayer.preferenceError }}
    </p>

    <IbadahSettings />
  </section>
</template>

<style scoped>
.prayer__picker {
  align-items: flex-end;
  gap: 1rem;
}

.prayer__field {
  flex: 1 1 14rem;
  min-width: 0;
}

.prayer__city-head {
  align-items: flex-start;
  justify-content: space-between;
}

.prayer__city-head h2 {
  margin-bottom: 0.25rem;
}

.prayer__next-label {
  margin: 0;
  color: var(--text-secondary);
}

.prayer__countdown {
  margin: 0;
  font-size: clamp(2.5rem, 8vw, 3.75rem);
  font-weight: 700;
  letter-spacing: 0.02em;
  font-variant-numeric: tabular-nums;
  line-height: 1.1;
}

.prayer__hijri {
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
  align-items: baseline;
}

.prayer__fasting {
  border-left: 4px solid var(--accent-primary);
}

.prayer__table-wrap {
  overflow-x: auto;
}

.prayer__table {
  width: 100%;
  border-collapse: collapse;
}

.prayer__table th,
.prayer__table td {
  padding: 0.625rem 0.5rem;
  text-align: left;
  border-bottom: 1px solid var(--surface-field-border);
}

.prayer__table thead th {
  font-size: 0.8125rem;
  color: var(--text-secondary);
  font-weight: 500;
}

.prayer__table tbody th {
  font-weight: 500;
}

.prayer__table td {
  font-variant-numeric: tabular-nums;
  font-weight: 600;
}

.prayer__row--next {
  background: var(--surface-secondary-button);
}

.prayer__source {
  font-size: 0.8125rem;
}
</style>
