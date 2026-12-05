/**
 * N'accepte qu'un chemin interne ("/x"), jamais une URL externe ni "//hote" (open redirect).
 */
export function safeRedirect(value: unknown, fallback = '/'): string {
  if (typeof value !== 'string') return fallback
  if (!value.startsWith('/') || value.startsWith('//') || value.startsWith('/\\')) return fallback
  return value
}
