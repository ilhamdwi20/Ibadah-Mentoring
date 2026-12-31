import { createApp } from 'vue'
import { createPinia } from 'pinia'
import App from './App.vue'
import router from './router'
import { usePrefsStore } from './stores/prefs'
import './styles/base.css'

const app = createApp(App)
const pinia = createPinia()

app.use(pinia)
usePrefsStore(pinia).applyDocument()

app.use(router)
app.mount('#app')
