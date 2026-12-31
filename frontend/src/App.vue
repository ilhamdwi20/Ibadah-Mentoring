<script setup lang="ts">
import { onBeforeUnmount, onMounted, watch } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import AdzanWatcher from '@/components/AdzanWatcher.vue'
import HijriBadge from '@/components/HijriBadge.vue'
import PwaUpdateBanner from '@/components/PwaUpdateBanner.vue'
import { useAuthStore } from '@/stores/auth'
import { useBookmarksStore } from '@/stores/bookmarks'
import { useContentStore } from '@/stores/content'
import { usePrayerStore } from '@/stores/prayer'
import { usePrefsStore } from '@/stores/prefs'
import { useYaumiyahShortcutStore } from '@/stores/yaumiyahShortcut'

const auth = useAuthStore()
const bookmarks = useBookmarksStore()
const content = useContentStore()
const prayer = usePrayerStore()
const prefs = usePrefsStore()
const shortcut = useYaumiyahShortcutStore()
const router = useRouter()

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
  <div class="shell">
    <PwaUpdateBanner />
    <AdzanWatcher />

    <header class="shell__bar">
      <div class="shell__brand-group">
        <RouterLink class="shell__brand" to="/">Ibadah Mentoring</RouterLink>
        <HijriBadge />
      </div>

      <nav class="shell__nav" aria-label="Navigasi utama">
        <RouterLink v-if="auth.isAuthenticated" to="/">Beranda</RouterLink>
        <RouterLink to="/ibadah">Ibadah</RouterLink>
        <RouterLink to="/ibadah/quran">Al-Qur'an</RouterLink>
        <RouterLink to="/ibadah/dzikir">Dzikir</RouterLink>
        <RouterLink v-if="auth.isAuthenticated" to="/privasi">Privasi</RouterLink>
        <RouterLink v-if="auth.isAdmin" to="/admin/pengguna">Pengguna</RouterLink>

        <RouterLink v-if="!auth.isAuthenticated" class="btn shell__login" to="/masuk">
          Masuk
        </RouterLink>
        <button
          v-else
          class="btn btn--secondary shell__logout"
          type="button"
          @click="handleLogout"
        >
          Keluar
        </button>
      </nav>
    </header>

    <main class="shell__main">
      <RouterView />
    </main>
  </div>
</template>

<style scoped>
.shell {
  min-height: 100vh;
  display: flex;
  flex-direction: column;
}

.shell__bar {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  padding: 1rem 1.5rem;
  background: var(--surface-card);
}

.shell__brand-group {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  flex-wrap: wrap;
}

.shell__brand {
  font-weight: 700;
  color: var(--text-primary);
  letter-spacing: -0.01em;
}

.shell__nav {
  display: flex;
  align-items: center;
  gap: 1.25rem;
  flex-wrap: wrap;
}

.shell__nav a {
  color: var(--accent-link);
  font-weight: 500;
}

.shell__nav a.router-link-active {
  font-weight: 700;
}

.shell__login,
.shell__logout {
  min-height: var(--touch-target);
  padding: 0 0.875rem;
}

.shell__nav a.shell__login {
  color: var(--text-inverse);
}

.shell__main {
  flex: 1;
  width: 100%;
  max-width: 960px;
  margin: 0 auto;
  padding: 1.5rem;
}

@media (max-width: 640px) {
  .shell__bar {
    flex-direction: column;
    align-items: flex-start;
  }
}
</style>
