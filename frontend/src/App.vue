<template>
  <a class="skip-link" href="#contenu">Aller au contenu</a>
  <p class="fictive" role="note">
    <span class="fictive__long">Démonstration · argent et données fictifs</span>
    <span class="fictive__short" aria-hidden="true">Démo · argent fictif</span>
  </p>
  <RouterView />
</template>

<style scoped>
/* Bandeau permanent et collant, dans le flux : ne recouvre jamais un champ ni un lien. */
.fictive {
  position: sticky;
  top: 0;
  z-index: 50;
  display: flex;
  align-items: center;
  justify-content: center;
  height: var(--banner-h);
  padding: 0 var(--space-4);
  font-family: var(--font-mono);
  font-size: var(--text-xs);
  letter-spacing: 0.08em;
  text-transform: uppercase;
  text-align: center;
  color: var(--color-primary);
  background: var(--ink-950);
  border-bottom: 1px solid var(--color-primary);
}

.fictive__short {
  display: none;
}

@media (max-width: 520px) {
  .fictive__long {
    /* reste lu par les lecteurs d'écran, remplacé visuellement par la version courte */
    position: absolute;
    width: 1px;
    height: 1px;
    overflow: hidden;
    clip: rect(0, 0, 0, 0);
    white-space: nowrap;
  }
  .fictive__short {
    display: inline;
  }
}
</style>
