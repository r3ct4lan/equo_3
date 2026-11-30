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
const { t } = useTranslation()
const { locale } = useLocale()
const gap = computed(() => receiptDifference(draft.value, props.total, props.currency))
const preview = computed(() => prepareReceipt(draft.value, props.total, props.currency))
const recipients = computed(() => people.value.filter(person => Object.hasOwn(preview.value?.shares ?? {}, person.id)))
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
      v-model:people="people"
      :label="t('Unnamed item') + ' · ' + formatMoney(gap, currency, locale)"
      :debt-id="debtId"
      quantity="1"
      :review="draft.remainderReview"
      @confirm="draft.remainderReview = false; delete draft.remainderSeats"
    />
    <template v-if="preview">
      <UiText
        v-for="person in recipients"
        :key="person.id"
      >
        {{ person.name }} · {{ formatMoney((savedShares ?? preview.shares)[person.id] ?? 0, currency, locale) }}
      </UiText>
    </template>
    <UiText
      v-else
      variant="help"
    >
      {{ t('Check the currency, total and assignments for every item.') }}
    </UiText>
  </div>
</template>
