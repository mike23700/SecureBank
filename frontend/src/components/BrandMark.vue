<template>
  <span class="brand">
    <!-- Monogramme : deux colonnes de registre (débit / crédit) reliées -->
    <svg class="brand__mark" viewBox="0 0 32 32" aria-hidden="true" focusable="false">
      <rect x="1" y="1" width="30" height="30" rx="3" fill="none" stroke="currentColor" stroke-width="1.5" />
      <path d="M10 8v16M22 8v16" stroke="currentColor" stroke-width="1.5" />
      <path d="M10 13h12M10 19h12" stroke="var(--color-primary)" stroke-width="2" />
    </svg>
    <span class="brand__name" translate="no">SecureBank</span>
  </span>
</template>

<style scoped>
.brand {
  display: inline-flex;
  align-items: center;
  gap: var(--space-3);
  color: var(--color-text);
}

.brand__mark {
  width: 28px;
  height: 28px;
}

.brand__name {
  font-family: var(--font-mono);
  font-size: var(--text-sm);
  font-weight: 500;
  letter-spacing: var(--tracking-label);
  text-transform: uppercase;
}
</style>
