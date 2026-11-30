<script setup lang="ts">
import { displayExchangeRate, EXCHANGE_RATE_DIGITS, manualExchangeRate } from '~/utils/money'

const props = defineProps<{ currency: string, target: string, savedRate?: string | null, inverse?: boolean, alignEnd?: boolean }>()
const manual = defineModel<string | null>({ default: null })
const emit = defineEmits<{ rate: [value: string | null] }>()
const { $auth } = useNuxtApp()
const { t } = useTranslation()
const automatic = ref<string | null>(null)
const expanded = ref(false)
const pending = ref(false)
const failed = ref(false)
const baseCurrency = computed(() => props.inverse ? props.target : props.currency)
const convertedCurrency = computed(() => props.inverse ? props.currency : props.target)
const baseAmount = ref('1')
const convertedDraft = ref<string | null>(null)
const convertedAmount = computed(() => convertedDraft.value ?? displayExchangeRate(manual.value ?? automatic.value, 'en'))
const draftRate = computed(() => convertedDraft.value === null ? null : manualExchangeRate(baseAmount.value, convertedDraft.value))
const invalidDraft = computed(() => convertedDraft.value !== null && draftRate.value === null)
const invalidMessage = computed(() => invalidDraft.value ? t('Enter two positive amounts that give a valid exchange rate.') : '')
const errorId = useId()
const convertedInput = useTemplateRef<{ setCustomValidity: (message: string) => void }>('convertedInput')

function resetAmounts(): void {
  baseAmount.value = '1'
  convertedDraft.value = null
}

function toggleEditor(): void {
  if (expanded.value) {
    manual.value = null
    resetAmounts()
  }
  expanded.value = !expanded.value
}

function setAmount(side: 'base' | 'converted', value: string): void {
  if (side === 'base') {
    convertedDraft.value ??= convertedAmount.value
    baseAmount.value = value
  }
  else {
    convertedDraft.value = value
  }
  if (draftRate.value !== null) manual.value = draftRate.value
}

watch([baseCurrency, convertedCurrency, () => props.savedRate], async ([from, to, saved], _, cleanup) => {
  let current = true
  cleanup(() => {
    current = false
  })
  expanded.value = !!manual.value
  resetAmounts()
  automatic.value = from === to ? '1' : saved ?? null
  failed.value = false
  pending.value = false
  if (from === to || saved) return
  pending.value = true
  try {
    const result = await $auth.protectedRequest<{ rate: string }>(`/v1/currencies/${from}/${to}`)
    if (current) automatic.value = result.rate
  }
  catch {
    if (current) failed.value = true
  }
  finally {
    if (current) pending.value = false
  }
}, { immediate: true })
watchEffect(() => emit('rate', invalidDraft.value ? null : manual.value ?? automatic.value))
watchEffect(() => convertedInput.value?.setCustomValidity(invalidMessage.value), { flush: 'post' })
</script>

<template>
  <UiField v-if="currency !== target">
    <UiButton
      variant="link"
      :class="alignEnd ? 'justify-self-end' : 'justify-self-start'"
      :aria-expanded="expanded"
      @click="toggleEditor"
    >
      {{ t(expanded ? 'Use automatic rate' : 'Change exchange rate') }}
    </UiButton>
    <template v-if="expanded">
      <div
        class="exchange-rate-equation"
        :class="{ 'justify-end': alignEnd }"
        role="group"
        :aria-label="t('Exchange rate')"
      >
        <label>
          <UiInput
            :model-value="baseAmount"
            money
            decimal-point
            :digits="EXCHANGE_RATE_DIGITS"
            inputmode="decimal"
            size="5"
            maxlength="31"
            :disabled="pending"
            :aria-invalid="invalidDraft || undefined"
            :aria-describedby="invalidDraft ? errorId : undefined"
            @update:model-value="setAmount('base', $event)"
          />
          <span>{{ baseCurrency }}</span>
        </label>
        <span>=</span>
        <label>
          <UiInput
            ref="convertedInput"
            :model-value="convertedAmount"
            money
            decimal-point
            :digits="EXCHANGE_RATE_DIGITS"
            inputmode="decimal"
            size="5"
            maxlength="31"
            :disabled="pending"
            :aria-invalid="invalidDraft || undefined"
            :aria-describedby="invalidDraft ? errorId : undefined"
            @update:model-value="setAmount('converted', $event)"
          />
          <span>{{ convertedCurrency }}</span>
        </label>
      </div>
      <UiText
        v-if="invalidDraft"
        :id="errorId"
        variant="help"
        role="status"
      >
        {{ invalidMessage }}
      </UiText>
      <UiText
        v-else-if="failed"
        role="status"
      >
        {{ t('Automatic rate unavailable. Enter a rate to continue.') }}
      </UiText>
    </template>
  </UiField>
</template>
