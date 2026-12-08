<script setup lang="ts">
import type { BriefUser } from '~/types/finance'
import { type SplitInputs, type WeightedSplitMethod, resolveSplit, splitPreview } from '~/utils/expense-split'
import { formatMoney, MAX_AMOUNT_CENTS } from '~/utils/money'

const props = defineProps<{
  method: WeightedSplitMethod
  total: number | null
  people: BriefUser[]
  currency: string
  autofill?: boolean
  savedShares?: Record<string, number>
  hidePreview?: boolean
}>()
const inputs = defineModel<SplitInputs>({ required: true })
const id = useId()
const { t } = useTranslation()
const { locale } = useLocale()
const result = computed(() => resolveSplit(props.method, props.total, props.people.map(person => person.id), inputs.value, props.currency, !!props.autofill))
const preview = computed(() => props.savedShares ?? (result.value.values && props.total !== null ? splitPreview(props.total, props.method, result.value.values) : null))
const label = computed(() => props.method === 'percent' ? 'Percentage' : props.method === 'parts' ? 'Parts' : 'Share amount')
const feedback = computed(() => {
  if (result.value.invalid) return t(props.method === 'exact' ? 'Enter a valid amount for each person.' : 'Enter whole, non-negative numbers.')
  const remaining = result.value.remaining
  if (props.method === 'parts' && props.total !== null && !result.value.values && props.people.length && props.people.every(person => inputs.value[person.id] != null)) {
    return t('Enter at least one positive part.')
  }
  if (props.method === 'parts' || remaining === null || remaining === 0n) return ''
  const absolute = remaining < 0n ? -remaining : remaining
  const formatted = props.method === 'percent'
    ? String(absolute) + '%'
    : absolute <= BigInt(MAX_AMOUNT_CENTS)
      ? formatMoney(Number(absolute), props.currency, locale.value)
      : null
  if (!formatted) return t('The assigned amounts exceed the total.')
  return t(remaining > 0n ? 'Left to assign: {amount}' : 'Over the total by {amount}').replace('{amount}', formatted)
})
</script>

<template>
  <div class="stack">
    <UiField
      v-for="person in people"
      :key="person.id"
    >
      <label :for="id + person.id">{{ t(label) }} · {{ person.name }}</label>
      <UiInput
        :id="id + person.id"
        :model-value="inputs[person.id] ?? (result.automatic?.id === person.id ? result.automatic.value : '')"
        :inputmode="method === 'exact' ? 'decimal' : 'numeric'"
        :data-testid="'split-value-' + person.id"
        :aria-describedby="feedback ? id + '-split-feedback' : undefined"
        @update:model-value="inputs = { ...inputs, [person.id]: $event }"
      />
      <UiText
        v-if="!hidePreview && preview && Object.hasOwn(preview, person.id)"
      >
        {{ formatMoney(preview[person.id]!, currency, locale) }}
      </UiText>
    </UiField>
    <UiText
      v-if="people.length"
      :id="id + '-split-feedback'"
      :class="{ 'visually-hidden': !feedback }"
      aria-live="polite"
    >
      {{ feedback }}
    </UiText>
  </div>
</template>
