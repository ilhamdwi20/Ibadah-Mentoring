<script setup lang="ts">
import { computed, onMounted, ref, watch } from 'vue'
import { useRouter } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
import { PRAYER_LABELS, PRAYER_ORDER } from '@/lib/prayer'
import { usePrayerStore } from '@/stores/prayer'

/**
 * P11 Pilih kota (FR-PRY-02, FR-PRN-02).
 *
 * - Provinsi → kabupaten/kota dari data resmi Kemenag (cache offline).
 * - Zona waktu (WIB/WITA/WIT) tampil otomatis mengikuti kota.
 * - Simpan memanggil `prayer.setCity` (mengutamakan preferensi akun bila
 *   login; tersimpan di perangkat saat tamu).
 * - Pratinjau jadwal hari ini memakai jadwal kota yang tersimpan.
 */
const prayer = usePrayerStore()
const router = useRouter()

const province = ref(prayer.selectedCity?.province ?? '')
const cityCode = ref(prayer.selectedCity?.code ?? '')
const saving = ref(false)
const savedMessage = ref<string | null>(null)

const citiesInProvince = computed(() =>
  prayer.cities.filter((city) => city.province === province.value),
)

const selectedCity = computed(() => prayer.selectedCity)

const previewRows = computed(() => {
  const day = prayer.todaySchedule
  if (!day) return []
  return PRAYER_ORDER.map((key) => ({
    key,
    label: PRAYER_LABELS[key],
    time: (day[key] ?? '—').replace(':', '.'),
  }))
})

watch(
  () => prayer.selectedCity?.code,
  (code) => {
    cityCode.value = code ?? ''
    if (prayer.selectedCity) province.value = prayer.selectedCity.province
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

async function save(): Promise<void> {
  const city = prayer.cities.find((item) => item.code === cityCode.value) ?? null
  if (!city) return
  saving.value = true
  savedMessage.value = null
  try {
    await prayer.setCity(city)
    await prayer.loadSchedule()
    savedMessage.value = `Kota disimpan: ${city.name} (${city.zone}).`
  } finally {
    saving.value = false
  }
}

function back(): void {
  void router.push({ name: 'home' })
}
</script>

<template>
  <section class="page city">
    <button type="button" class="back-pill" @click="back">‹ Kembali</button>

    <div>
      <h1>Pilih kota</h1>
      <p class="page-head__sub">Untuk jadwal shalat · dapat diubah kapan saja.</p>
    </div>

    <StateBlock
      v-if="prayer.citiesLoading && prayer.cities.length === 0"
      state="loading"
      :skeleton-rows="3"
      title="Memuat daftar kota"
    />

    <StateBlock
      v-else-if="prayer.citiesError && prayer.cities.length === 0"
      state="error"
      :message="prayer.citiesError"
      action-label="Coba lagi"
      @action="prayer.loadCities(true)"
    />

    <template v-else>
      <div class="card stack--tight">
        <label class="label" for="city-province">Provinsi</label>
        <select
          id="city-province"
          v-model="province"
          class="field"
          data-testid="province-select"
          @change="onProvinceChange"
        >
          <option value="">Pilih provinsi</option>
          <option v-for="name in prayer.provinces" :key="name" :value="name">{{ name }}</option>
        </select>

        <label class="label" for="city-code">Kabupaten / kota</label>
        <select
          id="city-code"
          v-model="cityCode"
          class="field"
          data-testid="city-select"
          :disabled="province === '' || citiesInProvince.length === 0"
        >
          <option value="">Pilih kota</option>
          <option v-for="city in citiesInProvince" :key="city.code" :value="city.code">
            {{ city.name }}
          </option>
        </select>

        <div class="city__zone card card--soft row row--between">
          <div>
            <p class="card__label">Zona waktu</p>
            <p class="strong">{{ selectedCity?.zone ?? '—' }}</p>
          </div>
          <span class="chip chip--soft">Otomatis</span>
        </div>

        <p class="tiny">Daftar kota mengikuti data resmi Kemenag.</p>
      </div>

      <p v-if="savedMessage" class="notice" role="status">{{ savedMessage }}</p>

      <button type="button" class="btn btn--block" :disabled="saving || cityCode === ''" @click="save">
        {{ saving ? 'Menyimpan…' : 'Simpan' }}
      </button>

      <div v-if="previewRows.length > 0" class="card card--flat city__preview">
        <div class="list-row">
          <span class="card__label">Jadwal hari ini · {{ selectedCity?.name }}</span>
        </div>
        <div class="city__preview-grid">
          <div v-for="row in previewRows" :key="row.key" class="city__preview-col">
            <span class="tiny">{{ row.label }}</span>
            <span class="city__preview-time">{{ row.time }}</span>
          </div>
        </div>
      </div>
    </template>
  </section>
</template>

<style scoped>
.city__zone {
  margin-top: 0.75rem;
}

.city__preview {
  padding: 0;
}

.city__preview-grid {
  display: flex;
  justify-content: space-between;
  gap: 0.25rem;
  padding: 0.75rem 1rem 1rem;
  flex-wrap: wrap;
}

.city__preview-col {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  min-width: 3rem;
}

.city__preview-time {
  font-size: var(--font-size-body);
  font-weight: 700;
}
</style>
