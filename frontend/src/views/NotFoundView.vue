<script setup lang="ts">
import { RouterLink } from 'vue-router'
import StateBlock from '@/components/StateBlock.vue'
</script>

<template>
  <section class="page notfound">
    <StateBlock
      state="empty"
      title="Halaman tidak ditemukan"
      message="Alamat yang Anda buka tidak tersedia atau sudah dipindahkan."
      title-tag="h1"
    />
    <RouterLink class="btn btn--block" to="/">Kembali ke beranda</RouterLink>
  </section>
</template>

<style scoped>
.notfound {
  max-width: 28rem;
  margin: 0 auto;
  padding-top: 2.5rem;
}
</style>
