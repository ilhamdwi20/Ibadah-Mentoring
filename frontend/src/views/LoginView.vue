<script setup lang="ts">
import { ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

/**
 * P0 Masuk (FR-AUTH-03).
 *
 * - Hero malam: logo, judul "Tenang beribadah, tumbuh bersama".
 * - Sheet terang: form Masuk (username + password dengan toggle Lihat).
 * - "Lupa password? Minta pembina mereset akun." (tidak ada reset mandiri).
 * - "Lanjut tanpa login" untuk membaca Al-Qur'an, dzikir, jadwal shalat
 *   (FR-PRY-02, FR-QRN-05) - konten publik tetap tersedia.
 */
const auth = useAuthStore()
const route = useRoute()
const router = useRouter()

const username = ref('')
const password = ref('')
const showPassword = ref(false)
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

function continueAsGuest(): void {
  void router.push({ name: 'ibadah' })
}
</script>

<template>
  <section class="login">
    <div class="login__hero">
      <div class="login__sky" aria-hidden="true">
        <span v-for="n in 14" :key="n" class="login__star" :style="{ '--i': n }" />
        <span class="login__moon" />
        <span class="login__skyline login__skyline--dome" />
        <span class="login__skyline login__skyline--body" />
        <span class="login__skyline login__skyline--tower" />
        <span class="login__skyline login__skyline--peak" />
        <span class="login__skyline login__skyline--hill" />
        <span class="login__skyline login__skyline--ground" />
      </div>

      <div class="login__brand">
        <span class="login__mark" aria-hidden="true">☾</span>
        <div>
          <p class="login__brand-name">Mentoring</p>
          <p class="login__brand-sub">Platform ibadah &amp; mentoring</p>
        </div>
      </div>

      <h1 class="login__headline">Tenang beribadah,<br />tumbuh bersama.</h1>
      <p class="login__lead">
        Catat yaumiyah, baca Al-Qur'an, dan tetap terhubung dengan pembina.
      </p>
    </div>

    <div class="login__sheet">
      <div>
        <h2 class="login__title">Masuk</h2>
        <p class="login__sub">Akun dibuat oleh admin.</p>
      </div>

      <form class="stack" @submit.prevent="submit">
        <div class="field-group">
          <label class="label" for="username">Username</label>
          <input
            id="username"
            v-model="username"
            class="field"
            name="username"
            autocomplete="username"
            placeholder="Masukkan username"
            required
          />
        </div>

        <div class="field-group">
          <label class="label" for="password">Password</label>
          <div class="login__pw">
            <input
              id="password"
              v-model="password"
              class="field login__pw-input"
              name="password"
              :type="showPassword ? 'text' : 'password'"
              autocomplete="current-password"
              placeholder="Masukkan password"
              required
            />
            <button
              type="button"
              class="login__pw-toggle"
              aria-label="Tampilkan password"
              @click="showPassword = !showPassword"
            >
              {{ showPassword ? 'Sembunyikan' : 'Lihat' }}
            </button>
          </div>
        </div>

        <p v-if="auth.error" class="notice notice--error login__error" role="alert">
          {{ auth.error }}
        </p>

        <button class="btn btn--block" type="submit" :disabled="submitting">
          {{ submitting ? 'Memproses…' : 'Masuk' }}
        </button>
      </form>

      <p class="login__forgot">Lupa password? Minta pembina mereset akun.</p>

      <div class="login__divider" role="presentation">
        <span>atau</span>
      </div>

      <button type="button" class="btn btn--secondary btn--block" @click="continueAsGuest">
        Baca Qur'an, dzikir, dan jadwal shalat
      </button>
      <p class="login__guest-note">Tanpa login · konten tetap tersedia offline.</p>
    </div>
  </section>
</template>

<style scoped>
.login {
  display: flex;
  flex-direction: column;
  min-height: 100dvh;
  width: 100%;
  background: #0c2a3a;
}

.login__hero {
  position: relative;
  overflow: hidden;
  padding: 2.5rem 1.5rem 4rem;
  background: #0c2a3a;
}

.login__sky {
  position: absolute;
  inset: 0;
  pointer-events: none;
}

.login__star {
  position: absolute;
  width: 2px;
  height: 2px;
  border-radius: 50%;
  background: rgba(255, 255, 255, 0.7);
  top: calc(((var(--i) * 37) % 190) * 1px + 20px);
  left: calc(((var(--i) * 71) % 380) * 1px);
  opacity: calc(0.35 + ((var(--i) * 13) % 6) * 0.1);
}

.login__moon {
  position: absolute;
  right: 3.5rem;
  top: 3.75rem;
  width: 28px;
  height: 28px;
  border-radius: 50%;
  box-shadow: 8px 6px 0 0 #f5e6c8;
}

.login__skyline {
  position: absolute;
  bottom: 0;
  background: #0a2433;
}

.login__skyline--dome {
  right: 1.75rem;
  bottom: 3rem;
  width: 72px;
  height: 72px;
  border-radius: 50%;
}

.login__skyline--body {
  right: 6rem;
  bottom: 2.25rem;
  width: 136px;
  height: 40px;
}

.login__skyline--tower {
  right: 8.75rem;
  bottom: 1.5rem;
  width: 9px;
  height: 84px;
}

.login__skyline--peak {
  right: 8.5rem;
  bottom: 1.25rem;
  width: 13px;
  height: 13px;
  border-radius: 50%;
}

.login__skyline--hill {
  left: 0;
  bottom: 1rem;
  width: 96px;
  height: 38px;
  border-radius: 40% 40% 0 0;
  background: #0b2736;
}

.login__skyline--ground {
  left: 0;
  bottom: 0;
  width: 100%;
  height: 20px;
}

.login__brand {
  position: relative;
  display: flex;
  align-items: center;
  gap: 0.625rem;
}

.login__mark {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 34px;
  height: 34px;
  border-radius: 50%;
  /* Di hero gelap (#0c2a3a), penanda memakai hijau sedang tetap agar teks
     putih di atasnya memenuhi 4,5:1 di kedua tema (5,7:1). */
  background: #247457;
  color: #ffffff;
  font-size: 16px;
}

.login__brand-name {
  font-size: 16px;
  font-weight: 700;
  color: #ffffff;
  line-height: 1.2;
}

.login__brand-sub {
  font-size: 11px;
  font-weight: 500;
  color: #9dbfc9;
}

.login__headline {
  position: relative;
  margin-top: 2.5rem;
  font-size: 27px;
  font-weight: 700;
  line-height: 1.2;
  color: #ffffff;
}

.login__lead {
  position: relative;
  margin-top: 1rem;
  max-width: 15rem;
  font-size: 12px;
  color: #9dbfc9;
}

.login__sheet {
  flex: 1 1 auto;
  display: flex;
  flex-direction: column;
  gap: 1rem;
  padding: 1.75rem 1.5rem 2rem;
  margin-top: -1.5rem;
  border-radius: 28px 28px 0 0;
  background: var(--surface-page);
}

.login__title {
  font-size: var(--font-size-title);
  font-weight: 700;
}

.login__sub {
  margin-top: 0.25rem;
  font-size: var(--font-size-small);
  color: var(--text-secondary);
}

.login__pw {
  position: relative;
}

.login__pw-input {
  padding-right: 5.5rem;
}

.login__pw-toggle {
  position: absolute;
  top: 50%;
  right: 0.875rem;
  transform: translateY(-50%);
  border: 0;
  background: none;
  padding: 0;
  font-size: 12px;
  font-weight: 600;
  color: var(--accent-link);
}

.login__error {
  margin: 0;
}

.login__forgot {
  text-align: center;
  font-size: 12px;
  font-weight: 500;
  color: var(--text-secondary);
}

.login__divider {
  display: flex;
  align-items: center;
  gap: 0.75rem;
  font-size: 11px;
  font-weight: 500;
  color: var(--text-tertiary);
}

.login__divider::before,
.login__divider::after {
  content: '';
  flex: 1 1 0;
  border-top: 1px solid var(--surface-card-border);
}

.login__guest-note {
  text-align: center;
  font-size: 11px;
  color: var(--text-tertiary);
}
</style>
