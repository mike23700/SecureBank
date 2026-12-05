<script setup lang="ts">
defineProps<{ loading?: boolean; label: string; loadingLabel?: string }>()
</script>

<template>
  <button class="submit" type="submit" :disabled="loading" :aria-busy="loading">
    <span class="submit__label">{{ loading ? (loadingLabel ?? label) : label }}</span>
    <svg v-if="!loading" class="submit__arrow" viewBox="0 0 24 24" aria-hidden="true" focusable="false">
      <path d="M5 12h13M13 6l6 6-6 6" fill="none" stroke="currentColor" stroke-width="1.8" />
    </svg>
    <span v-else class="submit__spinner" aria-hidden="true" />
  </button>
</template>

<style scoped>
.submit {
  display: flex;
  align-items: center;
  justify-content: space-between;
  width: 100%;
  min-height: 52px;
  min-width: 44px;
  padding: 0 var(--space-5);
  font: inherit;
  font-weight: 600;
  color: var(--color-on-primary);
  background: var(--color-primary);
  border: 0;
  border-radius: var(--radius-sm);
  cursor: pointer;
  transition: background-color var(--duration-fast) var(--ease-out);
}

.submit:hover:not(:disabled) {
  background: var(--color-primary-hover);
}

/* La flèche avance au survol : l'action « part » vers la suite */
.submit__arrow {
  width: 20px;
  height: 20px;
  transition: transform var(--duration-base) var(--ease-out);
}

.submit:hover:not(:disabled) .submit__arrow {
  transform: translateX(4px);
}

.submit:active:not(:disabled) {
  background: var(--amber-600);
}

.submit:disabled {
  cursor: progress;
  opacity: 0.8;
}

.submit__spinner {
  width: 18px;
  height: 18px;
  border: 2px solid currentColor;
  border-right-color: transparent;
  border-radius: 50%;
  animation: spin 700ms linear infinite;
}

@keyframes spin {
  to {
    transform: rotate(360deg);
  }
}
</style>
