import { nextTick } from 'vue'

/**
 * Après un envoi refusé, place le focus sur le premier champ invalide du formulaire
 * (le lecteur d'écran lit alors son libellé et son message d'erreur via aria-describedby).
 */
export async function focusFirstInvalid(root: ParentNode = document): Promise<boolean> {
  await nextTick()
  const field = root.querySelector<HTMLElement>('[aria-invalid="true"]')
  field?.focus()
  return field !== null
}
