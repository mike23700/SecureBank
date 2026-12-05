import { describe, it, expect } from 'vitest'
import { safeRedirect } from '../src/router/safeRedirect'

describe('safeRedirect (anti open-redirect)', () => {
  it('garde un chemin interne', () => {
    expect(safeRedirect('/historique?page=2')).toBe('/historique?page=2')
  })
  it.each(['https://evil.example', '//evil.example', '/\\evil.example', 'javascript:alert(1)', '', 42, undefined])(
    'refuse %s',
    (value) => {
      expect(safeRedirect(value)).toBe('/')
    },
  )
})
