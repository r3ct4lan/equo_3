<script setup lang="ts">
import { RiPencilLine } from '@remixicon/vue'
import { formatDateTime, formatPeople } from '~/utils/locale'
import type { DebtView, TransferView } from '~/types/finance'
import { formatMoney } from '~/utils/money'
import { validDebtEtag } from '~/utils/debt-update'
import { expensePayments } from '~/utils/expense-payments'

const { locale } = useLocale()

definePageMeta({ middleware: 'auth' })
useHead({ title: 'Expense · Equo' })
const route = useRoute()
const { state } = useCurrentUser()
const { item: debt, etag, pending, error, load } = useFinancialDetail<DebtView>(() => '/v1/debts/' + encodeURIComponent(String(route.params.id)))

const { t, personLabel } = useTranslation()
const paymentRecorded = ref<TransferView | null>(null)
const paymentOptions = computed(() => debt.value ? expensePayments(debt.value, state.value.user?.id ?? '') : [])
const names = computed(() => new Map([...(debt.value?.participants ?? []), ...(debt.value?.payers ?? [])].map(row => [row.user.id, personLabel(row.user)])))

watch(() => [route.params.id, state.value.user?.id], () => {
  paymentRecorded.value = null
})

async function refreshAfterPayment(payment: TransferView): Promise<void> {
  paymentRecorded.value = payment
  await load()
  await nextTick()
  const target = document.getElementById('expense-obligations') ?? document.getElementById('expense-participants')
  target?.focus()
}
const receiptRemainder = computed(() => {
  const receipt = debt.value?.receipt
  if (!receipt || !debt.value) return 0
  return debt.value.totalAmount - receipt.lines.reduce((sum, line) => sum + line.amount, 0)
})
</script>

<template>
  <section
    class="expense-detail"
    aria-labelledby="debt-title"
  >
    <AppDetailBack to="/debts">
      {{ t('Your expenses') }}
    </AppDetailBack>

    <header class="expense-detail__header">
      <div>
        <UiText
          id="debt-title"
          variant="heading2"
          as="h1"
          class="expense-detail__title"
        >
          {{ debt?.title ?? t('Expense') }}
        </UiText>
        <UiText
          v-if="debt && state.status === 'authenticated'"
          variant="caption"
          class="expense-detail__support"
        >
          <time :datetime="debt.createdAt">{{ formatDateTime(new Date(debt.createdAt), locale) }}</time>
        </UiText>
      </div>
      <div
        v-if="debt && state.status === 'authenticated' && !debt.isDeleted && debt.createdBy.id === state.user?.id && (debt.canEdit || (debt.canDelete && etag && validDebtEtag(etag)))"
        class="expense-detail__actions"
      >
        <UiButton
          v-if="debt.canEdit"
          variant="secondary"
          size="icon"
          :aria-label="t('Edit expense')"
          :title="t('Edit expense')"
          :to="'/debts/' + debt.id + '/edit'"
        >
          <RiPencilLine
            aria-hidden="true"
            focusable="false"
          />
        </UiButton>
        <DeleteDebtForm
          v-if="debt.canDelete && etag && validDebtEtag(etag)"
          :debt-id="debt.id"
          :etag="etag"
          @removed="navigateTo('/debts')"
          @reload="load"
        />
      </div>
    </header>

    <UiText
      v-if="paymentRecorded"
      role="status"
    >
      {{ t('Payment recorded.') }}
    </UiText>
    <UiLink
      v-if="paymentRecorded?.relatedDebtId"
      :to="'/transfers/' + paymentRecorded.id"
    >
      {{ t('View payment') }}
    </UiLink>
    <AppLoadingState
      v-if="pending || state.status === 'unknown'"
      :message="t('Loading expense…')"
    />

    <template v-if="debt && state.status === 'authenticated'">
      <UiNotice
        v-if="debt.isDeleted"
        tone="warning"
      >
        {{ t('Removed expense · the saved participant list is shown below.') }}
      </UiNotice>
      <UiCard
        as="div"
        class="expense-detail__summary"
      >
        <div>
          <UiText
            variant="amount"
            class="expense-detail__total"
          >
            {{ formatMoney(debt.totalAmount, debt.currency, locale) }}
          </UiText>
          <UiText
            v-if="debt.viewerCurrency !== debt.currency && debt.equivalentAmount != null"
            variant="caption"
            class="expense-detail__support"
          >
            ≈ {{ formatMoney(debt.equivalentAmount, debt.viewerCurrency, locale) }}
          </UiText>
        </div>
        <UiText
          v-if="debt.description"
          class="expense-detail__description"
        >
          {{ debt.description }}
        </UiText>
        <UiDescriptionList class="expense-detail__metadata sm:grid-cols-3">
          <div>
            <dt>{{ t('Paid by') }}</dt>
            <dd v-if="debt.payers">
              <div
                v-for="payer in debt.payers"
                :key="payer.user.id"
                class="wrap-anywhere"
              >
                {{ personLabel(payer.user) }}{{ payer.user.isActive ? '' : t(' (inactive)') }} · {{ formatMoney(payer.amount, debt.currency, locale) }}
              </div>
            </dd>
            <dd v-else>
              {{ personLabel(debt.payer) }}{{ debt.payer.isActive ? '' : t(' (inactive)') }}
            </dd>
          </div>
          <div>
            <dt>{{ t('Recorded by') }}</dt>
            <dd>{{ debt.createdBy.name }}{{ debt.createdBy.isActive ? '' : t(' (inactive)') }}</dd>
          </div>
          <div>
            <dt>{{ t('Split') }}</dt>
            <dd>{{ formatPeople(debt.participantCount, locale) }} · {{ debt.shareAmount === null ? t('Different share amounts') : formatMoney(debt.shareAmount, debt.currency, locale) + ' ' + t('each') }}</dd>
          </div>
        </UiDescriptionList>
        <section
          v-if="debt.obligations && !debt.isDeleted"
          data-testid="expense-obligations"
          aria-labelledby="expense-obligations"
        >
          <UiText
            id="expense-obligations"
            variant="heading3"
            as="h2"
            class="expense-detail__participants-title"
            tabindex="-1"
          >
            {{ t('Who owes whom') }}
          </UiText>
          <ul
            v-if="debt.obligations.length"
            class="expense-detail__list"
            role="list"
          >
            <li
              v-for="row in debt.obligations"
              :key="row.debtorId + ':' + row.creditorId"
              class="expense-detail__row"
            >
              <div class="expense-detail__line expense-detail__participant-line wrap-anywhere">
                <div class="expense-detail__name">
                  {{ names.get(row.debtorId) }} → {{ names.get(row.creditorId) }}
                </div>
                <strong class="expense-detail__money">
                  <UiLink
                    v-if="row.transferId"
                    :to="'/transfers/' + row.transferId"
                    :aria-label="names.get(row.debtorId) + ' → ' + names.get(row.creditorId) + ' · ' + formatMoney(row.remainingAmount, debt.currency, locale)"
                  >
                    {{ formatMoney(row.remainingAmount, debt.currency, locale) }}
                  </UiLink>
                  <template v-else>
                    {{ formatMoney(row.remainingAmount, debt.currency, locale) }}
                  </template>
                </strong>
              </div>
              <UiText
                v-if="row.remainingAmount !== row.amount"
                variant="caption"
                class="expense-detail__support"
              >
                {{ t('Credited') }} · {{ formatMoney(row.amount - row.remainingAmount, debt.currency, locale) }}
              </UiText>
            </li>
          </ul>
          <UiText v-if="!debt.obligations.some(row => row.remainingAmount)">
            {{ t('This expense is settled.') }}
          </UiText>
          <DebtSharePayment
            v-if="paymentOptions.length"
            class="expense-detail__notes"
            :options="paymentOptions"
            :debt-id="debt.id"
            @created="refreshAfterPayment"
            @reload="load"
          />
        </section>
        <section aria-labelledby="expense-participants">
          <UiText
            id="expense-participants"
            variant="heading3"
            as="h2"
            class="expense-detail__participants-title"
            tabindex="-1"
          >
            {{ t('Participants') }}
          </UiText>
          <ul
            class="expense-detail__list"
            role="list"
          >
            <li
              v-for="participant in debt.participants"
              :key="participant.debtParticipantId"
              class="expense-detail__row"
            >
              <div class="expense-detail__line expense-detail__participant-line">
                <div>
                  <div class="expense-detail__name">
                    <UiLink
                      v-if="participant.user.id === state.user?.id && participant.transferId"
                      class="expense-detail__link"
                      :to="'/transfers/' + participant.transferId"
                    >
                      {{ personLabel(participant.user) }}{{ t(' (you)') }}
                    </UiLink>
                    <UiLink
                      v-else-if="participant.user.id !== state.user?.id && participant.connectId"
                      class="expense-detail__link"
                      :to="'/connects/' + participant.connectId"
                    >
                      {{ personLabel(participant.user) }}
                    </UiLink>
                    <span v-else>{{ personLabel(participant.user) }}{{ participant.user.id === state.user?.id ? t(' (you)') : '' }}</span>
                  </div>
                  <ul
                    v-if="participant.isPayer || participant.isAuthor || !participant.user.isActive"
                    class="expense-detail__roles expense-detail__support"
                    role="list"
                  >
                    <li v-if="participant.isPayer">
                      {{ t('payer') }}
                    </li>
                    <li v-if="participant.isAuthor">
                      {{ t('author') }}
                    </li>
                    <li v-if="!participant.user.isActive">
                      {{ t('inactive') }}
                    </li>
                  </ul>
                  <UiText
                    v-if="!debt.obligations && participant.remainingAmount != null && participant.remainingAmount !== participant.shareAmount && !debt.isDeleted"
                    variant="caption"
                    class="expense-detail__support"
                  >
                    {{ t('Remaining share') }} {{ formatMoney(participant.remainingAmount, debt.currency, locale) }}
                  </UiText>
                </div>
                <div class="expense-detail__participant-amount">
                  <DebtSharePayment
                    v-if="!debt.obligations && !debt.isDeleted && debt.payer.isActive && !participant.isPayer && participant.user.id === state.user?.id && (participant.remainingAmount ?? 0) > 0 && participant.transferId"
                    :key="participant.transferId"
                    :share-id="participant.transferId"
                    :debt-id="debt.id"
                    @created="refreshAfterPayment"
                    @reload="load"
                  />
                  <div class="expense-detail__money">
                    <strong>{{ formatMoney(participant.shareAmount, debt.currency, locale) }}</strong>
                    <UiText
                      v-if="debt.viewerCurrency !== debt.currency && participant.equivalentAmount != null"
                      variant="caption"
                      class="expense-detail__support"
                    >
                      ≈ {{ formatMoney(participant.equivalentAmount, debt.viewerCurrency, locale) }}
                    </UiText>
                  </div>
                </div>
              </div>
            </li>
          </ul>
          <div class="expense-detail__notes">
            <UiText
              v-if="!debt.payers && !debt.includePayerInSplit"
              variant="help"
              class="expense-detail__support"
            >
              {{ t('The payer is excluded from the split.') }}
            </UiText>
            <UiText
              variant="help"
              class="expense-detail__support"
            >
              {{ t('Shares round up to the smallest currency unit.') }}
            </UiText>
          </div>
        </section>
      </UiCard>

      <section
        v-if="debt.receipt"
        aria-labelledby="expense-items"
      >
        <UiText
          id="expense-items"
          variant="heading2"
        >
          {{ debt.receipt.uploadId ? t('Receipt items') : t('Items') }}
        </UiText>
        <ul
          v-if="debt.receipt.lines.length || receiptRemainder > 0 || debt.receipt.discount"
          class="expense-detail__list"
          role="list"
        >
          <li
            v-for="(line, index) in debt.receipt.lines"
            :key="index"
            class="expense-detail__row"
          >
            <div class="expense-detail__line">
              <div>
                <div class="expense-detail__name">
                  {{ line.name || t('Unnamed item') }}
                </div>
                <UiText
                  variant="caption"
                  class="expense-detail__support"
                >
                  {{ t('Quantity') }}: {{ line.quantity }}
                </UiText>
              </div>
              <strong class="expense-detail__money">{{ formatMoney(line.amount, debt.currency, locale) }}</strong>
            </div>
            <UiText
              variant="caption"
              class="expense-detail__support"
            >
              <template
                v-for="(participant, assignmentIndex) in debt.participants.filter(p => Object.hasOwn(line.assignments, p.user.id))"
                :key="participant.user.id"
              >
                {{ assignmentIndex ? ' · ' : '' }}{{ personLabel(participant.user) }} {{ line.method ? '' : line.assignments[participant.user.id] ?? '' }}
              </template>
            </UiText>
          </li>
          <li
            v-if="receiptRemainder > 0"
            class="expense-detail__row expense-detail__line"
          >
            <span>{{ t('Unnamed item') }}</span>
            <strong class="expense-detail__money">{{ formatMoney(receiptRemainder, debt.currency, locale) }}</strong>
          </li>
          <li
            v-if="debt.receipt.discount"
            class="expense-detail__row expense-detail__line"
          >
            <span>{{ t('Discount') }}</span>
            <strong class="expense-detail__money">{{ formatMoney(debt.receipt.discount, debt.currency, locale) }}</strong>
          </li>
        </ul>
        <ReceiptPhotos
          v-if="debt.receipt.photos.length"
          class="expense-detail__photos"
          :debt="debt"
          :etag="etag"
          removable
          @reload="load"
        />
      </section>
    </template>

    <AppErrorState
      v-if="error"
      :title="error.code === 'DEBT_NOT_AVAILABLE' ? 'Expense unavailable' : 'Expense could not be loaded'"
      :message="t('Return to your expenses or try again.')"
      :request-id="error.requestId"
    />
    <div v-if="error && (error.status === null || error.status >= 500)">
      <UiButton
        variant="secondary"
        @click="load()"
      >
        {{ t('Try again') }}
      </UiButton>
    </div>
  </section>
</template>
