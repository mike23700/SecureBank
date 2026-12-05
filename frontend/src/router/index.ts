import { nextTick } from 'vue'
import { createRouter, createWebHistory, START_LOCATION } from 'vue-router'
import { useAuthStore } from '@/stores/auth'

const router = createRouter({
  history: createWebHistory(),
  routes: [
    { path: '/', name: 'dashboard', component: () => import('@/views/DashboardView.vue'), meta: { auth: true, title: 'Vue d’ensemble' } },
    { path: '/connexion', name: 'login', component: () => import('@/views/LoginView.vue'), meta: { guest: true, title: 'Connexion' } },
    { path: '/inscription', name: 'register', component: () => import('@/views/RegisterView.vue'), meta: { guest: true, title: 'Ouvrir un compte' } },
    { path: '/:pathMatch(.*)*', redirect: '/' },
  ],
})

/* Garde d'UX uniquement : l'autorisation réelle est faite par l'API (401). */
router.beforeEach(async (to) => {
  const auth = useAuthStore()
  await auth.fetchMe().catch(() => null)
  if (to.meta.auth && !auth.isAuthenticated) return { name: 'login', query: to.fullPath !== '/' ? { redirect: to.fullPath } : {} }
  if (to.meta.guest && auth.isAuthenticated) return { name: 'dashboard' }
})

router.afterEach(async (to, from) => {
  document.title = `${to.meta.title ?? 'SecureBank'} · SecureBank (fictif)`
  // Navigation SPA : on place le focus sur le titre de la nouvelle page (annonce pour lecteurs d'écran).
  if (from === START_LOCATION) return
  await nextTick()
  const h1 = document.querySelector<HTMLElement>('h1')
  h1?.setAttribute('tabindex', '-1')
  h1?.focus({ preventScroll: true })
})

export default router
