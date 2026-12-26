<script setup lang="ts">
import type { BriefUser } from '~/types/finance'
import type { ReceiptDraft } from '~/types/receipt'
import { prepareReceipt, receiptDifference } from '~/utils/receipt'
import { formatMoney } from '~/utils/money'

const props = defineProps<{ currency: string, total: string, debtId?: string, savedShares?: Record<string, number> }>()
const draft = defineModel<ReceiptDraft>({ required: true })
const people = defineModel<BriefUser[]>('people', { required: true })
const editor = useTemplateRef('editor')
defineExpose({ openNewItem: () => editor.value?.openNewItem() })
const { t, personLabel } = useTranslation()
const { locale } = useLocale()
const gap = computed(() => receiptDifference(draft.value, props.total, props.currency))
const preview = computed(() => prepareReceipt(draft.value, props.total, props.currency, !props.debtId))
const recipients = computed(() => people.value.filter(person => Object.hasOwn(preview.value?.shares ?? {}, person.id)))
function withoutRecipient<T>(assignments: Record<string, T>, id: string): Record<string, T> {
  return Object.fromEntries(Object.entries(assignments).filter(([user]) => user !== id))
}
function removeRecipient(id: string) {
  for (const row of draft.value.lines) {
    if (!Object.hasOwn(row.assignments, id)) continue
    row.assignments = withoutRecipient(row.assignments, id)
    if (row.mergedSeats) row.mergedSeats = withoutRecipient(row.mergedSeats, id)
    if (row.mergedSeats && !Object.keys(row.mergedSeats).length) delete row.mergedSeats
  }
  if (Object.hasOwn(draft.value.remainder, id)) {
    draft.value.remainder = withoutRecipient(draft.value.remainder, id)
    if (draft.value.remainderSeats) draft.value.remainderSeats = withoutRecipient(draft.value.remainderSeats, id)
    if (draft.value.remainderSeats && !Object.keys(draft.value.remainderSeats).length) delete draft.value.remainderSeats
  }
}
</script>

<template>
  <div class="stack">
    <ReceiptEditor
      ref="editor"
      v-model="draft"
      v-model:people="people"
      :total="total"
      :currency="currency"
      :debt-id="debtId"
    >
      <template #total>
        <slot name="total" />
      </template>
    </ReceiptEditor>
    <ReceiptAssignees
      v-if="gap !== null && gap > 0"
      v-model="draft.remainder"
      v-model:method="draft.remainderMethod"
      v-model:people="people"
      :amount="gap"
      :currency="currency"
      :label="t('Unnamed item') + ' · ' + formatMoney(gap, currency, locale)"
      :debt-id="debtId"
      quantity="1"
      :review="draft.remainderReview"
      @confirm="draft.remainderReview = false; delete draft.remainderSeats"
    />
    <template v-if="preview">
      <div
        v-for="person in recipients"
        :key="person.id"
        class="receipt-recipient"
      >
        <UiText>
          {{ personLabel(person) }} · {{ formatMoney((savedShares ?? preview.shares)[person.id] ?? 0, currency, locale) }}
        </UiText>
        <UiButton
          v-if="debtId"
          variant="link"
          size="icon-sm"
          icon="close"
          :aria-label="t('Remove {name} from all items').replace('{name}', personLabel(person))"
          @click="removeRecipient(person.id)"
        />
      </div>
    </template>
    <UiText
      v-else
      variant="help"
    >
      {{ t('Check the currency, total and assignments for every item.') }}
    </UiText>
  </div>
</template>
