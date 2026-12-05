<template>
  <p class="alert" role="alert">
    <svg class="alert__icon" viewBox="0 0 20 20" aria-hidden="true" focusable="false">
      <circle cx="10" cy="10" r="8.25" fill="none" stroke="currentColor" stroke-width="1.5" />
      <path d="M10 5.5v5.5M10 13.4v1.1" stroke="currentColor" stroke-width="1.8" />
    </svg>
    <span><slot /></span>
  </p>
</template>

<style scoped>
.alert {
  display: flex;
  gap: var(--space-3);
  align-items: flex-start;
  padding: var(--space-3) var(--space-4);
  font-size: var(--text-sm);
  color: var(--color-text);
  background: var(--color-danger-bg);
  border-left: 3px solid var(--color-danger);
}

.alert__icon {
  flex: none;
  width: 20px;
  height: 20px;
  margin-top: 1px;
  color: var(--color-danger);
}
</style>
