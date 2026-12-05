<script setup lang="ts">
import { computed, ref, useId } from 'vue'

const props = withDefaults(
  defineProps<{
    label: string
    type?: 'text' | 'email' | 'password'
    name?: string
    autocomplete?: string
    error?: string
    hint?: string
    required?: boolean
    maxlength?: number
  }>(),
  { type: 'text', required: false },
)

const model = defineModel<string>({ required: true })
const id = useId()
const reveal = ref(false)

const inputType = computed(() => (props.type === 'password' && reveal.value ? 'text' : props.type))
const describedBy = computed(() => (props.error ? `${id}-error` : props.hint ? `${id}-hint` : undefined))
</script>

<template>
  <div class="field" :class="{ 'field--error': error }">
    <label class="field__label" :for="id">{{ label }}</label>
    <div class="field__control">
      <input
        :id="id"
        v-model="model"
        class="field__input"
        :type="inputType"
        :name="name"
        :autocomplete="autocomplete"
        :spellcheck="type === 'text' ? undefined : false"
        :autocapitalize="type === 'text' ? undefined : 'none'"
        :required="required"
        :maxlength="maxlength"
        :aria-invalid="error ? 'true' : undefined"
        :aria-describedby="describedBy"
      />
      <button
        v-if="type === 'password'"
        type="button"
        class="field__toggle"
        :aria-pressed="reveal"
        aria-label="Afficher le mot de passe"
        @click="reveal = !reveal"
      >
        <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
          <path d="M2 12s3.5-7 10-7 10 7 10 7-3.5 7-10 7S2 12 2 12Z" fill="none" stroke="currentColor" stroke-width="1.6" />
          <circle cx="12" cy="12" r="3" fill="none" stroke="currentColor" stroke-width="1.6" />
          <path v-if="reveal" d="M4 4l16 16" stroke="currentColor" stroke-width="1.6" />
        </svg>
      </button>
    </div>
    <p v-if="hint && !error" :id="`${id}-hint`" class="field__hint">{{ hint }}</p>
    <p v-if="error" :id="`${id}-error`" class="field__error" role="alert">
      <svg viewBox="0 0 20 20" aria-hidden="true" focusable="false">
        <circle cx="10" cy="10" r="8.25" fill="none" stroke="currentColor" stroke-width="1.5" />
        <path d="M10 5.5v5.5M10 13.4v1.1" stroke="currentColor" stroke-width="1.8" />
      </svg>
      <span>{{ error }}</span>
    </p>
  </div>
</template>

<style scoped>
.field {
  display: grid;
  gap: var(--space-2);
}

.field__label {
  font-size: var(--text-sm);
  font-weight: 500;
  color: var(--color-text);
}

.field__control {
  position: relative;
}

.field__input {
  width: 100%;
  min-height: 48px;
  padding: var(--space-3) var(--space-4);
  font: inherit;
  color: var(--color-text);
  background: var(--color-surface);
  border: 1px solid var(--color-control-border);
  border-radius: var(--radius-sm);
  transition:
    border-color var(--duration-fast) var(--ease-out),
    box-shadow var(--duration-fast) var(--ease-out);
}

.field__input:hover {
  border-color: var(--color-text-muted);
}

/* Anneau de focus (outline global) + soulignement ambre « encré », comme une ligne de registre */
.field__input:focus-visible {
  outline-offset: 1px;
  border-color: var(--color-primary);
  box-shadow: inset 0 -2px 0 var(--color-primary);
}

.field__input[type='password'],
.field__control:has(.field__toggle) .field__input {
  padding-right: 3.25rem;
}

.field__toggle {
  position: absolute;
  top: 50%;
  right: var(--space-1);
  transform: translateY(-50%);
  display: grid;
  place-items: center;
  width: 44px;
  height: 44px;
  color: var(--color-text-muted);
  background: none;
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
}

.field__toggle:hover {
  color: var(--color-text);
}

.field__toggle:focus-visible {
  outline-offset: -2px;
}

.field__toggle svg {
  width: 20px;
  height: 20px;
}

.field__hint {
  font-size: var(--text-sm);
  color: var(--color-text-subtle);
}

.field__error {
  display: flex;
  gap: var(--space-2);
  align-items: flex-start;
  font-size: var(--text-sm);
  color: var(--color-danger);
}

.field__error svg {
  flex: none;
  width: 16px;
  height: 16px;
  margin-top: 3px;
}

.field--error .field__input {
  border-color: var(--color-danger);
  box-shadow: inset 3px 0 0 var(--color-danger);
}
</style>
