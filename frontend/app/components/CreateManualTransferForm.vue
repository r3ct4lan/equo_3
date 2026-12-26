<script setup lang="ts">
import type { ConnectView } from '~/types/connects'
import type { CreateManualTransferBody, TransferView } from '~/types/finance'
import type { ExpensePayment } from '~/utils/expense-payments'
import { manualTransferCommand, manualTransferPreview } from '~/utils/manual-transfer'
import { formatMoney, currencyDigits, moneyInput, settlementPreview } from '~/utils/money'
import { toApiClientError, type ApiClientError } from '~/utils/api-error'

const { locale } = useLocale()

const props = defineProps<{ connect: ConnectView, initialShare?: TransferView, expense?: ExpensePayment, counterparties?: ExpensePayment[] }>()
const emit = defineEmits<{ created: [transfer: TransferView], reload: [], counterparty: [userId: string] }>()
const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const profileCurrency = computed(() => props.connect.currency ?? state.value.user?.currency ?? 'EUR')
const currency = ref(props.expense?.currency ?? profileCurrency.value)
const manualRate = ref<string | null>(null)
const quote = ref<string | null>(null)
const selectedShare = ref<TransferView | null>(null)
const direction = ref(props.expense && !props.expense.outgoing ? 'other' : 'you')
const amount = ref(props.expense ? moneyInput(props.expense.suggested, props.expense.currency) : '')
const relatedShare = ref(props.initialShare?.id ?? '')
const pending = ref(false)
const uncertain = ref(false)
const invalid = ref(false)
const error = ref<ApiClientError | null>(null)
let generation = 0
let attempt: { body: CreateManualTransferBody, key: string } | null = null
const command = computed(() => manualTransferCommand(props.connect, state.value.user?.id ?? '', direction.value, amount.value, currency.value))
const senderId = computed(() => direction.value === 'you' ? state.value.user?.id ?? '' : props.connect.otherUser.id)
const target = computed(() => props.expense?.currency ?? selectedShare.value?.currency ?? profileCurrency.value)
const available = computed(() => props.expense?.available ?? selectedShare.value?.remainingAmount ?? selectedShare.value?.amount)
const allocation = computed(() => available.value != null && command.value && quote.value
  ? settlementPreview(command.value.amount, available.value, currency.value, target.value, quote.value)
  : null)
function selectShare(share: TransferView): void {
  selectedShare.value = share
  currency.value = share.currency ?? 'EUR'
  amount.value = moneyInput(share.remainingAmount ?? share.amount, currency.value)
}
if (props.initialShare) selectShare(props.initialShare)

watch(direction, () => {
  relatedShare.value = ''
  selectedShare.value = null
})
watch(relatedShare, (id) => {
  if (!id) selectedShare.value = null
})
watch([currency, target], () => {
  manualRate.value = null
})
const preview = computed(() => props.expense || currency.value !== profileCurrency.value || (selectedShare.value && currency.value !== target.value) ? null : manualTransferPreview(props.connect.balanceAmount, command.value, state.value.user?.id ?? ''))
const message = computed(() => {
  if (error.value?.code === 'EXCHANGE_RATE_UNAVAILABLE') return 'The exchange rate is unavailable. Enter a rate or try again later.'
  if (uncertain.value) return 'The result is not confirmed. Keep this page open and retry the same payment to check it safely.'
  if (props.expense && error.value?.code === 'VALIDATION_ERROR') return 'Check the payment amount and reload the expense to see current balances.'
  if (invalid.value || error.value?.code === 'VALIDATION_ERROR') return 'Choose who transferred money and enter a positive amount in the payment currency.'
  if (error.value?.code === 'INACTIVE_USER') return 'This payment is unavailable because an account is inactive. Reload the connection to check it.'
  if (error.value?.code === 'RESOURCE_NOT_FOUND') return 'This connection is no longer available.'
  if (error.value?.code === 'IDEMPOTENCY_KEY_REUSED') return 'This payment could not be confirmed. Check your operations before starting another.'
  return error.value ? 'The payment could not be saved. Check your session and try again.' : null
})
async function submit(): Promise<void> {
  const viewer = state.value.user?.id
  if (!viewer || state.value.status !== 'authenticated' || pending.value || !props.connect.canCreateTransfer) return
  if (!attempt) {
    invalid.value = !command.value
    if (!command.value) return
    const relation = props.expense ? { relatedDebtId: props.expense.debtId } : relatedShare.value ? { relatedTransferId: relatedShare.value } : {}
    attempt = { body: { ...command.value, currency: currency.value, ...(manualRate.value ? { manualRate: manualRate.value } : {}), ...relation }, key: crypto.randomUUID() }
  }
  const requestGeneration = generation
  const connectId = props.connect.id
  pending.value = true
  error.value = null
  try {
    const result = await $auth.protectedRequest<TransferView>('/v1/connects/' + encodeURIComponent(connectId) + '/transfers', {
      method: 'POST', body: attempt.body, headers: { 'Idempotency-Key': attempt.key }
    })
    if (requestGeneration !== generation || state.value.status !== 'authenticated' || state.value.user?.id !== viewer || props.connect.id !== connectId) return
    attempt = null
    uncertain.value = false
    amount.value = ''
    relatedShare.value = ''
    currency.value = profileCurrency.value
    manualRate.value = null
    emit('created', result)
  }
  catch (failure) {
    if (requestGeneration !== generation) return
    error.value = toApiClientError(failure)
    uncertain.value = error.value.code !== 'EXCHANGE_RATE_UNAVAILABLE' && (error.value.status === null || error.value.status >= 500)
    if (!uncertain.value) attempt = null
  }
  finally {
    if (requestGeneration === generation) pending.value = false
  }
}
function clear(): void {
  ++generation
  attempt = null
  pending.value = false
  uncertain.value = false
  invalid.value = false
  error.value = null
  amount.value = ''
  currency.value = profileCurrency.value
  manualRate.value = null
  direction.value = 'you'
  relatedShare.value = ''
}
watch(() => [state.value.status, state.value.user?.id, props.connect.id], clear)
onBeforeUnmount(clear)

const { t, personLabel } = useTranslation()
const counterpartLabel = computed(() => props.expense?.outgoing ? t('Who received the money?') : t('Who transferred money?'))
function changeCounterparty(id: string) {
  if (!pending.value && !uncertain.value) emit('counterparty', id)
}
</script>

<template>
  <UiCard
    as="form"
    class="stack"
    aria-labelledby="payment-title"
    @submit.prevent="submit"
  >
    <UiText
      id="payment-title"
      variant="heading2"
    >
      {{ t('Record a payment') }}
    </UiText>
    <UiText>{{ expense ? t('Record the actual payment. Any overpayment stays between the two people involved.') : t('Record money already transferred between you. Either person can record either direction, including an overpayment.') }}</UiText>
    <FormErrorSummary
      :message="message"
      :request-id="error?.requestId"
    />
    <fieldset
      class="stack"
      :disabled="pending || uncertain || !connect.canCreateTransfer"
    >
      <legend class="visually-hidden">
        {{ t('Payment details') }}
      </legend>
      <UiField v-if="expense && counterparties">
        <label for="payment-counterparty">{{ counterpartLabel }}</label>
        <UiSelect
          id="payment-counterparty"
          :label="counterpartLabel"
          :model-value="expense.user.id"
          :options="counterparties.map(option => ({ value: option.user.id, label: personLabel(option.user) }))"
          :disabled="pending || uncertain"
          required
          @change="changeCounterparty"
        />
        <UiText variant="help">
          {{ t('Available to credit') }} · {{ formatMoney(expense.available, target, locale) }}
        </UiText>
      </UiField>
      <UiField v-else>
        <label for="payment-direction">{{ t('Who transferred money?') }}</label>
        <UiSelect
          id="payment-direction"
          v-model="direction"
          :label="t('Who transferred money?')"
          :options="[{ value: 'you', label: `${t('You')} → ${personLabel(connect.otherUser)}` }, { value: 'other', label: `${personLabel(connect.otherUser)} → ${t('You')}` }]"
          :disabled="pending || uncertain || !connect.canCreateTransfer"
          required
        />
      </UiField>
      <RelatedShareSelector
        v-if="!expense"
        v-model="relatedShare"
        :connect-id="connect.id"
        :sender-id="senderId"
        :initial-share="initialShare"
        @selected="selectShare"
      />
      <CurrencySelect
        v-model="currency"
        :label="t('Payment currency')"
      />
      <OperationRateField
        v-model="manualRate"
        :currency="currency"
        :target="target"
        @rate="quote = $event"
      />
      <UiText v-if="allocation">
        {{ expense ? t('Still available to credit') : t('Remaining share') }} · {{ formatMoney(allocation.remaining, target, locale) }}.
        {{ t('Overpayment') }} · {{ formatMoney(allocation.excess, currency, locale) }}.
      </UiText>
      <UiField>
        <label for="payment-amount">{{ currency === 'EUR' ? t('Payment amount in EUR') : t('Payment amount in') + ' ' + currency }}</label>
        <UiInput
          id="payment-amount"
          v-model="amount"
          money
          :digits="currencyDigits(currency)"
          type="text"
          inputmode="decimal"
          required
          placeholder="5.01"
          :aria-invalid="invalid"
          aria-describedby="payment-amount-help"
        />
        <UiText
          id="payment-amount-help"
          variant="help"
        >
          {{ t('Maximum amount') }} · {{ formatMoney(2147483647, currency, locale) }}
        </UiText>
      </UiField>
      <UiText
        v-if="preview !== null"
        variant="help"
      >
        {{ t('Expected balance:') }} {{ formatMoney(preview, profileCurrency, locale) }}.
        {{ preview > 0 ? t('They would owe you.') : preview < 0 ? t('You would owe them.') : t('You would be settled up.') }}
        {{ t('Your balance and operations will be refreshed after the payment is confirmed.') }}
      </UiText>
    </fieldset>
    <UiButton
      type="submit"
      :disabled="pending || !connect.canCreateTransfer"
      :pending="pending"
    >
      {{ pending ? t('Saving payment…') : uncertain ? t('Retry same payment') : t('Record payment') }}
    </UiButton>
    <UiButton
      v-if="!uncertain && (error?.code === 'INACTIVE_USER' || (expense && error?.code === 'VALIDATION_ERROR'))"
      variant="secondary"
      :disabled="pending"
      @click="emit('reload')"
    >
      {{ expense ? t('Reload expense') : t('Reload connection') }}
    </UiButton>
  </UiCard>
</template>
