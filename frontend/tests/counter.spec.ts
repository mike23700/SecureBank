import { describe, it, expect, beforeEach } from 'vitest'
import { setActivePinia, createPinia } from 'pinia'
import { useCounterStore } from '../src/stores/counter'

describe('counter store', () => {
  beforeEach(() => setActivePinia(createPinia()))

  it('incrémente le compteur', () => {
    const store = useCounterStore()
    store.increment()
    expect(store.count).toBe(1)
  })
})
