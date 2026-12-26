<script setup lang="ts">
import type { FieldErrorMap } from '~/utils/api-error'
import type { Guest } from '~/types/guests'
import type { FocusTarget } from '~/types/ui'
import { generateIdempotencyKey } from '~/utils/auth-flow'

const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const { t } = useTranslation()
const { values, submit, reset, isSubmitting, formError, errorsFor, clearErrors } = useApiForm({ name: '' })
const trigger = useTemplateRef<FocusTarget>('trigger')
const input = useTemplateRef<FocusTarget>('input')
const open = ref(false)
const uncertain = ref(false)
const nameError = 'Enter a name of 1 to 100 characters.'
const invalidName = computed(() => errorsFor('name').length > 0 || formError.value?.code === 'VALIDATION_ERROR')
const message = computed(() => {
  if (invalidName.value) return nameError
  if (uncertain.value) return 'The result is unknown. Retry here to avoid adding the same person twice.'
  if (formError.value?.code === 'RATE_LIMIT_EXCEEDED') return 'Please wait before trying again'
  return formError.value ? 'Check your connections before adding this person again.' : null
})
let attempt: { key: string, name: string } | null = null
let generation = 0

function clear(): void {
  ++generation
  attempt = null
  uncertain.value = open.value = false
  reset()
}

async function toggle(): Promise<void> {
  if (isSubmitting.value || uncertain.value) return
  if (open.value) clear()
  else open.value = true
  await nextTick()
  if (open.value) input.value?.focus()
  else trigger.value?.focus()
}

async function create(): Promise<void> {
  if (isSubmitting.value || state.value.status !== 'authenticated') return
  const current = generation
  const result = await submit<Guest>(({ name }) => {
    attempt ??= { key: generateIdempotencyKey(), name: name.trim() }
    return $auth.protectedRequest<Guest>('/v1/guests', {
      method: 'POST',
      headers: { 'Idempotency-Key': attempt.key },
      body: { name: attempt.name }
    })
  }, ({ name }): FieldErrorMap => {
    const length = [...name.trim()].length
    return length < 1 || length > 100 ? { name: [nameError] } : {}
  })
  if (current !== generation) return
  if (result.ok && result.data) {
    clear()
    await navigateTo('/connects/' + result.data.connectId)
    return
  }
  const status = formError.value?.status
  uncertain.value = result.reason !== 'validation' && (status == null || status >= 500)
  if (!uncertain.value) attempt = null
}

watch(() => state.value.user?.id, clear, { flush: 'sync' })
onBeforeUnmount(clear)
</script>

<template>
  <div class="stack">
    <UiButton
      ref="trigger"
      compact
      variant="secondary"
      :aria-expanded="open"
      :aria-controls="open ? 'add-guest' : undefined"
      :disabled="isSubmitting || uncertain"
      @click="toggle"
    >
      {{ t('Add someone without an account') }}
    </UiButton>
    <form
      v-if="open"
      id="add-guest"
      class="stack"
      novalidate
      @submit.prevent="create"
      @keydown.esc.prevent="toggle"
    >
      <UiText variant="help">
        {{ t('You can split expenses now and invite this person to claim their history later.') }}
      </UiText>
      <FormErrorSummary
        :message="message"
        :request-id="formError?.requestId"
      />
      <UiField>
        <label for="guest-name">{{ t('Participant name') }}</label>
        <UiInput
          id="guest-name"
          ref="input"
          v-model="values.name"
          autocomplete="off"
          required
          :aria-invalid="invalidName"
          :aria-describedby="invalidName ? 'guest-name-error' : undefined"
          :disabled="isSubmitting || uncertain"
          @input="clearErrors"
        />
        <FormFieldError
          id="guest-name-error"
          :messages="invalidName ? [nameError] : []"
        />
      </UiField>
      <div class="form-actions">
        <UiButton
          type="submit"
          :pending="isSubmitting"
        >
          {{ uncertain ? t('Try the same attempt again') : t('Add') }}
        </UiButton>
        <UiButton
          v-if="!uncertain"
          variant="secondary"
          :disabled="isSubmitting"
          @click="toggle"
        >
          {{ t('Cancel') }}
        </UiButton>
      </div>
    </form>
  </div>
</template>
