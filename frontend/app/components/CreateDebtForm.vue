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
import { expenseSplitOptions, isWeightedSplit, resolveSplit, type ExpenseSplitMethod, type SplitInputs } from '~/utils/expense-split'
import type { ReceiptDraft, ReceiptJob } from '~/types/receipt'
import { editableLine, itemizedAmount, prepareReceipt, receiptAmount, receiptDebtMembers } from '~/utils/receipt'
import { contributionCommand, resolveContributions, type PayerDraft } from '~/utils/expense-payers'

const [DefineAmount, AmountField] = createReusableTemplate()
const [DefinePayer, PayerField] = createReusableTemplate()
const splitMethod = ref<ExpenseSplitMethod | 'items'>('equal')
const byItems = computed(() => splitMethod.value === 'items')
const splitMethodId = useId()
const splitInputs = ref<SplitInputs>({})
const weightedMethod = computed(() => isWeightedSplit(splitMethod.value) ? splitMethod.value : null)
const ordinarySplit = computed(() => {
  const method = weightedMethod.value
  if (!method) return null
  const assigned = resolveSplit(method, parseMinorUnits(amount.value, currency.value), selectedPeople.value.map(person => person.id), splitInputs.value, currency.value, true).values
  if (!assigned || (!contributions.value && !Object.entries(assigned).some(([id, share]) => id !== values.payerId && (share > 0 || id === state.value.user?.id)))) return null
  return { method, values: assigned }
})
const receipt = ref<ReceiptDraft | null>(null)
const receiptPeople = ref<BriefUser[]>([])
const receiptDistribution = useTemplateRef('receiptDistribution')
const manualItems = ref(false)
const receiptBusy = ref(false)
function resetSplitDraft() {
  receipt.value = null
  receiptPeople.value = []
  manualItems.value = false
  receiptBusy.value = false
  values.amount = ''
}
function changeSplitMethod(value: string) {
  if ((value !== 'equal' && value !== 'items' && !isWeightedSplit(value)) || value === splitMethod.value) return
  if (value === 'items' || byItems.value) {
    if (!byItems.value) equalCurrency.value = currency.value
    currency.value = equalCurrency.value || profileCurrency.value
    resetSplitDraft()
  }
  splitMethod.value = value
  splitInputs.value = {}
}
function replaceReceiptUpload() {
  if (manualItems.value && receipt.value) receipt.value.uploadId = null
  else resetSplitDraft()
}
async function addManualItem(uploadId: string | null) {
  if (!byItems.value || receipt.value) return
  manualItems.value = true
  receipt.value = { uploadId, lines: [], discount: 0, remainder: {} }
  await nextTick()
  await receiptDistribution.value?.openNewItem()
}
function attachToManualDraft(uploadId: string) {
  if (!manualItems.value || !receipt.value) return
  if (receipt.value.uploadId === null) values.amount = amount.value
  receipt.value.uploadId = uploadId
}
function recognized(job: ReceiptJob, code: string) {
  if (!byItems.value) return
  if (code) currency.value = code
  if (manualItems.value && receipt.value?.lines.length) return
  manualItems.value = false
  receipt.value = { uploadId: job.id, lines: job.draft?.lines.map(row => editableLine(row, code)) ?? [editableLine()], discount: 0, remainder: {} }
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
const equalCurrency = ref('')
const manualRate = ref<string | null>(null)
watch(currency, () => {
  manualRate.value = null
})
const values = reactive({
  title: '', description: '', amount: '', payerId: '', participantIds: [] as string[], includePayerInSplit: true
})
const automaticAmount = computed(() => receipt.value?.uploadId === null)
const amount = computed({
  get: () => receipt.value?.uploadId === null ? itemizedAmount(receipt.value, currency.value) : values.amount,
  set: (value: string) => { if (!automaticAmount.value) values.amount = value }
})
const selectedPeople = ref<BriefUser[]>([])
const allocation = computed(() => receipt.value ? prepareReceipt(receipt.value, amount.value, currency.value, true) : null)
const payer = ref<BriefUser[]>([])
const contributions = ref<PayerDraft[] | null>(null)
const total = computed(() => byItems.value ? receiptAmount(amount.value, currency.value) : parseMinorUnits(amount.value, currency.value))
const resolved = computed(() => resolveContributions(total.value, contributions.value ?? [], currency.value))
function editPayers() {
  contributions.value = payer.value.map(user => ({ user, input: '' }))
}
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
  if (invalid.value) return contributions.value
    ? 'Enter a title and a positive amount. Choose who shares the expense. Include yourself and at least one other person as payers or participants.'
    : 'Enter a title, a positive amount and at least one participant other than the payer. You must be the payer or a participant.'
  if (error.value?.code === 'EXCHANGE_RATE_UNAVAILABLE') return 'The exchange rate is unavailable. Enter a rate or try again later.'
  if (uncertain.value) return 'The result is not confirmed. Keep this page open and retry the same expense to check it safely.'
  if (error.value?.code === 'INACTIVE_USER' || error.value?.code === 'INVALID_PARTICIPANT') return 'Someone selected is no longer available. Remove them and check the expense.'
  if (error.value?.code === 'VALIDATION_ERROR') return 'Check the title, amount and selected people.'
  if (error.value?.code === 'IDEMPOTENCY_KEY_REUSED') return 'This expense could not be confirmed. Open your expenses before starting another.'
  return error.value ? 'The expense could not be saved. Check your session and try again.' : null
})
function createCommand(viewer: string) {
  const participantIds = selectedPeople.value.map(person => person.id)
  const receiptShares = allocation.value?.shares
  if (contributions.value) {
    return contributionCommand(values, total.value, resolved.value.payers, receiptShares ? Object.keys(receiptShares) : participantIds,
      viewer, ordinarySplit.value?.values, !!receiptShares)
  }
  if (!byItems.value && !payerOptions.value.some(person => person.id === values.payerId)) return null
  const split = receiptShares
    ? receiptDebtMembers(receiptShares, values.payerId, viewer)
    : { participantIds, includePayerInSplit: participantIds.includes(values.payerId) }
  const submittedAmount = byItems.value ? moneyInput(total.value ?? 0, currency.value) : amount.value
  return debtCommand({ ...values, ...split, amount: submittedAmount, currency: currency.value }, viewer)
}
async function submit(): Promise<void> {
  const viewer = state.value.user?.id
  if (!viewer || state.value.status !== 'authenticated' || pending.value) return
  if (!attempt && ((byItems.value && (receiptBusy.value || !allocation.value)) || (weightedMethod.value && !ordinarySplit.value))) return
  if (!attempt) {
    const body = createCommand(viewer)
    invalid.value = body === null
    if (!body) return
    attempt = {
      body: { ...body, ...(allocation.value ? { receipt: allocation.value.receipt } : {}), ...(ordinarySplit.value ? { split: ordinarySplit.value } : {}), currency: currency.value, ...(manualRate.value ? { manualRate: manualRate.value } : {}) }, key: generateIdempotencyKey()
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
watch([byItems, selectedPeople], ([items, selected]) => {
  if (!items && values.payerId !== state.value.user?.id && !selected.some(person => person.id === values.payerId)) {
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
  splitMethod.value = 'equal'
  splitInputs.value = {}
  resetSplitDraft()
  equalCurrency.value = ''
  currency.value = profileCurrency.value
  manualRate.value = null
  values.title = ''
  values.description = ''
  contributions.value = null
  invalid.value = false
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
    <DefinePayer>
      <ExpensePayerFields
        v-if="contributions"
        v-model="contributions"
        :result="resolved"
        :currency="currency"
        :disabled="pending || uncertain"
      />
      <template v-else>
        <DebtPeoplePicker
          v-model="payer"
          :label="t('Who paid?')"
          :disabled="pending || uncertain"
          :choices="byItems ? undefined : payerOptions"
          single
        />
        <UiButton
          variant="link"
          data-testid="edit-payers"
          class="h-auto whitespace-normal"
          :disabled="pending || uncertain"
          @click="editPayers"
        >
          {{ t('Add or change payers') }}
        </UiButton>
      </template>
    </DefinePayer>
    <DefineAmount>
      <CurrencySelect
        v-model="currency"
        :label="t('Expense currency')"
      >
        <template #amount>
          <UiInput
            id="debt-amount"
            v-model="amount"
            :money="!byItems"
            :digits="currencyDigits(currency)"
            inputmode="decimal"
            :placeholder="t('Amount')"
            :aria-label="t('Amount')"
            :readonly="automaticAmount"
            required
            :aria-invalid="invalid && parseMinorUnits(amount, currency) === null"
            aria-describedby="amount-errors"
          />
        </template>
        <FormFieldError
          id="amount-errors"
          :messages="error?.fieldErrors.totalAmount"
        />
        <OperationRateField
          v-if="currency"
          v-model="manualRate"
          class="optional-field"
          inverse
          align-end
          :currency="currency"
          :target="profileCurrency"
        />
      </CurrencySelect>
      <PayerField v-if="byItems" />
    </DefineAmount>
    <UiCard
      as="form"
      class="stack create-debt-form"
      @submit.prevent="submit"
    >
      <FormErrorSummary
        :message="errorMessage"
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
          <UiInput
            id="debt-title"
            v-model="values.title"
            required
            :aria-invalid="invalid && !values.title.trim()"
            aria-describedby="title-errors"
            :placeholder="t('Title')"
            :aria-label="t('Title')"
          />
          <FormFieldError
            id="title-errors"
            :messages="error?.fieldErrors.title"
          />
        </UiField>
        <UiField>
          <label :for="splitMethodId">{{ t('Split method') }}</label>
          <UiSelect
            :id="splitMethodId"
            :model-value="splitMethod"
            :label="t('Split method')"
            :options="[...expenseSplitOptions.map(option => ({ value: option.value, label: t(option.label) })), { value: 'items', label: t('Itemize') }]"
            :disabled="pending || uncertain"
            @update:model-value="changeSplitMethod"
          />
        </UiField>
        <AmountField v-if="!byItems" />
        <ExpenseSplitFields
          v-if="!byItems"
          v-model="splitInputs"
          v-model:people="selectedPeople"
          data-testid="expense-people"
          :method="weightedMethod"
          :total="parseMinorUnits(amount, currency)"
          :currency="currency"
          autofill
          :label="t('Participants')"
          :disabled="pending || uncertain"
        />
        <PayerField v-if="!byItems" />
        <ReceiptScan
          v-if="byItems"
          v-model:busy="receiptBusy"
          :show-add-item="!receipt"
          @uploaded="attachToManualDraft"
          @ready="recognized"
          @manual="addManualItem"
          @reset="replaceReceiptUpload"
        />
        <ReceiptDistribution
          v-if="receipt"
          ref="receiptDistribution"
          v-model="receipt"
          v-model:people="receiptPeople"
          :total="amount"
          :currency="currency"
        >
          <template #total>
            <AmountField />
          </template>
        </ReceiptDistribution>
        <AmountField v-else-if="byItems" />
        <UiText v-if="!byItems && !weightedMethod && share">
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
        :disabled="pending || (!uncertain && ((byItems && (receiptBusy || !allocation)) || (!!weightedMethod && !ordinarySplit) || (!!contributions && !resolved.payers)))"
        :pending="pending"
      >
        {{ pending ? t('Saving expense…') : uncertain ? t('Retry same expense') : t('Create expense') }}
      </UiButton>
    </UiCard>
  </div>
</template>
