/**
 * Client HTTP pour l'API SecureBank (Sanctum en mode SPA).
 * - Cookie de session HttpOnly : aucun token stocké côté navigateur.
 * - CSRF : on récupère /sanctum/csrf-cookie, puis on renvoie XSRF-TOKEN dans X-XSRF-TOKEN.
 * - Même origine (nginx sert le front et proxifie /api) : credentials 'same-origin'.
 */

export interface ValidationErrors {
  [field: string]: string[]
}

export class ApiError extends Error {
  constructor(
    public readonly status: number,
    message: string,
    public readonly errors: ValidationErrors = {},
  ) {
    super(message)
    this.name = 'ApiError'
  }
}

const UNSAFE = new Set(['POST', 'PUT', 'PATCH', 'DELETE'])

function readCookie(name: string): string | null {
  const match = document.cookie.split('; ').find((c) => c.startsWith(`${name}=`))
  return match ? decodeURIComponent(match.slice(name.length + 1)) : null
}

let csrfReady: Promise<void> | null = null

export function ensureCsrfCookie(force = false): Promise<void> {
  if (force || !csrfReady || !readCookie('XSRF-TOKEN')) {
    csrfReady = fetch('/sanctum/csrf-cookie', { credentials: 'same-origin' }).then((r) => {
      if (!r.ok) throw new ApiError(r.status, 'Impossible d’initialiser la session sécurisée.')
    })
  }
  return csrfReady
}

const GENERIC: Record<number, string> = {
  401: 'Votre session a expiré. Reconnectez-vous.',
  419: 'Votre session a expiré. Rechargez la page.',
  429: 'Trop de tentatives. Patientez une minute avant de réessayer.',
  500: 'Une erreur est survenue. Réessayez dans un instant.',
}

export async function api<T>(path: string, init: RequestInit & { json?: unknown } = {}): Promise<T> {
  const method = (init.method ?? 'GET').toUpperCase()
  if (UNSAFE.has(method)) await ensureCsrfCookie()

  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.json !== undefined) headers.set('Content-Type', 'application/json')
  const xsrf = readCookie('XSRF-TOKEN')
  if (xsrf && UNSAFE.has(method)) headers.set('X-XSRF-TOKEN', xsrf)

  const response = await fetch(`/api/v1${path}`, {
    ...init,
    method,
    headers,
    credentials: 'same-origin',
    body: init.json !== undefined ? JSON.stringify(init.json) : init.body,
  })

  if (response.status === 204) return undefined as T

  const data = await response.json().catch(() => ({}))
  if (!response.ok) {
    // 429 : le message natif du framework est en anglais (« Too Many Attempts. ») : on impose le français.
    const message =
      (response.status !== 429 && typeof data.message === 'string' && data.message) ||
      GENERIC[response.status] ||
      GENERIC[500]
    throw new ApiError(response.status, message, data.errors ?? {})
  }
  return data as T
}
