import { defineConfig } from 'vite'
import vue from '@vitejs/plugin-vue'
import { VitePWA } from 'vite-plugin-pwa'
import { fileURLToPath, URL } from 'node:url'

// Fase 1 - Fondasi: kerangka PWA. Manifest dan Service Worker disiapkan di sini
// supaya pemasangan ke Home Screen dan cache app shell sudah benar sejak awal.
// Fase 4: app shell + audio adzan di-precache; semua /api/ NetworkOnly (SEC-10);
// konten ibadah offline disimpan di IndexedDB oleh aplikasi (bukan Cache Storage).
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
        globPatterns: ['**/*.{js,css,html,svg,png,woff2,wav,mp3}'],
        navigateFallback: '/index.html',
        // SEC-10: respons privat tidak boleh masuk Cache Storage. Semua panggilan
        // /api/ (termasuk jadwal sholat, kalender, Al-Qur'an, dzikir, bookmark)
        // selalu lewat jaringan dan tidak pernah di-cache Service Worker.
        navigateFallbackDenylist: [/^\/api\//],
        runtimeCaching: [
          {
            urlPattern: /\/api\//,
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
