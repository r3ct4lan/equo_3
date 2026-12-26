<script setup lang="ts">
import type { BriefUser } from '~/types/finance'
import type { PayerDraft, resolveContributions } from '~/utils/expense-payers'
import { currencyDigits, formatMoney, MAX_AMOUNT_CENTS, moneyInput } from '~/utils/money'

const props = defineProps<{
  currency: string
  debtId?: string
  disabled: boolean
  result: ReturnType<typeof resolveContributions>
}>()
const rows = defineModel<PayerDraft[]>({ required: true })
const { t, personLabel } = useTranslation()
const { locale } = useLocale()
const id = useId()
const digits = computed(() => currencyDigits(props.currency))
const inputs = computed(() => new Map(rows.value.map(row => [row.user.id, row.input])))
const payers = computed({
  get: () => rows.value.map(row => row.user),
  set: (people: BriefUser[]) => {
    rows.value = people.map(user => ({ user, input: inputs.value.get(user.id) ?? '' }))
  }
})
function update(userId: string, input: string) {
  rows.value = rows.value.map(row => row.user.id === userId ? { ...row, input } : row)
}
function placeholder(userId: string): string {
  const amount = props.result.amounts.get(userId)
  if (inputs.value.get(userId) || !amount) return ''
  const value = moneyInput(amount, props.currency)
  return locale.value === 'ru' ? value.replace('.', ',') : value
}
const feedback = computed(() => {
  if (!rows.value.length) return t('Add at least one payer.')
  if (props.result.invalid.size) return t('Each payer must contribute a positive amount.')
  const remaining = props.result.remaining
  if (!remaining) return ''
  if (remaining < -BigInt(MAX_AMOUNT_CENTS)) return t('The assigned amounts exceed the total.')
  return t(remaining > 0n ? 'Left to assign: {amount}' : 'Over the total by {amount}')
    .replace('{amount}', formatMoney(Math.abs(Number(remaining)), props.currency, locale.value))
})
</script>

<template>
  <div
    class="stack expense-payers"
    data-testid="expense-payers"
  >
    <DebtPeoplePicker
      v-model="payers"
      :label="t('Contributions') + ' · ' + currency"
      :add-label="t('Add payer')"
      :remove-label="t('Remove payer')"
      :debt-id="debtId"
      :disabled="disabled"
      selected-list
      active-only
    >
      <template #selected="{ person }">
        <div class="expense-split-entry expense-split-entry--exact">
          <UiInput
            :model-value="inputs.get(person.id)"
            :inputmode="digits ? 'decimal' : 'numeric'"
            :numeric-format="digits ? 'decimal' : 'whole'"
            :digits="digits"
            :disabled="disabled"
            :data-testid="'contribution-' + person.id"
            :aria-label="t('Contribution') + ' · ' + personLabel(person)"
            :aria-describedby="id"
            :aria-invalid="result.invalid.has(person.id)"
            :placeholder="placeholder(person.id)"
            @update:model-value="update(person.id, $event)"
          />
        </div>
      </template>
    </DebtPeoplePicker>
    <UiText
      :id="id"
      :variant="feedback ? 'body' : 'help'"
      aria-live="polite"
    >
      {{ feedback || t('Blank amounts split the remainder equally. The amounts shown will be saved.') }}
    </UiText>
  </div>
</template>
