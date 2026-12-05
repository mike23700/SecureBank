import { defineStore } from 'pinia'
import { computed, ref } from 'vue'
import { api, ApiError, ensureCsrfCookie } from '@/api/client'

export interface User {
  id: string
  name: string
  email: string
  created_at: string | null
  role?: 'user' | 'admin'
}

export const useAuthStore = defineStore('auth', () => {
  const user = ref<User | null>(null)
  const checked = ref(false)

  const isAuthenticated = computed(() => user.value !== null)

  /** Récupère l'utilisateur courant (une seule fois par chargement, sauf force). */
  async function fetchMe(force = false): Promise<User | null> {
    if (checked.value && !force) return user.value
    try {
      const data = await api<{ user: User }>('/me')
      user.value = data.user
    } catch (e) {
      if (!(e instanceof ApiError) || e.status !== 401) throw e
      user.value = null
    } finally {
      checked.value = true
    }
    return user.value
  }

  async function login(email: string, password: string): Promise<void> {
    const data = await api<{ user: User }>('/auth/login', {
      method: 'POST',
      json: { email: email.trim().toLowerCase(), password },
    })
    user.value = data.user
    checked.value = true
    // La session est régénérée côté serveur : on renouvelle le jeton CSRF.
    await ensureCsrfCookie(true)
  }

  async function register(name: string, email: string, password: string): Promise<void> {
    const data = await api<{ user: User }>('/auth/register', {
      method: 'POST',
      json: { name: name.trim(), email: email.trim().toLowerCase(), password },
    })
    user.value = data.user
    checked.value = true
    await ensureCsrfCookie(true)
  }

  async function logout(): Promise<void> {
    try {
      await api<void>('/auth/logout', { method: 'POST' })
    } finally {
      user.value = null
      await ensureCsrfCookie(true).catch(() => undefined)
    }
  }

  return { user, checked, isAuthenticated, fetchMe, login, register, logout }
})
