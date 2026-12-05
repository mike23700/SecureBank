<script setup lang="ts">
import { reactive, ref } from 'vue'
import { useRoute, useRouter } from 'vue-router'
import AuthLayout from '@/components/AuthLayout.vue'
import TextField from '@/components/TextField.vue'
import SubmitButton from '@/components/SubmitButton.vue'
import FormAlert from '@/components/FormAlert.vue'
import { focusFirstInvalid } from '@/utils/focus'
import { ApiError } from '@/api/client'
import { useAuthStore } from '@/stores/auth'
import { safeRedirect } from '@/router/safeRedirect'

const auth = useAuthStore()
const router = useRouter()
const route = useRoute()

const form = reactive({ email: '', password: '' })
const errors = reactive<{ email?: string; password?: string }>({})
const formError = ref('')
const loading = ref(false)

async function submit() {
  formError.value = ''
  errors.email = errors.password = undefined
  loading.value = true
  try {
    await auth.login(form.email, form.password)
    await router.replace(safeRedirect(route.query.redirect))
  } catch (e) {
    form.password = ''
    if (e instanceof ApiError) {
      errors.email = e.errors.email?.[0]
      errors.password = e.errors.password?.[0]
      // Message générique du serveur (anti-énumération) : affiché tel quel, au niveau du formulaire.
      if (!errors.email && !errors.password) formError.value = e.message
    } else {
      formError.value = 'Connexion impossible. Vérifiez votre réseau.'
    }
  } finally {
    loading.value = false
  }
  await focusFirstInvalid()
}
</script>

<template>
  <AuthLayout eyebrow="Espace client" title="Connexion">
    <form class="form" novalidate @submit.prevent="submit">
      <FormAlert v-if="formError">{{ formError }}</FormAlert>

      <TextField v-model="form.email" label="Adresse e-mail" name="email" type="email" autocomplete="email" :error="errors.email" required :maxlength="255" />
      <TextField v-model="form.password" label="Mot de passe" name="password" type="password" autocomplete="current-password" :error="errors.password" required :maxlength="128" />

      <SubmitButton :loading="loading" label="Se connecter" loading-label="Vérification…" />
    </form>

    <p class="switch">
      Pas encore de compte&nbsp;?
      <RouterLink to="/inscription">Ouvrir un compte fictif</RouterLink>
    </p>
  </AuthLayout>
</template>

<style scoped>
.form {
  display: grid;
  gap: var(--space-5);
}

.switch {
  margin-top: var(--space-6);
  padding-top: var(--space-5);
  border-top: var(--border-hairline);
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}
</style>
