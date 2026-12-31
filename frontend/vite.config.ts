import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { VitePWA } from 'vite-plugin-pwa'
import { fileURLToPath, URL } from 'node:url'

// Fase 1 - Fondasi: kerangka PWA. Manifest dan Service Worker disiapkan di sini
// supaya pemasangan ke Home Screen dan cache app shell sudah benar sejak awal.
// Konten ibadah offline (IndexedDB) menyusul di Fase 4.
export default defineConfig({
  plugins: [
    vue(),
    VitePWA({
      registerType: 'prompt',
      manifest: {
        name: 'Ibadah Mentoring',
        short_name: 'Ibadah',
        description: 'Ibadah harian dan monitoring mentoring',
        lang: 'id',
        start_url: '/',
        display: 'standalone',
        background_color: '#F5F5F7',
        theme_color: '#0071E3',
        icons: [
          { src: '/icons/icon-192.png', sizes: '192x192', type: 'image/png' },
          { src: '/icons/icon-512.png', sizes: '512x512', type: 'image/png' },
          { src: '/icons/icon-512.png', sizes: '512x512', type: 'image/png', purpose: 'maskable' },
        ],
      },
      workbox: {
        globPatterns: ['**/*.{js,css,html,svg,png,woff2}'],
        navigateFallback: '/index.html',
        // SEC-10: respons privat tidak boleh masuk Cache Storage.
        navigateFallbackDenylist: [/^\/api\//],
        runtimeCaching: [
          {
            urlPattern: /^https?:\/\/.*\/api\/v1\/(me|admin|auth|mentoring|yaumiyah)/,
            handler: 'NetworkOnly',
          },
        ],
      },
      devOptions: { enabled: false },
    }),
  ],
  resolve: {
    alias: {
      '@': fileURLToPath(new URL('./src', import.meta.url)),
    },
  },
  server: {
    port: 5173,
    proxy: {
      '/api': {
        target: 'http://localhost:8080',
        changeOrigin: true,
      },
    },
  },
})
