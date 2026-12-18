<script setup lang="ts">
import { createReusableTemplate } from '@vueuse/core'
import type { BriefUser, DebtView } from '~/types/finance'
import { updateDebtCommand, validDebtEtag } from '~/utils/debt-update'
import { formatMoney, moneyInput, currencyDigits, parseMinorUnits, splitShare } from '~/utils/money'
import { toApiClientError, type ApiClientError } from '~/utils/api-error'

import { expenseSplitOptions, isWeightedSplit, resolveSplit, sameSplit, splitInput, type ExpenseSplitMethod, type SplitInputs } from '~/utils/expense-split'
import type { ReceiptDraft } from '~/types/receipt'
import { editReceipt, itemizedAmount, prepareReceipt, receiptDebtMembers } from '~/utils/receipt'

const { locale } = useLocale()

const [DefineAmount, AmountField] = createReusableTemplate()
const props = defineProps<{ debt: DebtView, etag: string }>()
const emit = defineEmits<{ saved: [debt: DebtView], reload: [], cancel: [] }>()
const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const values = reactive({
  title: props.debt.title, description: props.debt.description ?? '', amount: moneyInput(props.debt.totalAmount, props.debt.currency),
  participantIds: props.debt.participants.filter(p => !p.isPayer).map(p => p.user.id), includePayerInSplit: props.debt.includePayerInSplit
})
const currency = computed(() => props.debt.currency ?? 'EUR')
const manualRate = ref(props.debt.manualRate ?? null)
const people = ref<BriefUser[]>([])
const receipt = ref<ReceiptDraft | null>(null)
const splitMethod = ref<ExpenseSplitMethod>('equal')
const splitInputs = ref<SplitInputs>({})
const splitMethodId = useId()
const weightedMethod = computed(() => isWeightedSplit(splitMethod.value) ? splitMethod.value : null)
const fixedPeople = computed(() => values.includePayerInSplit ? [props.debt.payer] : [])
const splitPeople = computed(() => [...fixedPeople.value, ...people.value])
function changeSplitMethod(method: string) {
  if ((method !== 'equal' && !isWeightedSplit(method)) || method === splitMethod.value) return
  splitMethod.value = method
  splitInputs.value = method === 'percent' || method === 'exact'
    ? Object.fromEntries(splitPeople.value.map(person => [person.id, '']))
    : {}
}
const automaticAmount = computed(() => receipt.value?.uploadId === null
  && !props.debt.receipt?.discount && !Object.keys(props.debt.receipt?.remainder ?? {}).length)
const amount = computed({
  get: () => automaticAmount.value && receipt.value ? itemizedAmount(receipt.value, currency.value) : values.amount,
  set: (value: string) => { if (!automaticAmount.value) values.amount = value }
})
const allocation = computed(() => receipt.value ? prepareReceipt(receipt.value, amount.value, currency.value) : null)
const split = computed(() => allocation.value
  ? receiptDebtMembers(allocation.value.shares, props.debt.payer.id, props.debt.createdBy.id)
  : {
      participantIds: values.participantIds,
      includePayerInSplit: values.includePayerInSplit
    })
const ordinarySplit = computed(() => {
  const method = weightedMethod.value
  if (!method) return null
  const assigned = resolveSplit(method, parseMinorUnits(amount.value, currency.value), splitPeople.value.map(person => person.id), splitInputs.value, currency.value, false).values
  if (!assigned || !Object.entries(assigned).some(([id, share]) => id !== props.debt.payer.id && (share > 0 || id === props.debt.createdBy.id))) return null
  return { method, values: assigned }
})
const originalOrdinaryShares = computed(() => ordinarySplit.value && !splitChanged.value && sameSplit(ordinarySplit.value, props.debt.split)
  ? Object.fromEntries(props.debt.participants.map(person => [person.user.id, person.shareAmount]))
  : undefined)
const pending = ref(false)
const blocked = ref(false)
const invalid = ref(false)
const error = ref<ApiClientError | null>(null)
let generation = 0
watch(people, (selected) => {
  if (!receipt.value) values.participantIds = selected.map(person => person.id)
})
const splitChanged = computed(() => {
  const original = props.debt.participants.filter(participant => !participant.isPayer).map(participant => participant.user.id)
  const { participantIds, includePayerInSplit } = split.value
  return splitMethod.value !== (props.debt.split?.method ?? 'equal')
    || parseMinorUnits(amount.value, currency.value) !== props.debt.totalAmount
    || includePayerInSplit !== props.debt.includePayerInSplit
    || participantIds.length !== original.length
    || participantIds.some(id => !original.includes(id))
})
const share = computed(() => splitChanged.value
  ? splitShare(parseMinorUnits(amount.value, currency.value) ?? 0, values.participantIds.length + (values.includePayerInSplit ? 1 : 0))
  : props.debt.shareAmount)
const savedShares = computed(() => {
  if (!props.debt.receipt || !allocation.value || splitChanged.value) return undefined
  const original = editReceipt(props.debt.receipt, currency.value)
  const before = prepareReceipt(original, moneyInput(props.debt.totalAmount, currency.value), currency.value)
  if (!before || Object.entries(before.shares).some(([id, value]) => allocation.value?.shares[id] !== value)
    || Object.keys(before.shares).length !== Object.keys(allocation.value.shares).length) return undefined
  return Object.fromEntries(props.debt.participants.map(p => [p.user.id, p.shareAmount]))
})
const message = computed(() => {
  if (error.value?.code === 'EXCHANGE_RATE_UNAVAILABLE') return 'The exchange rate is unavailable. Enter a rate or try again later.'
  if (error.value?.code === 'VERSION_CONFLICT') return 'Someone changed this expense. Reload it and review the current values before saving again. Your draft has not been applied.'
  if (error.value && (error.value.status === null || error.value.status >= 500)) return 'The result is not confirmed. Reload the expense and review its current values before saving again.'
  if (['DEBT_FROZEN', 'DEBT_DELETED', 'DEBT_NOT_AVAILABLE', 'FORBIDDEN'].includes(error.value?.code ?? '')) return 'This expense can no longer be edited. Reload it to check its current state.'
  if (error.value?.code === 'INACTIVE_USER' || error.value?.code === 'INVALID_PARTICIPANT') return 'A selected person is unavailable. Remove them and review your selections.'
  if (invalid.value || error.value?.code === 'VALIDATION_ERROR') return 'Enter a title, a positive amount and the people sharing the expense.'
  return error.value ? 'The changes could not be saved. Check your session and try again.' : null
})
async function submit(): Promise<void> {
  const viewer = state.value.user?.id
  if (!viewer || state.value.status !== 'authenticated' || pending.value || blocked.value || !validDebtEtag(props.etag)) return
  const command = updateDebtCommand(props.debt, { ...values, ...split.value, amount: amount.value }, viewer)
  invalid.value = !command
  if (!command || (receipt.value && !allocation.value) || (weightedMethod.value && !ordinarySplit.value)) return
  if (allocation.value) command.receipt = allocation.value.receipt
  else if (ordinarySplit.value) command.split = ordinarySplit.value
  else if (props.debt.split) command.split = { method: 'equal' }
  if (manualRate.value !== (props.debt.manualRate ?? null)) command.manualRate = manualRate.value
  const requestGeneration = generation
  pending.value = true
  error.value = null
  try {
    const result = await $auth.protectedRequest<DebtView>('/v1/debts/' + encodeURIComponent(props.debt.id), { method: 'PUT', body: command, headers: { 'If-Match': props.etag } })
    if (requestGeneration !== generation || state.value.status !== 'authenticated' || state.value.user?.id !== viewer) return
    blocked.value = true
    emit('saved', result)
  }
  catch (failure) {
    if (requestGeneration !== generation) return
    error.value = toApiClientError(failure)
    blocked.value = (error.value.code !== 'EXCHANGE_RATE_UNAVAILABLE' && (error.value.status === null || error.value.status >= 500)) || ['VERSION_CONFLICT', 'PRECONDITION_REQUIRED', 'DEBT_FROZEN', 'DEBT_DELETED', 'DEBT_NOT_AVAILABLE', 'FORBIDDEN'].includes(error.value.code)
  }
  finally {
    if (requestGeneration === generation) pending.value = false
  }
}
function clear(): void {
  ++generation
  receipt.value = null
  splitMethod.value = 'equal'
  splitInputs.value = {}
  people.value = []
  values.title = ''
  values.description = ''
  values.amount = ''
  values.participantIds = []
  values.includePayerInSplit = false
  pending.value = false
  error.value = null
  blocked.value = true
}
function reset(): void {
  clear()
  if (state.value.status !== 'authenticated' || state.value.user?.id !== props.debt.createdBy.id || !props.debt.canEdit || props.debt.isDeleted) return
  manualRate.value = props.debt.manualRate ?? null
  values.title = props.debt.title
  values.description = props.debt.description ?? ''
  values.amount = moneyInput(props.debt.totalAmount, props.debt.currency)
  values.participantIds = props.debt.participants.filter(p => !p.isPayer).map(p => p.user.id)
  values.includePayerInSplit = props.debt.includePayerInSplit
  const originalSplit = props.debt.split
  if (originalSplit) {
    splitMethod.value = originalSplit.method
    splitInputs.value = Object.fromEntries(Object.entries(originalSplit.values).map(([id, value]) => [id, splitInput(originalSplit.method, value, currency.value)]))
  }
  receipt.value = props.debt.receipt ? editReceipt(props.debt.receipt, currency.value) : null
  blocked.value = false
  invalid.value = false
  people.value = props.debt.participants.filter(p => receipt.value || !p.isPayer).map(p => p.user)
}
watch([() => state.value.status, () => state.value.user?.id, () => props.debt.id, () => props.debt.version, () => props.etag], reset)
onMounted(reset)
onBeforeUnmount(clear)

const { t } = useTranslation()
</script>

<template>
  <UiCard
    as="form"
    class="stack"
    aria-labelledby="edit-fields-title"
    @submit.prevent="submit"
  >
    <UiText
      id="edit-fields-title"
      variant="heading2"
    >
      {{ t('Change expense') }}
    </UiText>
    <UiText>{{ t('Paid by') }} {{ debt.payer.name }}. {{ t('The payer cannot be changed.') }}</UiText>
    <FormErrorSummary
      :message="message"
      :request-id="error?.requestId"
    />
    <fieldset
      class="stack edit-fields"
      :disabled="pending || blocked"
    >
      <DefineAmount>
        <UiCurrencyField
          :model-value="currency"
          :label="t('Expense currency')"
        >
          <template #amount>
            <UiInput
              id="edit-amount"
              v-model="amount"
              money
              :digits="currencyDigits(currency)"
              inputmode="decimal"
              :placeholder="t('Amount')"
              :aria-label="t('Amount')"
              :readonly="automaticAmount"
              required
            />
          </template>
          <OperationRateField
            v-model="manualRate"
            inverse
            align-end
            :currency="currency"
            :target="debt.rateCurrency ?? state.user?.currency ?? 'EUR'"
          />
        </UiCurrencyField>
      </DefineAmount>
      <legend class="visually-hidden">
        {{ t('Expense details') }}
      </legend>
      <UiField>
        <UiInput
          id="edit-title"
          v-model="values.title"
          required
          :placeholder="t('Title')"
          :aria-label="t('Title')"
        />
      </UiField>
      <AmountField v-if="!receipt" />
      <UiField v-if="!receipt">
        <label :for="splitMethodId">{{ t('Split method') }}</label>
        <UiSelect
          :id="splitMethodId"
          :model-value="splitMethod"
          :label="t('Split method')"
          :options="expenseSplitOptions.map(option => ({ value: option.value, label: t(option.label) }))"
          :disabled="pending || blocked"
          @update:model-value="changeSplitMethod"
        />
      </UiField>
      <UiField>
        <label for="edit-description">{{ t('Description (optional)') }}</label><UiTextarea
          id="edit-description"
          v-model="values.description"
          rows="3"
        />
      </UiField>
      <ExpenseSplitFields
        v-if="!receipt"
        v-model="splitInputs"
        v-model:people="people"
        :method="weightedMethod"
        :total="parseMinorUnits(amount, currency)"
        :fixed-people="fixedPeople"
        :currency="currency"
        :saved-shares="originalOrdinaryShares"
        :label="t('Share with')"
        :disabled="pending || blocked"
        :debt-id="debt.id"
        :exclude-ids="[debt.payer.id]"
        :locked-ids="debt.createdBy.id === debt.payer.id ? [] : [debt.createdBy.id]"
      />
      <label
        v-if="!receipt"
        class="checkbox-label"
      ><UiCheckbox
        v-model="values.includePayerInSplit"
      /> {{ t('Include the payer in the split') }}</label>
      <ReceiptPhotos
        v-if="debt.receipt?.photos.length"
        :debt="debt"
      />
      <ReceiptDistribution
        v-if="receipt"
        v-model="receipt"
        v-model:people="people"
        :total="amount"
        :currency="currency"
        :debt-id="debt.id"
        :saved-shares="savedShares"
      >
        <template #total>
          <AmountField />
        </template>
      </ReceiptDistribution>
      <UiText v-if="!receipt && !weightedMethod && share">
        {{ t('Each share:') }} {{ formatMoney(share, currency, locale) }}.
        {{ splitChanged ? t('Every current share will be recalculated.') : '' }}
      </UiText>
      <UiText v-else-if="!receipt && !weightedMethod && !splitChanged">
        {{ t('Current shares will stay the same.') }}
      </UiText>
    </fieldset>
    <UiButton
      type="submit"
      :disabled="pending || blocked || !validDebtEtag(etag) || (!!receipt && !allocation) || (!!weightedMethod && !ordinarySplit)"
      :pending="pending"
    >
      {{ pending ? t('Saving changes…') : t('Save changes') }}
    </UiButton>
    <UiButton
      v-if="blocked"
      variant="secondary"
      :disabled="pending"
      @click="emit('reload')"
    >
      {{ t('Reload expense and discard draft') }}
    </UiButton>
    <UiButton
      variant="secondary"
      :disabled="pending"
      @click="emit('cancel')"
    >
      {{ t('Cancel editing') }}
    </UiButton>
  </UiCard>
</template>
