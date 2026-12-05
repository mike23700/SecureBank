<script setup lang="ts">
import { computed, ref } from 'vue'
import { useRouter } from 'vue-router'
import BrandMark from '@/components/BrandMark.vue'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()
const loggingOut = ref(false)

const firstName = computed(() => auth.user?.name.split(' ')[0] ?? '')
const today = new Intl.DateTimeFormat('fr-FR', { weekday: 'long', day: 'numeric', month: 'long' }).format(new Date())

/* Les portefeuilles arrivent en Phase 3 : on montre la structure, sans inventer de soldes. */
const currencies = [
  { code: 'EUR', name: 'Euro' },
  { code: 'USD', name: 'Dollar US' },
  { code: 'XAF', name: 'Franc CFA' },
]

const nav = [
  { label: 'Vue d’ensemble', to: '/', ready: true },
  { label: 'Portefeuilles', ready: false },
  { label: 'Virements', ready: false },
  { label: 'Historique', ready: false },
]

async function logout() {
  loggingOut.value = true
  try {
    await auth.logout()
  } finally {
    await router.replace('/connexion')
  }
}
</script>

<template>
  <div class="shell">
    <aside class="sidebar">
      <BrandMark />
      <nav aria-label="Navigation principale">
        <ul class="nav">
          <li v-for="item in nav" :key="item.label">
            <RouterLink v-if="item.ready && item.to" :to="item.to" class="nav__link">{{ item.label }}</RouterLink>
            <span v-else class="nav__link nav__link--soon">
              {{ item.label }}
              <span class="nav__soon" aria-hidden="true">bientôt</span>
              <span class="visually-hidden">(bientôt disponible)</span>
            </span>
          </li>
        </ul>
      </nav>
      <div class="sidebar__user">
        <p class="sidebar__name">{{ auth.user?.name }}</p>
        <p class="sidebar__email">{{ auth.user?.email }}</p>
        <button class="sidebar__logout" type="button" :disabled="loggingOut" @click="logout">Se déconnecter</button>
      </div>
    </aside>

    <main id="contenu" class="main" tabindex="-1">
      <div class="ledger-grid main__grid" />
      <header class="main__head">
        <p class="label">{{ today }}</p>
        <h1 class="main__title">Bonjour, <em>{{ firstName }}</em>.</h1>
      </header>

      <section class="balances" aria-labelledby="balances-title">
        <div class="section-head">
          <h2 id="balances-title" class="label">Soldes par devise</h2>
          <span class="label">Montants fictifs</span>
        </div>
        <div class="balances__grid">
          <article v-for="c in currencies" :key="c.code" class="balance">
            <span class="balance__code amount">{{ c.code }}</span>
            <span class="balance__name">{{ c.name }}</span>
            <span class="balance__value amount" aria-hidden="true">—</span>
            <span class="visually-hidden">Aucun portefeuille</span>
          </article>
        </div>
      </section>

      <section class="empty" aria-labelledby="empty-title">
        <div class="empty__rule" aria-hidden="true" />
        <h2 id="empty-title" class="empty__title">Votre relevé est vierge.</h2>
        <p class="empty__text">
          Les portefeuilles, dépôts fictifs et virements arrivent à la prochaine étape du projet. Votre compte est actif et votre session
          est sécurisée.
        </p>
      </section>
    </main>
  </div>
</template>

<style scoped>
.shell {
  display: grid;
  grid-template-columns: 16rem 1fr;
  min-height: calc(100vh - var(--banner-h));
  min-height: calc(100dvh - var(--banner-h));
}

.sidebar {
  position: sticky;
  top: var(--banner-h);
  align-self: start;
  height: calc(100vh - var(--banner-h));
  height: calc(100dvh - var(--banner-h));
  display: flex;
  flex-direction: column;
  gap: var(--space-7);
  padding: var(--space-6) var(--space-5);
  background: var(--ink-950);
  border-right: var(--border-hairline);
}

.nav {
  display: grid;
  gap: var(--space-1);
  margin: 0;
  padding: 0;
  list-style: none;
}

.nav__link {
  position: relative;
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: var(--space-3);
  min-height: 44px;
  padding: 0 var(--space-3);
  color: var(--color-text-muted);
  text-decoration: none;
  border-radius: var(--radius-sm);
  transition:
    color var(--duration-fast) var(--ease-out),
    background var(--duration-fast) var(--ease-out);
}

.nav__link:hover {
  color: var(--color-text);
  background: var(--color-surface);
}

/* Lien actif : un filet ambre façon marque-page */
.nav__link.router-link-exact-active {
  color: var(--color-text);
  background: var(--color-surface);
}

.nav__link.router-link-exact-active::before {
  content: '';
  position: absolute;
  left: 0;
  top: 10px;
  bottom: 10px;
  width: 2px;
  background: var(--color-primary);
}

.nav__link--soon {
  cursor: default;
  color: var(--color-text-subtle);
}

.nav__link--soon:hover {
  background: none;
  color: var(--color-text-subtle);
}

.nav__soon {
  font-family: var(--font-mono);
  font-size: 0.6875rem;
  letter-spacing: 0.08em;
  text-transform: uppercase;
}

.sidebar__user {
  margin-top: auto;
  padding-top: var(--space-5);
  border-top: var(--border-hairline);
}

.sidebar__name {
  font-weight: 500;
}

.sidebar__email {
  font-size: var(--text-sm);
  color: var(--color-text-subtle);
  overflow: hidden;
  text-overflow: ellipsis;
  white-space: nowrap;
}

.sidebar__logout {
  margin-top: var(--space-4);
  min-height: 44px;
  padding: 0 var(--space-4);
  font: inherit;
  font-size: var(--text-sm);
  color: var(--color-text);
  background: none;
  border: 1px solid var(--color-control-border);
  border-radius: var(--radius-sm);
  cursor: pointer;
  transition:
    border-color var(--duration-fast) var(--ease-out),
    color var(--duration-fast) var(--ease-out);
}

.sidebar__logout:hover:not(:disabled) {
  color: var(--color-primary-hover);
  border-color: var(--color-primary);
}

.sidebar__logout:disabled {
  cursor: progress;
  opacity: 0.7;
}

.main {
  position: relative;
  padding: var(--space-7) clamp(var(--space-5), 4.5vw, var(--space-8));
  max-width: 72rem;
}

.main__grid {
  height: 26rem;
  bottom: auto;
}

.main > *:not(.ledger-grid) {
  position: relative;
}

.main__title {
  margin-top: var(--space-2);
  font-family: var(--font-display);
  font-size: var(--text-display);
}

.main__title em {
  color: var(--color-primary);
}

.section-head {
  display: flex;
  flex-wrap: wrap;
  gap: var(--space-1) var(--space-4);
  align-items: baseline;
  justify-content: space-between;
  padding-bottom: var(--space-3);
  border-bottom: var(--border-hairline);
}

.balances {
  margin-top: var(--space-8);
}

.balances__grid {
  display: grid;
  grid-template-columns: repeat(3, minmax(0, 1fr));
  border-bottom: var(--border-hairline);
}

.balance {
  display: grid;
  gap: var(--space-1);
  padding: var(--space-5) var(--space-5) var(--space-5) 0;
}

.balance + .balance {
  padding-left: var(--space-5);
  border-left: var(--border-hairline);
}

.balance__code {
  font-size: var(--text-sm);
  color: var(--color-primary);
}

.balance__name {
  font-size: var(--text-sm);
  color: var(--color-text-subtle);
}

.balance__value {
  margin-top: var(--space-3);
  font-size: var(--text-xl);
  color: var(--color-text-muted);
}

.empty {
  margin-top: var(--space-8);
  max-width: 36rem;
}

.empty__rule {
  width: 3rem;
  height: 3px;
  margin-bottom: var(--space-5);
  background: var(--color-primary);
}

.empty__title {
  font-family: var(--font-display);
  font-size: var(--text-2xl);
}

.empty__text {
  margin-top: var(--space-3);
  color: var(--color-text-muted);
}

@media (max-width: 860px) {
  .shell {
    grid-template-columns: 1fr;
  }
  .sidebar {
    position: static;
    height: auto;
    gap: var(--space-4);
    border-right: 0;
    border-bottom: var(--border-hairline);
  }
  .sidebar__user {
    margin-top: 0;
    display: flex;
    flex-wrap: wrap;
    align-items: center;
    justify-content: space-between;
    gap: var(--space-3);
  }
  .sidebar__name,
  .sidebar__email {
    flex-basis: 100%;
  }
  .sidebar__logout {
    margin-top: 0;
  }
  .nav {
    grid-template-columns: repeat(2, minmax(0, 1fr));
  }
  .main {
    padding: var(--space-6) var(--space-5) var(--space-7);
  }
  .balances {
    margin-top: var(--space-7);
  }
  .balances__grid {
    grid-template-columns: 1fr;
  }
  .balance + .balance {
    padding-left: 0;
    border-left: 0;
    border-top: var(--border-hairline);
  }
}

@media (max-width: 480px) {
  .nav {
    grid-template-columns: 1fr;
  }
}
</style>
