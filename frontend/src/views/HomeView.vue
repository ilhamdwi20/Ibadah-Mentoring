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
        Ibadah harian dan monitoring mentoring. Jadwal sholat, Al-Qur'an, doa,
        Al-Ma'tsurat, dan tasbih dapat dibuka kapan saja, termasuk saat offline.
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
      <h2>Ibadah harian</h2>
      <div class="home__links">
        <RouterLink class="home__link" to="/ibadah">
          <strong>Jadwal Sholat &amp; Kalender</strong>
          <span class="muted">
            Jadwal Kemenag RI, countdown, adzan saat aplikasi terbuka, tanggal Hijriah,
            dan pengingat puasa sunnah.
          </span>
        </RouterLink>
        <RouterLink class="home__link" to="/ibadah/quran">
          <strong>Al-Qur'an</strong>
          <span class="muted">
            114 surah dan 30 juz, terjemah Kemenag, tafsir, latin, audio, bookmark privat,
            dan bacaan offline.
          </span>
        </RouterLink>
        <RouterLink class="home__link" to="/ibadah/dzikir">
          <strong>Doa, Al-Ma'tsurat &amp; Tasbih</strong>
          <span class="muted">
            Doa, Al-Ma'tsurat Sughro/Kubro pagi dan petang, tasbih digital, serta
            pintasan "Catat ke Yaumiyah".
          </span>
        </RouterLink>
      </div>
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

.home__links {
  display: grid;
  gap: 0.75rem;
}

.home__link {
  display: flex;
  flex-direction: column;
  gap: 0.25rem;
  padding: 0.875rem 1rem;
  border: 1px solid var(--surface-field-border);
  border-radius: var(--radius-field);
  color: var(--text-primary);
}

.home__link:hover,
.home__link:focus-visible {
  border-color: var(--accent-primary);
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
