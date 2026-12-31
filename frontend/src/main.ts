import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'
import { setUnauthorizedHandler } from '@/api/client'
import { useAuthStore } from './stores/auth'
import { usePrefsStore } from './stores/prefs'
import './styles/base.css'

const app = createApp(App)
const pinia = createPinia()

app.use(pinia)
usePrefsStore(pinia).applyDocument()

// Sesi yang dicabut/di-reset/dinonaktifkan (401) harus langsung membersihkan
// data lokal dan membawa pengguna kembali ke layar masuk.
const auth = useAuthStore(pinia)
setUnauthorizedHandler(() => {
  if (!auth.isAuthenticated) return

  void auth.expireSession().then(() => {
    if (router.currentRoute.value.name !== 'login') {
      void router.replace({
        name: 'login',
        query: { next: router.currentRoute.value.fullPath },
      })
    }
  })
})

app.use(router)
app.mount('#app')

// PRD Bab 7: minta penyimpanan persisten agar dataset offline tidak mudah
// dibersihkan peramban. Tidak fatal bila API tidak tersedia atau ditolak.
if (typeof navigator !== 'undefined' && typeof navigator.storage?.persist === 'function') {
  void navigator.storage.persist().catch(() => undefined)
}
