<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()

const greeting = computed(() => {
  const name = auth.user?.name ?? ''
  return name ? `Assalamu'alaikum, ${name}` : 'Assalamu\'alaikum'
})

const needsPrivacyConsent = computed(() => auth.consents?.privacy === false)
</script>

<template>
  <section class="home stack">
    <div class="card stack">
      <h1>{{ greeting }}</h1>
      <p class="muted">
        Platform ini masih dalam tahap fondasi. Fitur mentoring dan amalan yaumiyah
        menyusul pada fase berikutnya.
      </p>
    </div>

    <div v-if="needsPrivacyConsent" class="card stack home__notice">
      <h2>Persetujuan privasi diperlukan</h2>
      <p class="muted">
        Baca pemberitahuan privasi lalu berikan persetujuan agar akun Anda menjadi
        peserta aktif.
      </p>
      <RouterLink class="btn" to="/privasi">Baca pemberitahuan privasi</RouterLink>
    </div>

    <div class="card stack">
      <h2>Akun</h2>
      <dl class="home__facts">
        <div>
          <dt class="muted">Username</dt>
          <dd>{{ auth.user?.username }}</dd>
        </div>
        <div>
          <dt class="muted">Peran</dt>
          <dd>{{ auth.user?.role }}</dd>
        </div>
        <div v-if="auth.consents">
          <dt class="muted">Persetujuan privasi</dt>
          <dd>{{ auth.consents.privacy ? 'Sudah' : 'Belum' }}</dd>
        </div>
      </dl>
    </div>
  </section>
</template>

<style scoped>
.home__notice {
  border-left: 4px solid var(--accent-primary);
}

.home__facts {
  display: grid;
  gap: 0.75rem;
  margin: 0;
}

.home__facts dt {
  font-size: 0.8125rem;
}

.home__facts dd {
  margin: 0;
  font-weight: 600;
}
</style>
