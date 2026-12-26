<script setup lang="ts">
import type { BriefUser } from '~/types/finance'
import { type SplitInputs, type WeightedSplitMethod, resolveSplit, splitPreview } from '~/utils/expense-split'
import { currencyDigits, formatMoney, MAX_AMOUNT_CENTS } from '~/utils/money'

defineOptions({ inheritAttrs: false })

const props = defineProps<{
  label: string
  method?: WeightedSplitMethod | null
  total: number | null
  fixedPeople?: BriefUser[]
  disabled?: boolean
  currency: string
  autofill?: boolean
  savedShares?: Record<string, number>
  hidePreview?: boolean
}>()
const inputs = defineModel<SplitInputs>({ required: true })
const people = defineModel<BriefUser[]>('people', { required: true })
const id = useId()
const cleared = ref<string | null>(null)
const { t, personLabel } = useTranslation()
const { locale } = useLocale()
const digits = computed(() => currencyDigits(props.currency))
const ids = computed(() => [...(props.fixedPeople ?? []), ...people.value].map(person => person.id))
const result = computed(() => props.method ? resolveSplit(props.method, props.total, ids.value, inputs.value, props.currency, !!props.autofill) : null)
const preview = computed(() => props.savedShares ?? (result.value?.values && props.total !== null && props.method ? splitPreview(props.total, props.method, result.value.values) : null))
const fieldLabel = computed(() => props.method === 'percent' ? 'Percentage' : props.method === 'parts' ? 'Parts' : 'Share amount')
function fieldValue(personId: string): string {
  if (cleared.value === personId) return ''
  if (inputs.value[personId]) return inputs.value[personId]
  const automatic = result.value?.automatic
  return automatic?.id === personId ? automatic.value : props.method === 'parts' ? '1' : ''
}
function updateField(personId: string, value: string): void {
  cleared.value = value ? null : personId
  inputs.value = { ...inputs.value, [personId]: value }
}
watch(() => props.method, () => {
  cleared.value = null
})
const feedback = computed(() => {
  if (!result.value) return ''
  if (result.value.invalid) return t(props.method === 'exact' ? 'Enter a valid amount for each person.' : 'Enter whole, non-negative numbers.')
  const remaining = result.value.remaining
  if (props.method === 'parts' && props.total !== null && !result.value.values && ids.value.length && ids.value.every(personId => inputs.value[personId])) {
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
    <DebtPeoplePicker
      v-bind="$attrs"
      v-model="people"
      :label="label"
      :fixed-people="method ? fixedPeople : undefined"
      :disabled="disabled"
      selected-list
    >
      <template
        v-if="method"
        #selected="{ person }"
      >
        <div
          class="expense-split-entry"
          :class="{ 'expense-split-entry--exact': method === 'exact' }"
        >
          <UiInput
            :model-value="fieldValue(person.id)"
            :inputmode="method === 'exact' && digits > 0 ? 'decimal' : 'numeric'"
            :numeric-format="method === 'exact' && digits > 0 ? 'decimal' : 'whole'"
            :digits="digits"
            :disabled="disabled"
            :data-testid="'split-value-' + person.id"
            :aria-label="t(fieldLabel) + ' · ' + personLabel(person)"
            :aria-describedby="feedback ? id + '-split-feedback' : undefined"
            @update:model-value="updateField(person.id, $event)"
            @blur="cleared = null"
          />
          <UiText
            v-if="method !== 'exact' && !hidePreview && cleared !== person.id && preview && Object.hasOwn(preview, person.id)"
          >
            {{ formatMoney(preview[person.id]!, currency, locale) }}
          </UiText>
        </div>
      </template>
    </DebtPeoplePicker>
    <UiText
      v-if="method && ids.length"
      :id="id + '-split-feedback'"
      :class="{ 'visually-hidden': !feedback }"
      aria-live="polite"
    >
      {{ feedback }}
    </UiText>
  </div>
</template>
