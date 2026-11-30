<script setup lang="ts">
const props = defineProps<{ label: string }>()
const currency = defineModel<string>({ required: true })
const { $auth } = useNuxtApp()
const { t } = useTranslation()
const { state } = useCurrentUser()
const codes = ref<string[]>([])
const pending = ref(false)
const error = ref(false)
const options = computed(() => {
  const available = codes.value.length ? codes.value : [currency.value].filter(Boolean)
  return available.map(value => ({ label: value, value }))
})
let generation = 0
watch([() => state.value.user?.id, () => state.value.user?.currency], () => {
  ++generation
  codes.value = []
  error.value = false
  pending.value = false
}, { flush: 'sync' })

async function load(): Promise<void> {
  if (pending.value || codes.value.length) return
  const requestGeneration = generation
  pending.value = true
  error.value = false
  try {
    const ordered = await $auth.protectedRequest<string[]>('/v1/currencies/options')
    if (requestGeneration === generation) codes.value = ordered
  }
  catch {
    if (requestGeneration === generation) error.value = true
  }
  finally {
    if (requestGeneration === generation) pending.value = false
  }
}
</script>

<template>
  <UiCurrencyField
    v-model="currency"
    :label="props.label"
    :options="options"
    @request-options="load"
  >
    <template
      v-if="$slots.amount"
      #amount
    >
      <slot name="amount" />
    </template>
    <UiText
      v-if="error"
      role="alert"
    >
      {{ t('Could not load currencies.') }}
    </UiText>
    <slot />
  </UiCurrencyField>
</template>
