<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { RouterLink } from 'vue-router'
import IbadahSettings from '@/components/IbadahSettings.vue'
import StateBlock from '@/components/StateBlock.vue'
import { PRAYER_LABELS, PRAYER_ORDER } from '@/lib/prayer'
import { formatDayLabel } from '@/lib/dayLabel'
import { useAuthStore } from '@/stores/auth'
import { usePrayerStore } from '@/stores/prayer'
import { usePrefsStore } from '@/stores/prefs'
import type { PrayerTimeKey } from '@/types/ibadah'

/**
 * Jadwal sholat, countdown, adzan, Hijriah, dan pengingat puasa
 * (FR-PRY-01..07, FR-QRN-08).
 *
 * Fase 5: mengikuti Figma - kartu hijau "Shalat berikutnya" dengan countdown,
 * kartu jadwal hari ini dengan baris aktif, tombol adzan, dan pengingat puasa.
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

const todayLabel = computed(() => formatDayLabel(prayer.todayDate))

const selectedCity = computed(() => prayer.selectedCity)

const scheduleLoading = computed(() => prayer.scheduleLoading && !todayRow.value)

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
  return time && time.length > 0 ? time.replace(':', '.') : '—'
}

function toggleAdzan(): void {
  prayer.setAdzanEnabled(!prefs.adzanEnabled)
}
</script>

<template>
  <section class="page prayer">
    <div class="page-head">
      <div>
        <h1>Jadwal Sholat</h1>
        <p class="page-head__sub">
          Sumber jadwal: EQuran.id (metode Kemenag RI). Pilih provinsi lalu kabupaten/kota.
        </p>
      </div>
      <RouterLink class="chip chip--soft" to="/ibadah/kota">Pilih kota</RouterLink>
    </div>

    <div class="card stack--tight">
      <div class="prayer__picker row">
        <div class="prayer__field field-group">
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

        <div class="prayer__field field-group">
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

      <p v-if="prayer.citiesLoading && prayer.cities.length === 0" class="tiny">
        Memuat daftar kota…
      </p>
      <p v-if="prayer.citiesError" class="notice" role="status">
        {{ prayer.citiesError }}
        <button class="chip" type="button" @click="prayer.loadCities(true)">Coba lagi</button>
      </p>
      <p
        v-if="!prayer.citiesLoading && prayer.citiesLoaded && prayer.cities.length === 0"
        class="tiny"
      >
        Daftar kota belum tersedia di server.
      </p>
    </div>

    <template v-if="!prayer.selectedCity">
      <StateBlock
        state="empty"
        title="Belum ada kota dipilih"
        message="Pilih provinsi dan kabupaten/kota untuk melihat jadwal sholat serta countdown ke waktu sholat berikutnya. Pilihan Anda sebagai tamu tersimpan di perangkat ini."
      />
      <p v-if="prayer.hijriPayload" class="tiny prayer__hijri-note">
        Tanggal Hijriah hari ini: <strong>{{ prayer.hijri.formatted }}</strong>
        <template v-if="hijriOffset !== 0">
          (offset {{ hijriOffset > 0 ? '+' : '' }}{{ hijriOffset }})
        </template>
      </p>
    </template>

    <template v-else-if="selectedCity">
      <div class="card card--accent prayer__next">
        <div class="prayer__next-deco" aria-hidden="true" />
        <p class="prayer__city-line">
          {{ selectedCity.name }} · Zona {{ selectedCity.zone }}
        </p>

        <StateBlock
          v-if="scheduleLoading"
          state="loading"
          :skeleton-rows="2"
          title="Memuat jadwal sholat"
        />

        <StateBlock
          v-else-if="prayer.scheduleError && !todayRow"
          state="error"
          :message="prayer.scheduleError"
          action-label="Coba lagi"
          @action="prayer.loadSchedule()"
        />

        <template v-else-if="prayer.nextPrayer">
          <p class="prayer__next-label">
            Menuju {{ prayer.nextPrayer.label }}
            <template v-if="prayer.nextPrayer.isTomorrow"> (besok)</template>
            pukul {{ prayer.nextPrayer.time }} {{ selectedCity.zone }}
          </p>
          <p class="prayer__countdown" data-testid="prayer-countdown">{{ prayer.countdown }}</p>
          <p class="prayer__next-note">
            Countdown dihitung menurut zona waktu kota, bukan zona waktu perangkat.
          </p>
        </template>
        <p v-else class="prayer__next-note">
          Countdown belum tersedia. Jadwal bulan ini dan bulan depan belum termuat.
        </p>

        <p class="prayer__hijri">
          <span class="prayer__next-note">Tanggal Hijriah:</span>
          <strong>{{ prayer.hijri.formatted }}</strong>
          <span v-if="hijriOffset !== 0" class="prayer__next-note">
            (offset {{ hijriOffset > 0 ? '+' : '' }}{{ hijriOffset }})
          </span>
        </p>
      </div>

      <p v-if="prayer.scheduleNotice" class="notice" role="status" data-testid="stale-notice">
        {{ prayer.scheduleNotice }}
      </p>

      <div
        v-if="prayer.showFastingBanner && prayer.fastingBannerMessage"
        class="card card--warning stack--tight prayer__fasting"
        role="status"
        data-testid="fasting-banner"
      >
        <p class="card__title">Pengingat puasa sunnah</p>
        <p class="small">{{ prayer.fastingBannerMessage }}</p>
        <p class="tiny">
          Pengingat tampil setelah Maghrib untuk puasa besok. Tanggal yang dikecualikan
          (Ramadhan, Idul Fitri, dan 10–13 Dzulhijjah) tidak pernah diingatkan.
        </p>
      </div>

      <div class="card card--flat prayer__schedule" aria-label="Jadwal hari ini">
        <div class="list-row">
          <span class="card__label">Jadwal shalat hari ini</span>
          <span class="tiny">{{ todayLabel }}</span>
        </div>

        <p v-if="!todayRow && prayer.scheduleLoading" class="tiny prayer__loading">Memuat…</p>

        <ul v-else-if="todayRow" class="prayer__list">
          <li class="prayer__row">
            <span class="prayer__name">Imsak</span>
            <span class="prayer__time">{{ displayTime(todayRow.imsak) }}</span>
          </li>
          <li
            v-for="column in prayerColumns"
            :key="column.key"
            class="prayer__row"
            :class="{ 'prayer__row--active': isHighlighted(column.key) }"
          >
            <span class="prayer__name">{{ column.label }}</span>
            <span class="prayer__time">{{ displayTime(todayRow[column.key]) }}</span>
          </li>
          <li class="prayer__row">
            <span class="prayer__name">Terbit</span>
            <span class="prayer__time">{{ displayTime(todayRow.sunrise) }}</span>
          </li>
        </ul>

        <p v-else class="tiny prayer__loading">Jadwal hari ini belum tersedia.</p>

        <div class="list-row">
          <span class="tiny">Sumber: EQuran.id (Bimas Islam Kemenag RI).</span>
        </div>
      </div>

      <div class="card stack--tight">
        <p class="card__title">Suara adzan</p>
        <div class="row">
          <button
            class="btn btn--sm"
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
            class="chip chip--soft"
            type="button"
            data-testid="adzan-test"
            @click="prayer.replayAdzan()"
          >
            Uji suara adzan
          </button>
        </div>
        <p class="tiny">
          Adzan berbunyi saat aplikasi terbuka. Tidak bersuara saat aplikasi ditutup.
        </p>
        <p v-if="prayer.adzanNotice" class="notice" role="status">{{ prayer.adzanNotice }}</p>
        <p v-if="prayer.lastAdzanError" class="notice notice--error" role="alert">
          {{ prayer.lastAdzanError }}
        </p>
      </div>
    </template>

    <div class="row">
      <RouterLink class="chip chip--soft" to="/ibadah/quran">Baca Al-Qur'an</RouterLink>
      <RouterLink class="chip chip--soft" to="/ibadah/dzikir">Doa, Al-Ma'tsurat &amp; Tasbih</RouterLink>
    </div>

    <p v-if="!auth.isAuthenticated" class="tiny">
      Sebagai tamu, pilihan kota hanya tersimpan di perangkat ini.
      <RouterLink class="prayer__link" :to="{ name: 'login', query: { next: '/ibadah' } }">Masuk</RouterLink>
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
  gap: 0.75rem;
}

.prayer__field {
  flex: 1 1 8rem;
  min-width: 0;
}

.prayer__next {
  position: relative;
  overflow: hidden;
  padding: 1rem 1.125rem 1.125rem;
  display: flex;
  flex-direction: column;
  gap: 0.375rem;
}

.prayer__next-deco {
  position: absolute;
  right: -18px;
  top: -22px;
  width: 140px;
  height: 140px;
  border-radius: 50%;
  background: var(--accent-decor);
  pointer-events: none;
}

.prayer__city-line {
  position: relative;
  font-size: var(--font-size-tiny);
  font-weight: 600;
  color: var(--text-on-accent-muted);
}

.prayer__next-label {
  position: relative;
  font-size: var(--font-size-small);
  font-weight: 500;
  color: var(--text-on-accent-muted);
}

.prayer__countdown {
  position: relative;
  margin: 0;
  font-size: clamp(2.25rem, 8vw, 3.25rem);
  font-weight: 700;
  letter-spacing: 0.02em;
  font-variant-numeric: tabular-nums;
  line-height: 1.1;
  color: #ffffff;
}

.prayer__next-note {
  position: relative;
  font-size: var(--font-size-tiny);
  color: var(--text-on-accent-muted);
}

.prayer__hijri {
  position: relative;
  display: flex;
  flex-wrap: wrap;
  gap: 0.375rem;
  align-items: baseline;
  color: #ffffff;
  font-size: var(--font-size-small);
}

.prayer__fasting {
  border-left: 4px solid var(--warning-text);
}

.prayer__schedule {
  padding: 0;
}

.prayer__list {
  list-style: none;
  margin: 0;
  padding: 0 0.375rem 0.5rem;
}

.prayer__row {
  display: flex;
  align-items: center;
  justify-content: space-between;
  min-height: 28px;
  padding: 0.25rem 0.75rem;
  border-radius: 10px;
}

.prayer__row + .prayer__row {
  margin-top: 0.25rem;
}

.prayer__row--active {
  background: var(--accent-soft);
}

.prayer__name {
  font-size: var(--font-size-body);
  font-weight: 500;
  color: var(--text-body);
}

.prayer__time {
  font-size: var(--font-size-body);
  font-weight: 600;
  color: var(--text-primary);
  font-variant-numeric: tabular-nums;
}

.prayer__row--active .prayer__name,
.prayer__row--active .prayer__time {
  color: var(--accent-primary-strong);
  font-weight: 700;
}

.prayer__loading {
  padding: 0 1rem 0.75rem;
}

.prayer__link {
  color: var(--accent-link);
  font-weight: 600;
}

.prayer__hijri-note {
  text-align: center;
}
</style>
