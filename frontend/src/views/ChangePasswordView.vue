<script setup lang="ts">
import { ref } from 'vue'
import { useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()

const currentPassword = ref('')
const newPassword = ref('')
const confirmPassword = ref('')
const localError = ref<string | null>(null)
const submitting = ref(false)

async function submit(): Promise<void> {
  localError.value = null

  if (newPassword.value.length < 8) {
    localError.value = 'Password baru minimal 8 karakter.'
    return
  }

  if (newPassword.value !== confirmPassword.value) {
    localError.value = 'Konfirmasi password tidak sama.'
    return
  }

  submitting.value = true
  const ok = await auth.changePassword(currentPassword.value, newPassword.value)
  submitting.value = false

  if (ok) {
    await router.push({ name: 'login' })
  }
}
</script>

<template>
  <section class="change">
    <div class="card stack">
      <div>
        <h1>Ganti password</h1>
        <p class="muted">
          Password sementara hanya berlaku sekali. Buat password baru minimal 8 karakter.
        </p>
      </div>

      <form class="stack" @submit.prevent="submit">
        <div>
          <label class="label" for="current">Password saat ini</label>
          <input
            id="current"
            v-model="currentPassword"
            class="field"
            type="password"
            autocomplete="current-password"
            required
          />
        </div>

        <div>
          <label class="label" for="new">Password baru</label>
          <input
            id="new"
            v-model="newPassword"
            class="field"
            type="password"
            autocomplete="new-password"
            minlength="8"
            required
          />
        </div>

        <div>
          <label class="label" for="confirm">Ulangi password baru</label>
          <input
            id="confirm"
            v-model="confirmPassword"
            class="field"
            type="password"
            autocomplete="new-password"
            minlength="8"
            required
          />
        </div>

        <p v-if="localError || auth.error" class="change__error" role="alert">
          {{ localError || auth.error }}
        </p>

        <button class="btn" type="submit" :disabled="submitting">
          {{ submitting ? 'Menyimpan…' : 'Simpan password' }}
        </button>
      </form>
    </div>
  </section>
</template>

<style scoped>
.change {
  max-width: 26rem;
  margin: 0 auto;
}

.change__error {
  margin: 0;
  color: var(--danger-text);
  font-size: 0.875rem;
}
</style>
