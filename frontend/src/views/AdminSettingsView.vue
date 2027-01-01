<script setup lang="ts">
import { computed, onMounted, ref } from 'vue'
import StateBlock from '@/components/StateBlock.vue'
import { api, ApiError } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import type { AppSettingRow } from '@/types/fase5'

/**
 * A3 Pengaturan (super admin; FR-PRY-05, BR-18, FR-PRV-01, BR-20).
 *
 * - Lima kunci pengaturan yang diizinkan server: hijri_offset,
 *   halangan_excludes_tilawah, halangan_excludes_matsurat, enable_device_flag,
 *   mushaf_total_pages.
 * - Perubahan berlaku mulai siklus berikutnya (BR-18) - nilai efektif di
 *   server memakai effective_from; halaman menampilkan catatan itu.
 * - Pemberitahuan privasi: terbitkan versi baru (minta persetujuan ulang
 *   bila material). Versi lama tetap di riwayat (server menyimpan semua baris).
 * - Hanya super admin (403 untuk pembina); halaman menampilkan StateBlock
 *   terkunci bila peran tidak sesuai.
 */
const auth = useAuthStore()

const settings = ref<AppSettingRow[]>([])
const loading = ref(true)
const error = ref<string | null>(null)
const saving = ref(false)
const message = ref<string | null>(null)
const actionError = ref<string | null>(null)

const draft = ref<Record<string, string>>({})
const initial = ref<Record<string, string>>({})

const noticeVersion = ref('')
const noticeBody = ref('')
const noticeMaterial = ref(true)
const noticeSaving = ref(false)

const currentNotice = ref<{ version: string | null; published_at: string | null } | null>(null)

const canManage = computed(() => auth.isSuperAdmin)

const SETTING_LABELS: Record<string, string> = {
  hijri_offset: 'Koreksi Hijriah',
  halangan_excludes_tilawah: 'Tilawah tidak dihitung saat halangan',
  halangan_excludes_matsurat: "Al-Ma'tsurat tidak dihitung saat halangan",
  enable_device_flag: 'Penanda perangkat sama',
  mushaf_total_pages: 'Jumlah halaman mushaf',
}

const SETTING_HINTS: Record<string, string> = {
  hijri_offset: 'Selisih hari terhadap kalender Hijriah',
  halangan_excludes_tilawah: 'Aktif: tilawah tidak dinilai selama tanggal halangan.',
  halangan_excludes_matsurat: "Aktif: Al-Ma'tsurat tidak dinilai selama tanggal halangan.",
  enable_device_flag: 'Tandai scan dari perangkat yang sama.',
  mushaf_total_pages: 'Dipakai untuk batas target tilawah pekanan.',
}

const BOOLEAN_KEYS = ['halangan_excludes_tilawah', 'halangan_excludes_matsurat', 'enable_device_flag']

const orderedKeys = computed(() => {
  const order = [
    'hijri_offset',
    'halangan_excludes_tilawah',
    'halangan_excludes_matsurat',
    'enable_device_flag',
    'mushaf_total_pages',
  ]
  const present = new Set(settings.value.map((row) => row.key))
  return order.filter((key) => present.has(key))
})

const effectiveOf = computed<Record<string, string>>(() => {
  const map: Record<string, string> = {}
  for (const row of settings.value) {
    if (!(row.key in map)) map[row.key] = row.effective_from
  }
  return map
})

const dirty = computed(() =>
  orderedKeys.value.some((key) => (draft.value[key] ?? '') !== (initial.value[key] ?? '')),
)

function isBoolean(key: string): boolean {
  return BOOLEAN_KEYS.includes(key)
}

function isOn(key: string): boolean {
  return draft.value[key] === '1'
}

function toggleBoolean(key: string): void {
  draft.value[key] = isOn(key) ? '0' : '1'
}

function labelFor(key: string): string {
  return SETTING_LABELS[key] ?? key
}

function hintFor(key: string): string {
  return SETTING_HINTS[key] ?? ''
}

async function load(): Promise<void> {
  loading.value = true
  error.value = null
  try {
    const [settingsResult, noticeResult] = await Promise.all([
      api.get<AppSettingRow[]>('/admin/settings'),
      api.get<{ version: string | null; published_at: string | null }>('/privacy-notice').catch(() => ({ data: null })),
    ])
    settings.value = Array.isArray(settingsResult.data) ? settingsResult.data : []
    const nextDraft: Record<string, string> = {}
    for (const row of settings.value) {
      if (!(row.key in nextDraft)) nextDraft[row.key] = row.value ?? ''
    }
    draft.value = { ...nextDraft }
    initial.value = { ...nextDraft }
    currentNotice.value = noticeResult.data ?? null
    if (noticeResult.data?.version) {
      noticeVersion.value = ''
    }
  } catch (caught) {
    if (caught instanceof ApiError && caught.status === 403) {
      error.value = 'Hanya super admin yang dapat melihat pengaturan.'
    } else {
      error.value = caught instanceof ApiError ? caught.message : 'Tidak dapat memuat pengaturan.'
    }
  } finally {
    loading.value = false
  }
}

async function save(): Promise<void> {
  if (!dirty.value) {
    message.value = 'Tidak ada perubahan untuk disimpan.'
    return
  }
  saving.value = true
  message.value = null
  actionError.value = null
  try {
    const payload = orderedKeys.value
      .filter((key) => (draft.value[key] ?? '') !== (initial.value[key] ?? ''))
      .map((key) => ({
        key,
        value: draft.value[key] ?? '',
      }))
    await api.put('/admin/settings', { settings: payload })
    message.value = 'Pengaturan disimpan. Berlaku mulai siklus berikutnya (BR-18).'
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal menyimpan pengaturan.'
  } finally {
    saving.value = false
  }
}

async function publishNotice(): Promise<void> {
  if (noticeVersion.value.trim() === '') {
    actionError.value = 'Versi pemberitahuan wajib diisi.'
    return
  }
  if (noticeBody.value.trim() === '') {
    actionError.value = 'Isi pemberitahuan wajib diisi.'
    return
  }
  noticeSaving.value = true
  actionError.value = null
  message.value = null
  try {
    await api.post('/admin/privacy-notices', {
      version: noticeVersion.value.trim(),
      body: noticeBody.value.trim(),
      is_material: noticeMaterial.value,
    })
    message.value = `Pemberitahuan versi ${noticeVersion.value.trim()} diterbitkan.`
    noticeVersion.value = ''
    noticeBody.value = ''
    await load()
  } catch (caught) {
    actionError.value = caught instanceof ApiError ? caught.message : 'Gagal menerbitkan pemberitahuan.'
  } finally {
    noticeSaving.value = false
  }
}

onMounted(async () => {
  if (!canManage.value) {
    loading.value = false
    return
  }
  await load()
})
</script>

<template>
  <section class="page admin-settings">
    <div class="page-head">
      <div>
        <h1>Pengaturan</h1>
        <p class="page-head__sub">Konfigurasi global dan pemberitahuan privasi.</p>
      </div>
    </div>

    <StateBlock
      v-if="!canManage"
      state="locked"
      title="Hanya super admin"
      message="Konfigurasi hanya dapat diubah oleh super admin."
    />

    <StateBlock v-else-if="loading" state="loading" :skeleton-rows="5" title="Memuat pengaturan" />

    <StateBlock
      v-else-if="error"
      state="error"
      :message="error"
      action-label="Coba lagi"
      @action="load"
    />

    <template v-else>
      <p v-if="message" class="notice" role="status">{{ message }}</p>
      <p v-if="actionError" class="notice notice--error" role="alert">{{ actionError }}</p>

      <div class="card stack--tight">
        <p class="card__title">Pengaturan global</p>

        <template v-for="key in orderedKeys" :key="key">
          <div v-if="isBoolean(key)" class="list-row admin-settings__row">
            <div>
              <p class="card__title">{{ labelFor(key) }}</p>
              <p class="tiny">{{ hintFor(key) }}</p>
            </div>
            <button
              type="button"
              class="admin-settings__switch"
              :class="{ 'admin-settings__switch--on': isOn(key) }"
              role="switch"
              :aria-checked="isOn(key)"
              :aria-label="labelFor(key)"
              @click="toggleBoolean(key)"
            >
              <span class="admin-settings__switch-knob" />
            </button>
          </div>

          <div v-else class="stack--tight admin-settings__field">
            <label class="label" :for="`setting-${key}`">{{ labelFor(key) }}</label>
            <input
              :id="`setting-${key}`"
              v-model="draft[key]"
              class="field"
              type="text"
              inputmode="numeric"
              :placeholder="key === 'mushaf_total_pages' ? '604' : '0'"
            />
            <p class="tiny">{{ hintFor(key) }}</p>
            <p v-if="effectiveOf[key]" class="tiny">
              Berlaku sejak {{ effectiveOf[key] }}
            </p>
          </div>

          <hr class="admin-settings__divider" />
        </template>

        <button type="button" class="btn btn--block" :disabled="saving || !dirty" @click="save">
          {{ saving ? 'Menyimpan…' : 'Simpan' }}
        </button>
      </div>

      <div class="notice notice--soft">
        <strong>Perubahan pengaturan berlaku untuk seluruh kelompok setelah disimpan.</strong>
        Konfigurasi hanya dapat diubah oleh super admin.
      </div>

      <!-- Pemberitahuan privasi -->
      <div class="card stack--tight">
        <div class="row row--between row--nowrap">
          <p class="card__title">Pemberitahuan privasi</p>
          <span class="chip chip--accent">Aktif</span>
        </div>
        <p v-if="currentNotice?.version" class="tiny">
          Versi berlaku: {{ currentNotice.version }}
          <template v-if="currentNotice.published_at"> · {{ currentNotice.published_at }}</template>
        </p>

        <label class="label" for="notice-version">Versi</label>
        <input
          id="notice-version"
          v-model="noticeVersion"
          class="field"
          type="text"
          maxlength="32"
          placeholder="v1.1"
        />

        <label class="label" for="notice-body">Isi</label>
        <textarea
          id="notice-body"
          v-model="noticeBody"
          class="field admin-settings__body"
          rows="6"
          maxlength="50000"
          placeholder="Perubahan kebijakan akan meminta persetujuan ulang…"
        />

        <div class="list-row admin-settings__row">
          <div>
            <p class="card__title">Perubahan penting (minta persetujuan ulang)</p>
            <p class="tiny">Bila aktif, persetujuan lama menjadi basi dan pengguna diminta setuju ulang.</p>
          </div>
          <button
            type="button"
            class="admin-settings__switch"
            :class="{ 'admin-settings__switch--on': noticeMaterial }"
            role="switch"
            :aria-checked="noticeMaterial"
            aria-label="Perubahan penting"
            @click="noticeMaterial = !noticeMaterial"
          >
            <span class="admin-settings__switch-knob" />
          </button>
        </div>

        <p class="tiny">Versi lama tetap tersimpan di riwayat.</p>
        <button type="button" class="btn btn--block" :disabled="noticeSaving" @click="publishNotice">
          {{ noticeSaving ? 'Menerbitkan…' : 'Terbitkan' }}
        </button>
      </div>

      <!-- Riwayat versi -->
      <div class="card stack--tight">
        <p class="card__title">Riwayat versi</p>
        <p v-if="currentNotice?.version" class="tiny">
          {{ currentNotice.version }}
          <template v-if="currentNotice.published_at"> · {{ currentNotice.published_at }}</template>
          · berlaku
        </p>
        <p v-else class="tiny">Belum ada pemberitahuan privasi yang diterbitkan.</p>
      </div>
    </template>
  </section>
</template>

<style scoped>
.admin-settings__row {
  gap: 0.75rem;
  align-items: center;
}

.admin-settings__field {
  padding-top: 0.25rem;
}

.admin-settings__divider {
  border: 0;
  border-top: 1px solid var(--divider);
  margin: 0.25rem 0;
}

.admin-settings__body {
  min-height: 130px;
  padding: 0.625rem 0.875rem;
  resize: vertical;
}

.admin-settings__switch {
  position: relative;
  /* Rail 38x22 px, tetapi target sentuh tetap 24 px minimum (WCAG 2.2 2.5.8). */
  width: 38px;
  min-width: 38px;
  height: 22px;
  min-height: 24px;
  border: 0;
  border-radius: 11px;
  background: var(--neutral-chip-bg);
  padding: 0;
  flex: 0 0 auto;
}

.admin-settings__switch--on {
  background: var(--accent-primary);
}

.admin-settings__switch-knob {
  position: absolute;
  top: 2px;
  left: 2px;
  width: 18px;
  height: 18px;
  border-radius: 50%;
  background: #ffffff;
  transition: transform 0.15s ease;
}

.admin-settings__switch--on .admin-settings__switch-knob {
  transform: translateX(16px);
}
</style>
