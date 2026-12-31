<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const username = ref('')
const password = ref('')
const submitting = ref(false)

async function submit(): Promise<void> {
  submitting.value = true

  const ok = await auth.login(username.value.trim(), password.value)

  submitting.value = false

  if (!ok) return

  if (auth.needsPasswordChange) {
    await router.push({ name: 'change-password' })
    return
  }

  const next = typeof route.query.next === 'string' ? route.query.next : '/'
  await router.push(next)
}
</script>

<template>
  <section class="login">
    <div class="card login__card stack">
      <div>
        <h1>Masuk</h1>
        <p class="muted">
          Akun dibuat oleh pembina. Tidak ada pendaftaran mandiri.
        </p>
      </div>

      <form class="stack" @submit.prevent="submit">
        <div>
          <label class="label" for="username">Username</label>
          <input
            id="username"
            v-model="username"
            class="field"
            name="username"
            autocomplete="username"
            required
          />
        </div>

        <div>
          <label class="label" for="password">Password</label>
          <input
            id="password"
            v-model="password"
            class="field"
            name="password"
            type="password"
            autocomplete="current-password"
            required
          />
        </div>

        <p v-if="auth.error" class="login__error" role="alert">{{ auth.error }}</p>

        <button class="btn" type="submit" :disabled="submitting">
          {{ submitting ? 'Memproses…' : 'Masuk' }}
        </button>
      </form>
    </div>
  </section>
</template>

<style scoped>
.login {
  display: flex;
  justify-content: center;
  padding-top: 2rem;
}

.login__card {
  width: 100%;
  max-width: 22rem;
}

.login__error {
  margin: 0;
  color: var(--danger-text);
  font-size: 0.875rem;
}
</style>
