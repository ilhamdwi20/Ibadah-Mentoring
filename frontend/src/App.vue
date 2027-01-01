<script setup lang="ts">
import { computed, onBeforeUnmount, onMounted, watch } from 'vue'
import { RouterLink, RouterView, useRoute, useRouter } from 'vue-router'
import AdzanWatcher from '@/components/AdzanWatcher.vue'
import BottomNav from '@/components/BottomNav.vue'
import PwaUpdateBanner from '@/components/PwaUpdateBanner.vue'
import { useAuthStore } from '@/stores/auth'
import { useBookmarksStore } from '@/stores/bookmarks'
import { useContentStore } from '@/stores/content'
import { usePrayerStore } from '@/stores/prayer'
import { usePrefsStore } from '@/stores/prefs'
import { useYaumiyahShortcutStore } from '@/stores/yaumiyahShortcut'

/**
 * Kerangka aplikasi Fase 5 mengikuti Figma: mobile-first, tanpa bilah atas
 * desktop, dengan navigasi bawah 5 butir (Beranda, Qur'an, Dzikir, Amalan,
 * Akun). Layar admin memakai kerangka lebar tanpa navigasi bawah.
 */
const auth = useAuthStore()
const bookmarks = useBookmarksStore()
const content = useContentStore()
const prayer = usePrayerStore()
const prefs = usePrefsStore()
const shortcut = useYaumiyahShortcutStore()
const route = useRoute()
const router = useRouter()

/** Layar tanpa navigasi bawah: masuk, ganti password, admin. */
const hideNav = computed(() => {
  const name = String(route.name ?? '')
  return (
    name === 'login' ||
    name === 'change-password' ||
    name === 'not-found' ||
    route.path.startsWith('/admin')
  )
})

const isWide = computed(() => route.path.startsWith('/admin'))

const isAdminRoute = computed(() => route.path.startsWith('/admin'))

/** Layar penuh tanpa padding shell: P0 masuk memakai hero gelap + sheet. */
const isFullBleed = computed(() => {
  const name = String(route.name ?? '')
  return name === 'login' || name === 'scan' || name === 'dzikir'
})

onMounted(async () => {
  prefs.applyDocument()
  content.setOnline(typeof navigator === 'undefined' || navigator.onLine !== false)

  if (auth.user === null) {
    await auth.restore()
  }

  void prayer.initialize()
})

function handleOnline(): void {
  // Bila logout sebelumnya gagal karena offline, cabut sesi server sekarang
  // agar pembukaan berikutnya tidak memulihkan akun lama.
  void auth.retryPendingLogout()
}

onMounted(() => {
  if (typeof window !== 'undefined') {
    window.addEventListener('online', handleOnline)
  }
})

onBeforeUnmount(() => {
  if (typeof window !== 'undefined') {
    window.removeEventListener('online', handleOnline)
  }
})

// Sinkronkan keadaan memori dengan sesi: saat masuk pulihkan preferensi kota
// akun; saat keluar bersihkan data di memori setelah SEC-10 menghapus data
// lokal di auth.logout().
watch(
  () => auth.isAuthenticated,
  async (isAuthenticated) => {
    if (isAuthenticated) {
      await prayer.syncPreferenceFromAuth()
      return
    }

    prefs.resetAfterLogout()
    prayer.resetMemory()
    content.resetMemory()
    bookmarks.reset()
    shortcut.reset()
  },
)

async function handleLogout(): Promise<void> {
  await auth.logout()
  await router.push({ name: 'login' })
}
</script>

<template>
  <div class="shell" :class="{ 'shell--wide': isWide, 'shell--admin': isAdminRoute }">
    <PwaUpdateBanner />
    <AdzanWatcher />

    <main
      class="shell__main"
      :class="{ 'shell__main--no-nav': hideNav, 'shell__main--full': isFullBleed }"
    >
      <RouterView />
    </main>

    <BottomNav v-if="!hideNav" />

    <footer v-if="isAdminRoute && auth.isAuthenticated" class="shell__admin-foot">
      <RouterLink class="tiny" to="/">← Kembali ke aplikasi peserta</RouterLink>
      <button type="button" class="btn btn--ghost btn--sm" @click="handleLogout">Keluar</button>
    </footer>
  </div>
</template>

<style scoped>
.shell__admin-foot {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  max-width: 1180px;
  width: 100%;
  margin: 0 auto;
  padding: 0 1.25rem 2rem;
}

/* WCAG 2.2 2.5.8: tautan footer admin minimal 24 px tinggi. */
.shell__admin-foot a {
  display: inline-flex;
  align-items: center;
  min-height: 24px;
}
</style>
