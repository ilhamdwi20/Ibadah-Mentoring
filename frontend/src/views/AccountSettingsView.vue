<script setup lang="ts">
import { RouterLink } from 'vue-router'
import IbadahSettings from '@/components/IbadahSettings.vue'
import { useAuthStore } from '@/stores/auth'

/**
 * Pengaturan tampilan & cache offline (FR-QRN-08): dark mode, ukuran huruf
 * Arab, sinkronisasi konten, hapus cache lokal, dan info versi.
 */
const auth = useAuthStore()
</script>

<template>
  <section class="page settings-page">
    <RouterLink class="back-pill" :to="{ name: 'akun' }">‹ Akun</RouterLink>

    <div>
      <h1>Tampilan dan cache offline</h1>
      <p class="page-head__sub">Pengaturan tersimpan di perangkat ini.</p>
    </div>

    <IbadahSettings />

    <div class="card stack--tight">
      <p class="card__title">Akun</p>
      <p class="tiny">{{ auth.user?.name }} · {{ auth.user?.username }}</p>
      <p class="tiny">
        Peran: {{ auth.isSuperAdmin ? 'Super admin' : auth.isAdmin ? 'Pembina' : 'Peserta' }}
      </p>
      <RouterLink class="btn btn--secondary btn--sm" :to="{ name: 'change-password' }">
        Ganti password
      </RouterLink>
    </div>
  </section>
</template>
