<script setup lang="ts">
import { computed, reactive, ref } from 'vue'
import { useRouter } from 'vue-router'
import AuthLayout from '@/components/AuthLayout.vue'
import TextField from '@/components/TextField.vue'
import SubmitButton from '@/components/SubmitButton.vue'
import FormAlert from '@/components/FormAlert.vue'
import { focusFirstInvalid } from '@/utils/focus'
import { ApiError } from '@/api/client'
import { useAuthStore } from '@/stores/auth'

const auth = useAuthStore()
const router = useRouter()

const form = reactive({ name: '', email: '', password: '', confirm: '' })
const errors = reactive<Record<string, string | undefined>>({})
const formError = ref('')
const loading = ref(false)

/* Mêmes règles que le serveur (Password::defaults) : aide visuelle, le serveur reste l'autorité. */
const rules = computed(() => [
  { label: '12 caractères minimum', ok: form.password.length >= 12 },
  { label: 'Majuscules et minuscules', ok: /[a-z]/.test(form.password) && /[A-Z]/.test(form.password) },
  { label: 'Au moins un chiffre', ok: /\d/.test(form.password) },
])

async function submit() {
  formError.value = ''
  for (const k of Object.keys(errors)) errors[k] = undefined

  if (form.password !== form.confirm) {
    errors.confirm = 'Les deux mots de passe ne correspondent pas. Saisissez-les à nouveau à l’identique.'
    await focusFirstInvalid()
    return
  }

  loading.value = true
  try {
    await auth.register(form.name, form.email, form.password)
    await router.replace('/')
  } catch (e) {
    if (e instanceof ApiError) {
      errors.name = e.errors.name?.[0]
      errors.email = e.errors.email?.[0]
      errors.password = e.errors.password?.[0]
      if (!errors.name && !errors.email && !errors.password) formError.value = e.message
    } else {
      formError.value = 'Inscription impossible. Vérifiez votre réseau.'
    }
  } finally {
    loading.value = false
  }
  await focusFirstInvalid()
}
</script>

<template>
  <AuthLayout eyebrow="Nouveau compte · argent fictif" title="Ouvrir un compte">
    <form class="form" novalidate @submit.prevent="submit">
      <FormAlert v-if="formError">{{ formError }}</FormAlert>

      <TextField v-model="form.name" label="Nom complet" name="name" autocomplete="name" :error="errors.name" required :maxlength="100" />
      <TextField v-model="form.email" label="Adresse e-mail" name="email" type="email" autocomplete="email" :error="errors.email" required :maxlength="255" />
      <TextField v-model="form.password" label="Mot de passe" name="password" type="password" autocomplete="new-password" :error="errors.password" required :maxlength="128" />

      <ul class="rules" aria-label="Règles du mot de passe">
        <li v-for="rule in rules" :key="rule.label" :class="{ 'rules__item--ok': rule.ok }" class="rules__item">
          <svg viewBox="0 0 16 16" aria-hidden="true" focusable="false">
            <path v-if="rule.ok" d="M3 8.5l3 3 7-7" fill="none" stroke="currentColor" stroke-width="1.8" />
            <circle v-else cx="8" cy="8" r="2.5" fill="currentColor" />
          </svg>
          <span>{{ rule.label }}</span>
          <span class="visually-hidden">{{ rule.ok ? '(respectée)' : '(non respectée)' }}</span>
        </li>
      </ul>

      <TextField v-model="form.confirm" label="Confirmer le mot de passe" name="password_confirmation" type="password" autocomplete="new-password" :error="errors.confirm" required :maxlength="128" />

      <SubmitButton :loading="loading" label="Créer mon compte" loading-label="Création…" />
    </form>

    <p class="switch">
      Déjà client&nbsp;?
      <RouterLink to="/connexion">Se connecter</RouterLink>
    </p>
  </AuthLayout>
</template>

<style scoped>
.form {
  display: grid;
  gap: var(--space-5);
}

.rules {
  display: grid;
  gap: var(--space-1);
  margin: calc(var(--space-3) * -1) 0 0;
  padding: 0;
  list-style: none;
}

.rules__item {
  display: flex;
  align-items: center;
  gap: var(--space-2);
  font-size: var(--text-sm);
  color: var(--color-text-subtle);
  transition: color var(--duration-fast) var(--ease-out);
}

.rules__item svg {
  width: 16px;
  height: 16px;
  flex: none;
}

.rules__item--ok {
  color: var(--color-success);
}

.switch {
  margin-top: var(--space-6);
  padding-top: var(--space-5);
  border-top: var(--border-hairline);
  font-size: var(--text-sm);
  color: var(--color-text-muted);
}
</style>
