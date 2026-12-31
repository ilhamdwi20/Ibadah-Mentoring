<script setup lang="ts">
import { onMounted } from 'vue'
import { RouterLink, RouterView, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()

onMounted(async () => {
  if (auth.user === null) {
    await auth.restore()
  }
})

async function handleLogout(): Promise<void> {
  await auth.logout()
  await router.push({ name: 'login' })
}
</script>

<template>
  <div class="shell">
    <header class="shell__bar">
      <RouterLink class="shell__brand" to="/">Ibadah Mentoring</RouterLink>

      <nav v-if="auth.isAuthenticated" class="shell__nav" aria-label="Navigasi utama">
        <RouterLink to="/">Beranda</RouterLink>
        <RouterLink to="/privasi">Privasi</RouterLink>
        <RouterLink v-if="auth.isAdmin" to="/admin/pengguna">Pengguna</RouterLink>
        <button class="btn btn--secondary shell__logout" type="button" @click="handleLogout">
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

.shell__logout {
  min-height: 36px;
  padding: 0 0.875rem;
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
