<script setup lang="ts">
import { computed } from 'vue'
import { RouterLink, useRoute } from 'vue-router'

/**
 * Navigasi bawah 5 butir sesuai Figma: Beranda, Qur'an, Dzikir (tombol
 * tengah), Amalan, Akun.
 *
 * Dzikir adalah tombol bulat 52px di tengah (`#1b5741`) dengan cincin;
 * butir lain memakai pil aktif `#e7f3ed`. Tersembunyi saat pindah ke layar
 * admin (lebar penuh).
 */
const route = useRoute()

interface Item {
  name: string
  to: string
  label: string
  icon: string
  match: (path: string) => boolean
}

function isActive(key: string): boolean {
  const path = route.path
  if (key === 'home') return path === '/'
  if (key === 'quran') return path.startsWith('/ibadah/quran')
  if (key === 'dzikir') return path.startsWith('/ibadah/dzikir')
  if (key === 'amalan') return path === '/ibadah/yaumiyah' || path === '/ibadah/rekap' || path === '/ibadah/target'
  if (key === 'akun') return path === '/akun' || path.startsWith('/privasi') || path.startsWith('/akun/')
  return false
}

const items = computed<Item[]>(() => [
  { name: 'home', to: '/', label: 'Beranda', icon: '⌂', match: (p) => p === '/' },
  { name: 'quran', to: '/ibadah/quran', label: "Qur'an", icon: '◫', match: (p) => p.startsWith('/ibadah/quran') },
  { name: 'dzikir', to: '/ibadah/dzikir', label: 'Dzikir', icon: '✶', match: (p) => p.startsWith('/ibadah/dzikir') },
  {
    name: 'amalan',
    to: '/ibadah/yaumiyah',
    label: 'Amalan',
    icon: '☑',
    match: (p) => p === '/ibadah/yaumiyah' || p === '/ibadah/rekap' || p === '/ibadah/target',
  },
  { name: 'akun', to: '/akun', label: 'Akun', icon: '☺', match: (p) => p === '/akun' || p.startsWith('/akun/') || p.startsWith('/privasi') },
])
</script>

<template>
  <nav class="bottom-nav" aria-label="Navigasi utama">
    <ul class="bottom-nav__list">
      <li v-for="item in items" :key="item.name">
        <template v-if="item.name === 'dzikir'">
          <RouterLink
            :to="item.to"
            class="bottom-nav__fab"
            :class="{ 'bottom-nav__fab--active': isActive('dzikir') }"
            :aria-current="isActive('dzikir') ? 'page' : undefined"
          >
            <span class="bottom-nav__fab-icon" aria-hidden="true">{{ item.icon }}</span>
            <span class="bottom-nav__label">{{ item.label }}</span>
          </RouterLink>
        </template>
        <template v-else>
          <RouterLink
            :to="item.to"
            class="bottom-nav__link"
            :class="{ 'bottom-nav__link--active': isActive(item.name) }"
            :aria-current="isActive(item.name) ? 'page' : undefined"
          >
            <span class="bottom-nav__icon" aria-hidden="true">{{ item.icon }}</span>
            <span class="bottom-nav__label">{{ item.label }}</span>
          </RouterLink>
        </template>
      </li>
    </ul>
  </nav>
</template>

<style scoped>
.bottom-nav {
  position: fixed;
  left: 0;
  right: 0;
  bottom: 0;
  z-index: 40;
  border-top: 1px solid var(--divider-strong);
  background: var(--surface-card);
  padding-bottom: var(--safe-bottom);
}

.bottom-nav__list {
  display: flex;
  align-items: stretch;
  justify-content: space-around;
  max-width: var(--shell-max-width);
  margin: 0 auto;
  padding: 0.375rem 0.5rem 0.5rem;
  list-style: none;
}

.bottom-nav__list > li {
  flex: 1 1 0;
  display: flex;
  justify-content: center;
}

.bottom-nav__link,
.bottom-nav__fab {
  display: flex;
  flex-direction: column;
  align-items: center;
  justify-content: center;
  gap: 0.125rem;
  min-width: 56px;
  min-height: 56px;
  padding: 0.25rem 0.375rem;
  border-radius: 16px;
  color: var(--text-secondary);
  font-size: var(--font-size-tiny);
  font-weight: 600;
}

.bottom-nav__icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 46px;
  height: 30px;
  border-radius: 15px;
  font-size: 17px;
  line-height: 1;
  color: var(--text-secondary);
}

.bottom-nav__link--active .bottom-nav__icon {
  background: var(--accent-soft);
  color: var(--accent-on-dark);
}

.bottom-nav__link--active .bottom-nav__label {
  color: var(--accent-on-dark);
}

.bottom-nav__fab {
  position: relative;
  top: -14px;
}

.bottom-nav__fab-icon {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  width: 52px;
  height: 52px;
  border-radius: 50%;
  background: var(--accent-primary);
  /* Tombol bulat selalu hijau (tema terang #1b5741, tema gelap --accent-primary
     #3fa37f), jadi ikon di atasnya tetap putih, bukan --text-inverse. */
  color: var(--text-on-accent);
  font-size: 22px;
  line-height: 1;
  box-shadow: 0 0 0 6px var(--surface-card), 0 4px 14px rgba(27, 87, 65, 0.25);
}

.bottom-nav__fab--active .bottom-nav__fab-icon {
  background: var(--accent-primary-strong);
  /* Latar --accent-primary-strong gelap di kedua tema, ikon tetap putih. */
  color: #ffffff;
}

.bottom-nav__label {
  font-size: var(--font-size-tiny);
  font-weight: 600;
}
</style>
