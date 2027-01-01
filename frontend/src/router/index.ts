import { createRouter, createWebHistory } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

/**
 * Rute aplikasi.
 *
 * FR-AUTH-03: selama must_change_password aktif, semua rute privat dialihkan
 * ke layar ganti password. Rute admin memerlukan peran admin atau super admin
 * (PRD Bab 3); pemeriksaan objek tetap di server (SEC-02).
 *
 * Fase 4: layar ibadah (jadwal sholat, Al-Qur'an, dzikir) publik sehingga
 * tamu dapat membaca tanpa akun (FR-PRY-02, FR-QRN-05).
 *
 * Fase 5: rute mengikuti alur wireframe Figma (P0-P16, M1-M7, A1-A4).
 */
const router = createRouter({
  history: createWebHistory(),
  routes: [
    {
      path: '/masuk',
      name: 'login',
      component: () => import('@/views/LoginView.vue'),
      meta: { public: true },
    },
    {
      path: '/ganti-password',
      name: 'change-password',
      component: () => import('@/views/ChangePasswordView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/',
      name: 'home',
      component: () => import('@/views/HomeView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/privasi',
      name: 'privacy',
      component: () => import('@/views/PrivacyView.vue'),
      meta: { requiresAuth: true },
    },

    // --- Layar ibadah (publik, FR-PRY-02, FR-QRN-05) ----------------------
    {
      path: '/ibadah',
      name: 'ibadah',
      component: () => import('@/views/PrayerView.vue'),
      meta: { public: true },
    },
    {
      path: '/ibadah/kota',
      name: 'city',
      component: () => import('@/views/CityView.vue'),
      meta: { public: true },
    },
    {
      path: '/ibadah/quran',
      name: 'quran-index',
      component: () => import('@/views/QuranIndexView.vue'),
      meta: { public: true },
    },
    {
      path: '/ibadah/quran/surah/:nomor(\\d+)',
      name: 'quran-surah',
      component: () => import('@/views/QuranReaderView.vue'),
      meta: { public: true },
    },
    {
      path: '/ibadah/quran/juz/:juz(\\d+)',
      name: 'quran-juz',
      component: () => import('@/views/QuranReaderView.vue'),
      meta: { public: true },
    },
    {
      path: '/ibadah/dzikir',
      name: 'dzikir',
      component: () => import('@/views/DhikrView.vue'),
      meta: { public: true },
    },
    {
      path: '/ibadah/dzikir/doa',
      name: 'doa',
      component: () => import('@/views/DoaView.vue'),
      meta: { public: true },
    },
    {
      path: '/ibadah/dzikir/matsurat',
      name: 'matsurat',
      component: () => import('@/views/MatsuratView.vue'),
      meta: { public: true },
    },

    // --- Amalan peserta (Yaumiyah / Rekap / Target) -----------------------
    {
      path: '/ibadah/yaumiyah',
      name: 'yaumiyah',
      component: () => import('@/views/YaumiyahView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/ibadah/rekap',
      name: 'rekap',
      component: () => import('@/views/RekapView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/ibadah/target',
      name: 'target',
      component: () => import('@/views/TargetView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/ibadah/izin',
      name: 'izin',
      component: () => import('@/views/IzinView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/izinkan-scan',
      name: 'scan',
      component: () => import('@/views/ScanView.vue'),
      meta: { requiresAuth: true },
    },

    // --- Akun -------------------------------------------------------------
    {
      path: '/akun',
      name: 'akun',
      component: () => import('@/views/AkunView.vue'),
      meta: { requiresAuth: true },
    },
    {
      path: '/akun/pengaturan',
      name: 'akun-settings',
      component: () => import('@/views/AccountSettingsView.vue'),
      meta: { requiresAuth: true },
    },

    // --- Pembina (admin) --------------------------------------------------
    {
      path: '/admin/pengguna',
      name: 'admin-users',
      component: () => import('@/views/AdminUsersView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/sesi',
      name: 'admin-sessions',
      component: () => import('@/views/AdminSessionsView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/sesi/:id(\\d+)/kehadiran',
      name: 'admin-attendance',
      component: () => import('@/views/AdminAttendanceView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/laporan',
      name: 'admin-reports',
      component: () => import('@/views/AdminReportView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },
    {
      path: '/admin/peserta',
      name: 'admin-participants',
      component: () => import('@/views/AdminParticipantsView.vue'),
      meta: { requiresAuth: true, requiresAdmin: true },
    },

    // --- Super admin ------------------------------------------------------
    {
      path: '/admin/kelompok',
      name: 'admin-groups',
      component: () => import('@/views/AdminGroupsView.vue'),
      meta: { requiresAuth: true, requiresSuperAdmin: true },
    },
    {
      path: '/admin/pengaturan',
      name: 'admin-settings',
      component: () => import('@/views/AdminSettingsView.vue'),
      meta: { requiresAuth: true, requiresSuperAdmin: true },
    },

    {
      path: '/:pathMatch(.*)*',
      name: 'not-found',
      component: () => import('@/views/NotFoundView.vue'),
      meta: { public: true },
    },
  ],
})

router.beforeEach(async (to) => {
  const auth = useAuthStore()

  // Pulihkan sesi juga pada rute publik agar bookmark/terakhir dibaca siap
  // sebelum komponen dipasang (termasuk setelah hard reload). restore()
  // bersifat single-flight dan hanya berjalan sekali per siklus aplikasi.
  if (auth.user === null) {
    await auth.restore()
  }

  if (to.meta.requiresAuth && !auth.isAuthenticated) {
    return { name: 'login', query: { next: to.fullPath } }
  }

  if (auth.isAuthenticated && auth.needsPasswordChange && to.name !== 'change-password') {
    return { name: 'change-password' }
  }

  if (to.meta.requiresAdmin && !auth.isAdmin) {
    return { name: 'home' }
  }

  if (to.meta.requiresSuperAdmin && !auth.isSuperAdmin) {
    return { name: 'home' }
  }

  if (to.name === 'login' && auth.isAuthenticated) {
    return { name: 'home' }
  }

  return true
})

export default router
