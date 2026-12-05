import { describe, it, expect, beforeEach, vi, afterEach } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useAuthStore } from '../src/stores/auth'

type Call = { url: string; init: RequestInit }

function mockFetch(responses: Record<string, { status: number; body?: unknown }>) {
  const calls: Call[] = []
  vi.stubGlobal(
    'fetch',
    vi.fn(async (url: string, init: RequestInit = {}) => {
      calls.push({ url, init })
      if (url === '/sanctum/csrf-cookie') {
        document.cookie = 'XSRF-TOKEN=tok%3D123; path=/'
        return new Response(null, { status: 204 })
      }
      const r = responses[url] ?? { status: 500 }
      return new Response(r.body === undefined ? null : JSON.stringify(r.body), { status: r.status })
    }),
  )
  return calls
}

describe('auth store', () => {
  beforeEach(() => {
    setActivePinia(createPinia())
    document.cookie = 'XSRF-TOKEN=; expires=Thu, 01 Jan 1970 00:00:00 GMT; path=/'
  })
  afterEach(() => vi.unstubAllGlobals())

  it('login : récupère le cookie CSRF, envoie X-XSRF-TOKEN décodé et un e-mail normalisé', async () => {
    const user = { id: 'u1', name: 'Ada Lovelace', email: 'ada@example.com', created_at: null }
    const calls = mockFetch({ '/api/v1/auth/login': { status: 200, body: { user } } })

    await useAuthStore().login('  Ada@Example.COM ', 'secret')

    const login = calls.find((c) => c.url === '/api/v1/auth/login')!
    expect(calls[0].url).toBe('/sanctum/csrf-cookie')
    expect(new Headers(login.init.headers).get('X-XSRF-TOKEN')).toBe('tok=123')
    expect(login.init.credentials).toBe('same-origin')
    expect(JSON.parse(login.init.body as string)).toEqual({ email: 'ada@example.com', password: 'secret' })
    expect(useAuthStore().user).toEqual(user)
  })

  it('fetchMe : un 401 signifie « non connecté », sans erreur', async () => {
    mockFetch({ '/api/v1/me': { status: 401, body: { message: 'Unauthenticated.' } } })
    const store = useAuthStore()
    await expect(store.fetchMe()).resolves.toBeNull()
    expect(store.isAuthenticated).toBe(false)
    expect(store.checked).toBe(true)
  })

  it('login refusé : remonte le message générique du serveur', async () => {
    mockFetch({ '/api/v1/auth/login': { status: 422, body: { message: 'Identifiants invalides.', errors: {} } } })
    await expect(useAuthStore().login('a@b.c', 'x')).rejects.toMatchObject({ status: 422, message: 'Identifiants invalides.' })
    expect(useAuthStore().user).toBeNull()
  })

  it('logout : vide l’utilisateur même si le serveur échoue', async () => {
    mockFetch({ '/api/v1/auth/logout': { status: 500 } })
    const store = useAuthStore()
    store.user = { id: 'u1', name: 'A', email: 'a@b.c', created_at: null }
    await expect(store.logout()).rejects.toBeTruthy()
    expect(store.user).toBeNull()
  })
})
