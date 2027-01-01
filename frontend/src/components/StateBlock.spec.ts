import { describe, expect, it } from 'vitest'
import { mount } from '@vue/test-utils'
import StateBlock from './StateBlock.vue'

/**
 * S1 States (Figma) - enam kondisi tampilan yang dipakai semua layar.
 * Kontrak penting: `data-testid="state"` + `data-state` untuk pengujian
 * integrasi, `role` sesuai jenis (alert untuk galat), dan satu tombol aksi
 * yang memancarkan `action`.
 */
describe('StateBlock', () => {
  it('renders the loading skeleton without the state test id', () => {
    const wrapper = mount(StateBlock, {
      props: { state: 'loading', title: 'Memuat peserta', skeletonRows: 4 },
    })

    expect(wrapper.attributes('role')).toBe('status')
    expect(wrapper.attributes('aria-busy')).toBe('true')
    expect(wrapper.findAll('.state__skeleton-row')).toHaveLength(4)
    expect(wrapper.find('[data-testid="state"]').exists()).toBe(false)
    expect(wrapper.text()).toContain('Memuat peserta')
  })

  it('uses the default title and message per state', () => {
    const wrapper = mount(StateBlock, { props: { state: 'empty' } })

    expect(wrapper.attributes('data-state')).toBe('empty')
    expect(wrapper.text()).toContain('Kosong')
    expect(wrapper.text()).toContain('Belum ada data tersimpan.')
  })

  it('marks errors as alerts and does not expose an alert role for empty states', () => {
    const error = mount(StateBlock, { props: { state: 'error' } })
    const empty = mount(StateBlock, { props: { state: 'empty' } })

    expect(error.attributes('role')).toBe('alert')
    expect(error.classes()).toContain('state--error')
    expect(empty.attributes('role')).toBe('status')
    expect(empty.classes()).toContain('state--empty')
  })

  it('shows the default hint chips for locked/offline/success', () => {
    expect(mount(StateBlock, { props: { state: 'locked' } }).text()).toContain('H+1 terlewat')
    expect(mount(StateBlock, { props: { state: 'offline' } }).text()).toContain('Mode tersimpan')
    expect(mount(StateBlock, { props: { state: 'success' } }).text()).toContain('Tersimpan')
  })

  it('lets a caller override or suppress the hint instead of using a slot', () => {
    const custom = mount(StateBlock, { props: { state: 'offline', hint: 'Mode tersimpan · 2 menit lalu' } })
    expect(custom.text()).toContain('Mode tersimpan · 2 menit lalu')

    const hidden = mount(StateBlock, { props: { state: 'locked', hint: '' } })
    expect(hidden.find('.state__hint').exists()).toBe(false)
  })

  it('shows a Coba lagi button for errors and emits action on click', async () => {
    const wrapper = mount(StateBlock, { props: { state: 'error' } })
    const button = wrapper.find('button')

    expect(button.text()).toBe('Coba lagi')
    await button.trigger('click')
    expect(wrapper.emitted('action')).toHaveLength(1)
  })

  it('keeps a custom action label but never renders an action on success', () => {
    const custom = mount(StateBlock, {
      props: { state: 'empty', actionLabel: 'Isi sekarang' },
    })
    expect(custom.find('button').text()).toBe('Isi sekarang')

    const success = mount(StateBlock, { props: { state: 'success', actionLabel: 'Ulangi' } })
    expect(success.find('button').exists()).toBe(false)
  })

  it('renders the title as a heading when the screen has no other h1', () => {
    const plain = mount(StateBlock, { props: { state: 'empty' } })
    expect(plain.find('h1').exists()).toBe(false)
    expect(plain.find('p.state__title').exists()).toBe(true)

    const asHeading = mount(StateBlock, { props: { state: 'empty', titleTag: 'h1' } })
    expect(asHeading.find('h1').text()).toBe('Kosong')
  })
})
