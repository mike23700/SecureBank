<script setup lang="ts">
import BrandMark from './BrandMark.vue'

/* Lignes décoratives du « relevé » : fictives, purement visuelles (aria-hidden). */
const ledger = [
  { date: '05.12', label: 'Dépôt fictif', amount: '+ 1 000,00', cur: 'EUR', dir: 'credit' },
  { date: '05.12', label: 'Change EUR → XAF', amount: '− 150,00', cur: 'EUR', dir: 'debit' },
  { date: '05.12', label: 'Crédit change', amount: '+ 98 393', cur: 'XAF', dir: 'credit' },
  { date: '04.12', label: 'Virement à a***@exemple.fr', amount: '− 42,50', cur: 'USD', dir: 'debit' },
  { date: '03.12', label: 'Dépôt fictif', amount: '+ 250,00', cur: 'USD', dir: 'credit' },
  { date: '02.12', label: 'Virement de m***@exemple.fr', amount: '+ 12,00', cur: 'EUR', dir: 'credit' },
] as const

defineProps<{ eyebrow: string; title: string }>()
</script>

<template>
  <div class="auth">
    <aside class="statement" aria-hidden="true">
      <div class="ledger-grid" />
      <BrandMark class="statement__brand" />

      <p class="statement__quote">
        Chaque centime a<br />
        <em>une contrepartie.</em>
      </p>

      <div class="statement__sheet">
        <div class="sheet__head">
          <span class="label">Relevé n° 0001</span>
          <span class="label">Double entrée</span>
        </div>
        <ol class="sheet__rows">
          <li v-for="(row, i) in ledger" :key="i" :class="['row', `row--${row.dir}`]" :style="{ '--i': i }">
            <span class="row__date">{{ row.date }}</span>
            <span class="row__label">{{ row.label }}</span>
            <span class="row__amount amount">{{ row.amount }}</span>
            <span class="row__cur">{{ row.cur }}</span>
          </li>
        </ol>
        <div class="sheet__foot">
          <span class="label">Σ débits = Σ crédits</span>
          <span class="sheet__check">
            <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false"><path d="M3 8.5l3 3 7-7" fill="none" stroke="currentColor" stroke-width="1.8" /></svg>
            équilibré
          </span>
        </div>
      </div>

      <p class="statement__note label">Plateforme d’entraînement · argent fictif · aucune donnée réelle</p>
    </aside>

    <main id="contenu" class="panel" tabindex="-1">
      <div class="panel__inner">
        <BrandMark class="panel__brand" />
        <p class="label panel__eyebrow">{{ eyebrow }}</p>
        <h1 class="panel__title">{{ title }}</h1>
        <slot />
        <p class="panel__tagline" aria-hidden="true">Chaque centime a <em>une contrepartie.</em></p>
        <p class="label panel__note">Plateforme d’entraînement · argent fictif</p>
      </div>
    </main>
  </div>
</template>

<style scoped>
.auth {
  display: grid;
  grid-template-columns: minmax(0, 1.25fr) minmax(0, 1fr);
  min-height: calc(100vh - var(--banner-h));
  min-height: calc(100dvh - var(--banner-h));
}

/* ---------- Panneau « relevé » (gauche) ---------- */
.statement {
  position: relative;
  overflow: hidden;
  display: flex;
  flex-direction: column;
  gap: var(--space-6);
  padding: var(--space-6) clamp(var(--space-5), 4.5vw, var(--space-8));
  background:
    radial-gradient(120% 80% at 0% 100%, var(--color-amber-glow), transparent 55%),
    var(--ink-950);
  border-right: var(--border-hairline);
}

.statement > *:not(.ledger-grid) {
  position: relative;
}

.statement__quote {
  font-family: var(--font-display);
  font-size: var(--text-display);
  line-height: 1.02;
  letter-spacing: -0.01em;
}

.statement__quote em {
  color: var(--color-primary);
}

.statement__sheet {
  margin-top: auto;
  max-width: 34rem;
  border: var(--border-hairline);
  border-top: 3px solid var(--color-primary);
  background: var(--color-scrim);
}

.sheet__head,
.sheet__foot {
  display: flex;
  justify-content: space-between;
  padding: var(--space-3) var(--space-4);
}

.sheet__head {
  border-bottom: 1px dashed var(--color-border);
}

.sheet__foot {
  border-top: 1px dashed var(--color-border);
}

.sheet__check {
  font-family: var(--font-mono);
  font-size: var(--text-xs);
  color: var(--color-success);
  display: inline-flex;
  align-items: center;
  gap: var(--space-2);
}

.sheet__check svg {
  width: 14px;
  height: 14px;
}

.sheet__rows {
  list-style: none;
  margin: 0;
  padding: var(--space-2) 0;
}

.row {
  display: grid;
  grid-template-columns: 3.5rem 1fr auto 2.75rem;
  gap: var(--space-3);
  padding: var(--space-2) var(--space-4);
  font-size: var(--text-sm);
  color: var(--color-text-muted);
  animation: row-in var(--duration-base) var(--ease-out) both;
  animation-delay: calc(var(--i) * 60ms + 150ms);
}

.row__date,
.row__cur {
  font-family: var(--font-mono);
  font-size: var(--text-xs);
  color: var(--color-text-subtle);
  align-self: center;
}

.row__label {
  white-space: nowrap;
  overflow: hidden;
  text-overflow: ellipsis;
}

.row__amount {
  text-align: right;
}

.row--credit .row__amount {
  color: var(--color-success);
}

.row--debit .row__amount {
  color: var(--color-text);
}

@keyframes row-in {
  from {
    opacity: 0;
    transform: translateY(4px);
  }
}

.statement__note {
  max-width: 44rem;
}

/* ---------- Formulaire (droite) ---------- */
.panel {
  display: flex;
  align-items: center;
  justify-content: center;
  padding: var(--space-7) var(--space-6);
}

.panel__inner {
  width: 100%;
  max-width: 24rem;
}

.panel__brand {
  display: none;
  margin-bottom: var(--space-6);
}

.panel__tagline,
.panel__note {
  display: none;
}

.panel__tagline {
  margin-top: var(--space-7);
  font-family: var(--font-display);
  font-size: var(--text-xl);
  line-height: 1.15;
  color: var(--color-text-muted);
}

.panel__tagline em {
  color: var(--color-primary);
}

.panel__note {
  margin-top: var(--space-5);
}

.panel__eyebrow {
  margin-bottom: var(--space-2);
}

.panel__title {
  font-family: var(--font-display);
  font-size: var(--text-2xl);
  margin-bottom: var(--space-6);
}

/* ---------- Responsive ---------- */
@media (max-width: 960px) {
  .auth {
    grid-template-columns: 1fr;
  }
  .statement {
    display: none;
  }
  .panel {
    align-items: flex-start;
    padding-top: var(--space-8);
  }
  .panel__brand {
    display: flex;
  }
  .panel__tagline,
  .panel__note {
    display: block;
  }
}
</style>
