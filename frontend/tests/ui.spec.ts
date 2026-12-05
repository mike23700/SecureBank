import { describe, it, expect, vi, afterEach } from 'vitest'
import { mount } from '@vue/test-utils'
import TextField from '../src/components/TextField.vue'
import FormAlert from '../src/components/FormAlert.vue'
import { focusFirstInvalid } from '../src/utils/focus'
import { api, ApiError } from '../src/api/client'

describe('TextField', () => {
  it('relie label, erreur et champ (accessibilité)', () => {
    const w = mount(TextField, { props: { label: 'Adresse e-mail', modelValue: '', type: 'email', error: 'Adresse invalide.' } })
    const input = w.get('input')
    const label = w.get('label')
    expect(label.attributes('for')).toBe(input.attributes('id'))
    expect(input.attributes('aria-invalid')).toBe('true')
    const err = w.get('[role="alert"]')
    expect(input.attributes('aria-describedby')).toBe(err.attributes('id'))
    expect(input.attributes('spellcheck')).toBe('false')
  })

  it('bascule la visibilité du mot de passe avec aria-pressed', async () => {
    const w = mount(TextField, { props: { label: 'Mot de passe', modelValue: 'x', type: 'password' } })
    const btn = w.get('button')
    expect(w.get('input').attributes('type')).toBe('password')
    expect(btn.attributes('aria-pressed')).toBe('false')
    await btn.trigger('click')
    expect(w.get('input').attributes('type')).toBe('text')
    expect(btn.attributes('aria-pressed')).toBe('true')
  })
})

describe('FormAlert', () => {
  it('est annoncé (role=alert) et masque son icône', () => {
    const w = mount(FormAlert, { slots: { default: 'Échec' } })
    expect(w.attributes('role')).toBe('alert')
    expect(w.get('svg').attributes('aria-hidden')).toBe('true')
    expect(w.text()).toBe('Échec')
  })
})

describe('focusFirstInvalid', () => {
  it('focalise le premier champ invalide', async () => {
    document.body.innerHTML = '<input id="a"><input id="b" aria-invalid="true"><input id="c" aria-invalid="true">'
    expect(await focusFirstInvalid()).toBe(true)
    expect(document.activeElement?.id).toBe('b')
  })
  it('retourne false sans champ invalide', async () => {
    document.body.innerHTML = '<input id="a">'
    expect(await focusFirstInvalid()).toBe(false)
  })
})

describe('api : erreur 429', () => {
  afterEach(() => vi.unstubAllGlobals())
  it('affiche le message français, pas « Too Many Attempts. »', async () => {
    vi.stubGlobal('fetch', vi.fn(async () => new Response(JSON.stringify({ message: 'Too Many Attempts.' }), { status: 429 })))
    await expect(api('/x')).rejects.toSatisfy((e: unknown) => e instanceof ApiError && e.message.startsWith('Trop de tentatives'))
  })
})
