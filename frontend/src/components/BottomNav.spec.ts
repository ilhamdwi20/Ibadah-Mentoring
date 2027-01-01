import { describe, expect, it } from 'vitest'
import { createMemoryHistory, createRouter } from 'vue-router'
import { mount } from '@vue/test-utils'
import BottomNav from './BottomNav.vue'

/**
 * Navigasi bawah 5 butir (Figma): Beranda, Qur'an, Dzikir (tombol tengah),
 * Amalan, Akun. Butir aktif ditandai `aria-current="page"`.
 */
async function mountAt(path: string) {
  const router = createRouter({
    history: createMemoryHistory(),
    routes: [
      { path: '/', component: { template: '<div />' } },
      { path: '/ibadah/quran', component: { template: '<div />' } },
      { path: '/ibadah/quran/surah/:id', component: { template: '<div />' } },
      { path: '/ibadah/dzikir', component: { template: '<div />' } },
      { path: '/ibadah/yaumiyah', component: { template: '<div />' } },
      { path: '/ibadah/rekap', component: { template: '<div />' } },
      { path: '/ibadah/target', component: { template: '<div />' } },
      { path: '/akun', component: { template: '<div />' } },
      { path: '/akun/pengaturan', component: { template: '<div />' } },
      { path: '/privasi', component: { template: '<div />' } },
    ],
  })

  await router.push(path)
  await router.isReady()

  return mount(BottomNav, { global: { plugins: [router] } })
}

function labels(wrapper: Awaited<ReturnType<typeof mountAt>>): string[] {
  return wrapper.findAll('.bottom-nav__label').map((node) => node.text())
}

describe('BottomNav', () => {
  it('renders the five Figma destinations in order', async () => {
    const wrapper = await mountAt('/')

    expect(wrapper.attributes('aria-label')).toBe('Navigasi utama')
    expect(labels(wrapper)).toEqual(['Beranda', "Qur'an", 'Dzikir', 'Amalan', 'Akun'])
  })

  it('gives Dzikir the centre FAB treatment', async () => {
    const wrapper = await mountAt('/')

    expect(wrapper.findAll('.bottom-nav__fab')).toHaveLength(1)
    expect(wrapper.find('.bottom-nav__fab').text()).toContain('Dzikir')
    expect(wrapper.findAll('.bottom-nav__link')).toHaveLength(4)
  })

  it('marks Beranda active only on the root path', async () => {
    const home = await mountAt('/')
    expect(home.find('[aria-current="page"]').text()).toContain('Beranda')

    const quran = await mountAt('/ibadah/quran')
    expect(quran.find('[aria-current="page"]').text()).toContain("Qur'an")
  })

  it('keeps the Qur\u2019an tab active on nested surah routes', async () => {
    const wrapper = await mountAt('/ibadah/quran/surah/1')

    expect(wrapper.find('[aria-current="page"]').text()).toContain("Qur'an")
  })

  it('groups Yaumiyah, Rekap, and Target under Amalan', async () => {
    for (const path of ['/ibadah/yaumiyah', '/ibadah/rekap', '/ibadah/target']) {
      const wrapper = await mountAt(path)
      expect(wrapper.find('[aria-current="page"]').text(), path).toContain('Amalan')
    }
  })

  it('groups Akun and its subpages under Akun', async () => {
    for (const path of ['/akun', '/akun/pengaturan', '/privasi']) {
      const wrapper = await mountAt(path)
      expect(wrapper.find('[aria-current="page"]').text(), path).toContain('Akun')
    }
  })

  it('links each destination to its route', async () => {
    const wrapper = await mountAt('/')
    const hrefs = wrapper.findAll('a').map((node) => node.attributes('href'))

    expect(hrefs).toEqual([
      '/',
      '/ibadah/quran',
      '/ibadah/dzikir',
      '/ibadah/yaumiyah',
      '/akun',
    ])
  })
})
