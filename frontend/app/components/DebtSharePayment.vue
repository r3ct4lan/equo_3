<script setup lang="ts">
import { RiBankCardLine } from '@remixicon/vue'
import type { ConnectView } from '~/types/connects'
import type { TransferView } from '~/types/finance'
import type { ExpensePayment } from '~/utils/expense-payments'
import type { DialogTarget, FocusTarget } from '~/types/ui'
import { toApiClientError } from '~/utils/api-error'

const props = defineProps<{ shareId?: string, debtId: string, options?: ExpensePayment[] }>()
const emit = defineEmits<{ created: [payment: TransferView], reload: [] }>()
const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const { t } = useTranslation()
const dialog = useTemplateRef<DialogTarget>('dialog')
const trigger = useTemplateRef<FocusTarget>('trigger')
const payment = shallowRef<{ connect: ConnectView, share?: TransferView, expense?: ExpensePayment } | null>(null)
const counterparty = ref(props.options?.[0]?.user.id)
const choice = computed(() => props.options?.find(option => option.user.id === counterparty.value))
const pending = ref(false)
const requestId = ref<string | null>(null)
let generation = 0

async function load(): Promise<void> {
  const viewer = state.value.user?.id
  if (!viewer || state.value.status !== 'authenticated' || pending.value) return
  const current = ++generation
  pending.value = true
  requestId.value = null
  try {
    const expense = choice.value
    const share = props.shareId ? await $auth.protectedRequest<TransferView>('/v1/transfers/' + encodeURIComponent(props.shareId)) : undefined
    if (current !== generation || state.value.user?.id !== viewer) return
    if (share && (share.type !== 'DEBT_SHARE' || share.isDeleted || share.receiver.id !== viewer
      || share.debtReference?.id !== props.debtId || !share.debtReference.isAccessible || (share.remainingAmount ?? 0) <= 0)) return
    const connectId = expense?.connectId ?? share?.connectId
    if (!connectId) return
    const connect = await $auth.protectedRequest<ConnectView>('/v1/connects/' + encodeURIComponent(connectId))
    if (current !== generation || state.value.user?.id !== viewer || !connect.canCreateTransfer || connect.id !== connectId
      || connect.otherUser.id !== (expense?.user.id ?? share?.sender.id)) return
    payment.value = { connect, share, expense }
    await nextTick()
    dialog.value?.focusFirst('#payment-amount')
  }
  catch (failure) {
    if (current === generation) requestId.value = toApiClientError(failure).requestId
  }
  finally {
    if (current === generation) pending.value = false
  }
}

function changeCounterparty(userId: string): void {
  if (pending.value || !userId || userId === counterparty.value) return
  counterparty.value = userId
  payment.value = null
  void load()
}

function open(): void {
  if (!dialog.value || dialog.value.open) return
  dialog.value.showModal()
  if (payment.value) {
    dialog.value.focusFirst('#payment-amount:not(:disabled), button[type="submit"]:not(:disabled)')
  }
  else void load()
}

function close(restoreFocus = true): void {
  ++generation
  dialog.value?.close()
  pending.value = false
  if (restoreFocus) void nextTick(() => trigger.value?.focus())
}

function finish(result?: TransferView): void {
  close(false)
  if (result) emit('created', result)
  else emit('reload')
}

onBeforeUnmount(() => {
  ++generation
})
</script>

<template>
  <div>
    <UiButton
      ref="trigger"
      variant="secondary"
      size="xs"
      class="payment-trigger expense-detail__payment-trigger"
      aria-haspopup="dialog"
      @click="open"
    >
      <RiBankCardLine
        aria-hidden="true"
        focusable="false"
      />
      {{ choice && !choice.outgoing ? t('Record payment') : t('Pay') }}
    </UiButton>
    <UiDialog
      ref="dialog"
      :aria-labelledby="payment ? 'payment-title' : 'expense-payment-title'"
      @cancel.prevent="close()"
    >
      <template #actions>
        <UiButton
          variant="secondary"
          icon="close"
          class="ui-dialog__close"
          :aria-label="t('Close')"
          @click="close()"
        />
      </template>
      <CreateManualTransferForm
        v-if="payment"
        :connect="payment.connect"
        :initial-share="payment.share"
        :expense="payment.expense"
        :counterparties="options"
        @counterparty="changeCounterparty"
        @created="finish"
        @reload="finish()"
      />
      <UiCard
        v-else
        as="div"
        class="stack"
      >
        <UiText
          id="expense-payment-title"
          variant="heading2"
        >
          {{ t('Record a payment') }}
        </UiText>
        <AppLoadingState
          v-if="pending"
          :message="t('Loading expense shares…')"
        />
        <AppErrorState
          v-else
          :title="t('Expense shares could not be loaded.')"
          :message="t('Return to your expenses or try again.')"
          :request-id="requestId"
          retry-label="Try again"
          @retry="load"
        />
        <UiButton
          v-if="!pending && options"
          variant="secondary"
          @click="finish()"
        >
          {{ t('Reload expense') }}
        </UiButton>
      </UiCard>
    </UiDialog>
  </div>
</template>
