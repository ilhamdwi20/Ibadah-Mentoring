<script setup lang="ts">
import { RouterLink } from 'vue-router'
</script>

<template>
  <section class="notfound card stack">
    <h1>Halaman tidak ditemukan</h1>
    <p class="muted">Alamat yang Anda buka tidak tersedia.</p>
    <RouterLink class="btn" to="/">Kembali ke beranda</RouterLink>
  </section>
</template>

<style scoped>
.notfound {
  max-width: 28rem;
  margin: 0 auto;
  text-align: center;
}
</style>
