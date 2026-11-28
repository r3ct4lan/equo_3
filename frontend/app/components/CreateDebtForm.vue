<script setup lang="ts">
import { createReusableTemplate } from '@vueuse/core'
import type {
  BriefUser, CreateDebtBody, DebtView
} from '~/types/finance'
import {
  debtCommand, uncertainDebtResult
} from '~/utils/debts'
import {
  formatMoney, moneyInput, currencyDigits, parseMinorUnits, splitShare
} from '~/utils/money'
import {
  toApiClientError, type ApiClientError
} from '~/utils/api-error'

import { generateIdempotencyKey } from '~/utils/auth-flow'
import type { ReceiptDraft, ReceiptJob } from '~/types/receipt'
import { editableLine, prepareReceipt, receiptAmount } from '~/utils/receipt'

const [DefineAmount, AmountField] = createReusableTemplate()
const scanning = ref(false)
const receipt = ref<ReceiptDraft | null>(null)
function scan(enabled: boolean) {
  scanning.value = enabled
  receipt.value = null
  currency.value = enabled ? '' : profileCurrency.value
  values.amount = ''
}
function recognized(job: ReceiptJob, code: string) {
  receipt.value = { uploadId: job.id, lines: job.draft?.lines.map(row => editableLine(row, code)) ?? [editableLine()], discount: 0, remainder: {} }
  currency.value = code
  values.amount = job.draft?.total ?? ''
}

const props = defineProps<{ initialPerson?: BriefUser }>()
const { locale } = useLocale()

const {
  $auth
} = useNuxtApp()
const {
  state
} = useCurrentUser()
const profileCurrency = computed(() => state.value.user?.currency ?? 'EUR')
const currency = ref(profileCurrency.value)
const manualRate = ref<string | null>(null)
watch(currency, () => {
  manualRate.value = null
})
const values = reactive({
  title: '', description: '', amount: '', payerId: '', participantIds: [] as string[], includePayerInSplit: true
})
const selectedPeople = ref<BriefUser[]>([])
const allocation = computed(() => receipt.value ? prepareReceipt(receipt.value, values.amount, currency.value, selectedPeople.value.map(p => p.id)) : null)
const payer = ref<BriefUser[]>([])
const pending = ref(false)
const error = ref<ApiClientError | null>(null)
const invalid = ref(false)
const uncertain = ref(false)
let generation = 0
let attempt: {
  body: CreateDebtBody
  key: string
} | null = null
const payerOptions = computed(() => {
  const self = state.value.user
  return self && !selectedPeople.value.some(person => person.id === self.id)
    ? [{ id: self.id, name: self.name, isActive: self.isActive }, ...selectedPeople.value]
    : selectedPeople.value
})
const share = computed(() => splitShare(parseMinorUnits(values.amount, currency.value) ?? 0, selectedPeople.value.length))
const errorMessage = computed(() => {
  if (error.value?.code === 'EXCHANGE_RATE_UNAVAILABLE') return 'The exchange rate is unavailable. Enter a rate or try again later.'
  if (uncertain.value) return 'The result is not confirmed. Keep this page open and retry the same expense to check it safely.'
  if (error.value?.code === 'INACTIVE_USER' || error.value?.code === 'INVALID_PARTICIPANT') return 'Someone selected is no longer available. Remove them and check the expense.'
  if (error.value?.code === 'VALIDATION_ERROR') return 'Check the title, amount and selected people.'
  if (error.value?.code === 'IDEMPOTENCY_KEY_REUSED') return 'This expense could not be confirmed. Open your expenses before starting another.'
  return error.value ? 'The expense could not be saved. Check your session and try again.' : null
})
async function submit(): Promise<void> {
  const viewer = state.value.user?.id
  if (!viewer || state.value.status !== 'authenticated' || pending.value) return
  if (scanning.value && !attempt && !allocation.value) return
  if (!attempt) {
    const body = payerOptions.value.some(person => person.id === values.payerId)
      ? debtCommand({ ...values, amount: scanning.value ? moneyInput(receiptAmount(values.amount, currency.value) ?? 0, currency.value) : values.amount, currency: currency.value, participantIds: selectedPeople.value.map(person => person.id).filter(id => id !== values.payerId), includePayerInSplit: selectedPeople.value.some(person => person.id === values.payerId) }, viewer)
      : null
    invalid.value = body === null
    if (!body) return
    attempt = {
      body: { ...body, ...(allocation.value ? { receipt: allocation.value.receipt } : {}), currency: currency.value, ...(manualRate.value ? { manualRate: manualRate.value } : {}) }, key: generateIdempotencyKey()
    }
  }
  const requestGeneration = generation
  pending.value = true
  error.value = null
  try {
    const debt = await $auth.protectedRequest<DebtView>('/v1/debts', {
      method: 'POST', body: attempt.body, headers: {
        'Idempotency-Key': attempt.key
      }
    })
    if (requestGeneration !== generation || state.value.user?.id !== viewer || state.value.status !== 'authenticated') return
    attempt = null
    uncertain.value = false
    await navigateTo('/debts/' + debt.id)
  }
  catch (failure) {
    if (requestGeneration !== generation) return
    error.value = toApiClientError(failure)
    uncertain.value = uncertainDebtResult(error.value)
    if (!uncertain.value) attempt = null
  }
  finally {
    if (requestGeneration === generation) pending.value = false
  }
}
watch(selectedPeople, (selected) => {
  if (values.payerId !== state.value.user?.id && !selected.some(person => person.id === values.payerId)) {
    values.payerId = ''
    payer.value = []
  }
})
watch(payer, (selected) => {
  values.payerId = selected[0]?.id ?? ''
})
onMounted(() => {
  const self = state.value.user
  values.payerId = self?.id ?? ''
  selectedPeople.value = props.initialPerson ? [props.initialPerson] : self ? [{ id: self.id, name: self.name, isActive: self.isActive }] : []
  payer.value = self ? [{ id: self.id, name: self.name, isActive: self.isActive }] : []
})
watch([() => state.value.status, () => state.value.user?.id], () => {
  ++generation
  attempt = null
  uncertain.value = false
  pending.value = false
  error.value = null
  scanning.value = false
  receipt.value = null
  currency.value = profileCurrency.value
  manualRate.value = null
  values.title = ''
  values.description = ''
  values.amount = ''
  values.participantIds = []
  values.payerId = state.value.user?.id ?? ''
  const self = state.value.user
  selectedPeople.value = self ? [{ id: self.id, name: self.name, isActive: self.isActive }] : []
  payer.value = [...selectedPeople.value]
})
onBeforeUnmount(() => {
  ++generation
  attempt = null
})

const { t } = useTranslation()
</script>

<template>
  <div class="stack">
    <DefineAmount>
      <UiField>
        <label for="debt-amount">{{ scanning ? t('Printed total') : currency === 'EUR' ? t('Amount in EUR') : t('Amount in') + ' ' + currency }}</label>
        <UiInput
          id="debt-amount"
          v-model="values.amount"
          :money="!scanning"
          :digits="currencyDigits(currency)"
          type="text"
          inputmode="decimal"
          placeholder="10.01"
          required
          :aria-invalid="invalid && parseMinorUnits(values.amount, currency) === null"
          aria-describedby="amount-help amount-errors"
        />
        <UiText
          v-if="currency"
          id="amount-help"
          variant="help"
        >
          {{ t('Maximum amount') }} · {{ formatMoney(2147483647, currency, locale) }}
        </UiText>
        <FormFieldError
          id="amount-errors"
          :messages="error?.fieldErrors.totalAmount"
        />
      </UiField>
    </DefineAmount>
    <UiCard
      as="form"
      class="stack create-debt-form"
      @submit.prevent="submit"
    >
      <FormErrorSummary
        :message="invalid ? 'Enter a title, a positive amount and at least one participant other than the payer. You must be the payer or a participant.' : errorMessage"
        :request-id="error?.requestId"
      />
      <fieldset
        class="stack"
        :disabled="pending || uncertain"
      >
        <legend class="visually-hidden">
          {{ t('Expense details') }}
        </legend>
        <UiField>
          <label for="debt-title">{{ t('Title') }}</label>
          <UiInput
            id="debt-title"
            v-model="values.title"
            required
            :aria-invalid="invalid && !values.title.trim()"
            aria-describedby="title-errors"
          />
          <FormFieldError
            id="title-errors"
            :messages="error?.fieldErrors.title"
          />
        </UiField>
        <DebtPeoplePicker
          v-model="selectedPeople"
          data-testid="expense-people"
          :label="t('Participants')"
          :disabled="pending || uncertain"
        />
        <DebtPeoplePicker
          v-model="payer"
          :label="t('Who paid?')"
          :disabled="pending || uncertain"
          :choices="payerOptions"
          single
        />
        <UiText variant="help">
          {{ t('Choose yourself or a selected participant as the payer. You must be the payer or a participant.') }}
        </UiText>
        <UiButton
          v-if="!scanning"
          data-testid="scan-receipt"
          variant="secondary"
          @click="scan(true)"
        >
          {{ t('Scan receipt') }}
        </UiButton>
        <template v-else>
          <ReceiptScan
            @ready="recognized"
            @reset="scan(true)"
          />
          <UiButton
            variant="secondary"
            @click="scan(false)"
          >
            {{ t('Enter an ordinary expense') }}
          </UiButton>
        </template>
        <CurrencySelect
          v-model="currency"
          :label="t('Expense currency')"
        />
        <OperationRateField
          v-if="currency"
          v-model="manualRate"
          class="optional-field"
          inverse
          :currency="currency"
          :target="profileCurrency"
        />
        <ReceiptDistribution
          v-if="receipt"
          v-model="receipt"
          :total="values.amount"
          :currency="currency"
          :people="selectedPeople"
        >
          <template #total>
            <AmountField />
          </template>
        </ReceiptDistribution>
        <AmountField v-else />
        <UiText v-if="!scanning && share">
          {{ t('Each share:') }} {{ formatMoney(share, currency, locale) }}. {{ t('Shares round up to the smallest currency unit.') }}
        </UiText>
        <UiField class="optional-field">
          <label for="debt-description">{{ t('Comment') }}</label>
          <UiTextarea
            id="debt-description"
            v-model="values.description"
            rows="3"
          />
        </UiField>
      </fieldset>
      <UiButton
        type="submit"
        :disabled="pending || (scanning && !allocation && !uncertain)"
        :pending="pending"
      >
        {{ pending ? t('Saving expense…') : uncertain ? t('Retry same expense') : t('Create expense') }}
      </UiButton>
    </UiCard>
  </div>
</template>
