<script setup lang="ts">
import { formatDateTime } from '~/utils/locale'
import type { TransferView } from '~/types/finance'
import { formatMoney } from '~/utils/money'

const { locale } = useLocale()
const { state } = useCurrentUser()
const viewerId = computed(() => state.value.user?.id)

const props = defineProps<{ connectId: string }>()
const { items, pending, loaded, cursor, error, load } = useFinancialList<TransferView>(() => '/v1/connects/' + encodeURIComponent(props.connectId) + '/transfers')

const { t, personLabel } = useTranslation()
const list = useTemplateRef<HTMLUListElement>('list')

async function showMore(event: MouseEvent): Promise<void> {
  const firstNewIndex = items.value.length
  const trigger = event.currentTarget as HTMLElement
  await load(true)
  if (event.detail !== 0) return
  await nextTick()
  if (document.activeElement !== trigger && document.activeElement !== document.body) return
  const nextOperation = list.value?.children[firstNewIndex]?.querySelector<HTMLElement>('.transfer-history__operation')
  const focusTarget = nextOperation ?? trigger
  focusTarget.focus()
}
</script>

<template>
  <section
    class="stack"
    aria-labelledby="history-title"
  >
    <UiText
      id="history-title"
      variant="heading2"
    >
      {{ t('Operations') }}
    </UiText>
    <AppLoadingState
      v-if="pending && !items.length"
      :message="t('Loading operations…')"
    />
    <AppEmptyState
      v-if="loaded && !items.length"
      :title="t('No operations yet')"
      :message="t('Expense shares and payments will appear here.')"
    />
    <ul
      v-if="items.length"
      ref="list"
      class="transfer-history__list"
    >
      <UiCard
        v-for="transfer in items"
        :key="transfer.id"
        as="li"
        class="transfer-history__item"
      >
        <div class="transfer-history__details">
          <UiLink
            class="transfer-history__operation"
            :to="'/transfers/' + transfer.id"
            :aria-label="t(transfer.type === 'DEBT_SHARE' ? 'Expense share' : 'Payment') + ' · ' + formatMoney(transfer.amount, transfer.currency, locale)"
          >
            {{ t(transfer.type === 'DEBT_SHARE' ? 'Expense share' : 'Payment') }}
          </UiLink>
          <UiText>{{ personLabel(transfer.sender) }} → {{ personLabel(transfer.receiver) }}</UiText>
          <UiLink
            v-if="transfer.debtReference?.isAccessible"
            class="transfer-history__related"
            :to="'/debts/' + transfer.debtReference.id"
          >
            {{ transfer.debtReference.title }}{{ transfer.debtReference.isDeleted ? t(' (removed)') : '' }}
          </UiLink>
          <UiText v-else-if="transfer.debtReference">
            {{ t('Related expense unavailable') }}
          </UiText>
        </div>
        <div class="transfer-history__figures">
          <strong
            :class="{
              'transfer-history__amount--outgoing': transfer.sender.id === viewerId,
              'transfer-history__amount--incoming': transfer.receiver.id === viewerId
            }"
          >{{ formatMoney(transfer.amount, transfer.currency, locale) }}</strong>
          <time :datetime="transfer.createdAt">{{ formatDateTime(new Date(transfer.createdAt), locale) }}</time>
        </div>
        <UiNotice
          v-if="transfer.isDeleted"
          tone="warning"
        >
          {{ t('Removed') }}
        </UiNotice>
      </UiCard>
    </ul>
    <UiButton
      v-if="cursor"
      variant="secondary"
      :pending="pending"
      :pending-label="t('Loading operations…')"
      @click="showMore"
    >
      {{ t('Show more') }}
    </UiButton>
    <AppErrorState
      v-if="error"
      :title="t('Operations could not be loaded')"
      :message="t('Try again to load the history.')"
      :request-id="error.requestId"
    />
    <UiButton
      v-if="error"
      variant="secondary"
      :disabled="pending"
      @click="load(items.length
        > 0)"
    >
      {{ t('Try again') }}
    </UiButton>
  </section>
</template>
