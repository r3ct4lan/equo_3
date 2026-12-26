<script setup lang="ts">
import type { ReceiptDraft, EditableLine } from '~/types/receipt'
import type { BriefUser } from '~/types/finance'
import type { DialogTarget } from '~/types/ui'
import { editableLine, fillMissingPriceField, itemPriceError, receiptAmount, receiptDifference } from '~/utils/receipt'
import { formatMoney } from '~/utils/money'

const props = defineProps<{ currency: string, total: string, debtId?: string }>()
const draft = defineModel<ReceiptDraft>({ required: true })
const people = defineModel<BriefUser[]>('people', { required: true })
const { t, personLabel } = useTranslation()
const { locale } = useLocale()
const difference = computed(() => receiptDifference(draft.value, props.total, props.currency))
watch(difference, (amount) => {
  if (amount !== -draft.value.discount) draft.value.discount = 0
  if (amount !== null && amount <= 0) {
    draft.value.remainder = {}
    delete draft.value.remainderMethod
    delete draft.value.remainderSeats
  }
})
type ItemDialogMode = 'new' | 'details' | 'participants'
const editing = ref<{ mode: ItemDialogMode, line: EditableLine } | null>(null)
const showPriceError = ref(false)
const priceError = computed(() => showPriceError.value && editing.value && editing.value.mode !== 'participants'
  ? itemPriceError(editing.value.line, props.currency)
  : null)
const dialog = useTemplateRef<DialogTarget>('itemDialog')
const addItemButton = useTemplateRef<{ $el: HTMLButtonElement }>('addItemButton')
const headingId = useId()
const priceErrorId = useId()
const pluralRules = computed(() => new Intl.PluralRules(locale.value))

function title(row: EditableLine, index: number): string {
  return row.name || `${t('Item')} ${index + 1}`
}

function lineTotal(row: EditableLine): string {
  const amount = receiptAmount(row.amount, props.currency)
  return amount === null ? row.amount || '—' : formatMoney(amount, props.currency, locale.value)
}

function participants(row: EditableLine): string {
  const names = people.value.filter(person => Object.hasOwn(row.assignments, person.id)).map(personLabel)
  if (!names.length) return t('Choose people')
  if (names.length <= 2) return names.join(', ')
  const category = pluralRules.value.select(names.length)
  const label = category === 'one' ? '{count} participant' : category === 'few' ? '{count} participants (few)' : '{count} participants'
  return t(label).replace('{count}', String(names.length))
}

async function open(row: EditableLine, mode: ItemDialogMode): Promise<void> {
  editing.value = { mode, line: { ...row, assignments: { ...row.assignments } } }
  showPriceError.value = false
  fillMissingPrice()
  await nextTick()
  dialog.value?.showModal()
  dialog.value?.focusFirst(mode === 'participants' ? 'h2' : 'input')
}

function openNewItem(): Promise<void> {
  addItemButton.value?.$el.focus()
  return open(editableLine(), 'new')
}

defineExpose({ openNewItem })

function close(): void {
  dialog.value?.close()
  editing.value = null
}

function fillMissingPrice(): void {
  if (editing.value && editing.value.mode !== 'participants') fillMissingPriceField(editing.value.line, props.currency)
}

function save(): void {
  const current = editing.value
  if (!current) return
  const { mode, line } = current
  const row = draft.value.lines.find(row => row.key === line.key)
  if (mode !== 'participants') {
    fillMissingPrice()
    if (itemPriceError(line, props.currency)) {
      showPriceError.value = true
      return
    }
    if (mode === 'new') draft.value.lines.push(line)
    else if (row) {
      const { name, quantity, unitPrice, amount } = line
      Object.assign(row, { name, quantity, unitPrice, amount })
    }
  }
  else if (row) {
    const entries = Object.entries(line.assignments)
    if (row.review || row.method !== line.method || Object.keys(row.assignments).length !== entries.length || entries.some(([id, quantity]) => row.assignments[id] !== quantity)) {
      row.assignments = Object.fromEntries(entries)
      row.method = line.method
      row.review = false
      delete row.mergedSeats
    }
  }
  close()
}
</script>

<template>
  <div class="stack">
    <ul
      v-if="draft.lines.length"
      class="receipt-items"
    >
      <li
        v-for="(row, index) in draft.lines"
        :key="row.key"
        class="receipt-item"
        data-testid="receipt-item"
      >
        <UiButton
          class="receipt-item__details"
          variant="link"
          data-testid="receipt-item-details"
          aria-haspopup="dialog"
          @click="open(row, 'details')"
        >
          <span>{{ title(row, index) }}</span>
          <span class="receipt-item__total">{{ lineTotal(row) }}</span>
        </UiButton>
        <UiButton
          class="receipt-item__participants"
          variant="secondary"
          data-testid="receipt-item-participants"
          aria-haspopup="dialog"
          :aria-label="`${t('Item participants')} · ${title(row, index)} · ${participants(row)}`"
          @click="open(row, 'participants')"
        >
          <span>{{ participants(row) }}</span>
          <span
            v-if="row.review"
            class="receipt-item__review"
          >{{ t('Review participants') }}</span>
        </UiButton>
        <UiButton
          variant="link"
          size="icon-sm"
          icon="close"
          :aria-label="`${t('Remove item')} · ${title(row, index)}`"
          @click="draft.lines.splice(index, 1)"
        />
      </li>
    </ul>
    <UiButton
      ref="addItemButton"
      variant="secondary"
      aria-haspopup="dialog"
      @click="openNewItem"
    >
      {{ t('Add item') }}
    </UiButton>
    <slot name="total" />
    <UiText v-if="difference !== null && difference > 0">
      {{ t('Unnamed item') }} · {{ formatMoney(difference, currency, locale) }}
    </UiText>
    <template v-if="difference !== null && difference < 0">
      <UiText>{{ t(draft.uploadId ? 'Items exceed the printed total by' : 'Items exceed the total by') }} {{ formatMoney(-difference, currency, locale) }}</UiText>
      <UiButton
        variant="secondary"
        :disabled="draft.discount === -difference"
        @click="draft.discount = -difference"
      >
        {{ t(draft.discount === -difference ? 'Discount confirmed' : 'Confirm discount') }}
      </UiButton>
    </template>
    <Teleport to="body">
      <UiDialog
        v-if="editing"
        ref="itemDialog"
        class="ui-dialog--confirm receipt-item-dialog stack"
        :aria-labelledby="headingId"
        :aria-describedby="priceError ? priceErrorId : undefined"
        @cancel.prevent="close"
      >
        <UiText
          :id="headingId"
          variant="heading2"
          tabindex="-1"
        >
          {{ t(editing.mode === 'participants' ? 'Item participants' : 'Edit item') }}
        </UiText>
        <template v-if="editing.mode !== 'participants'">
          <UiField>
            <label :for="'name-' + editing.line.key">{{ t('Item name') }}</label>
            <UiInput
              :id="'name-' + editing.line.key"
              v-model="editing.line.name"
              maxlength="500"
            />
          </UiField>
          <UiField>
            <label :for="'qty-' + editing.line.key">{{ t('Quantity') }}</label>
            <UiInput
              :id="'qty-' + editing.line.key"
              v-model="editing.line.quantity"
              inputmode="decimal"
              @blur="fillMissingPrice"
            />
          </UiField>
          <UiField>
            <label :for="'price-' + editing.line.key">{{ t('Unit price') }}</label>
            <UiInput
              :id="'price-' + editing.line.key"
              v-model="editing.line.unitPrice"
              inputmode="decimal"
              @blur="fillMissingPrice"
            />
          </UiField>
          <UiField>
            <label :for="'amount-' + editing.line.key">{{ t('Line total') }}</label>
            <UiInput
              :id="'amount-' + editing.line.key"
              v-model="editing.line.amount"
              inputmode="decimal"
              @blur="fillMissingPrice"
            />
          </UiField>
          <UiText
            v-if="priceError"
            :id="priceErrorId"
            class="field-errors"
            role="alert"
          >
            {{ t(priceError === 'mismatch' ? 'Line total must equal quantity × unit price.' : 'Enter a valid quantity, unit price and line total.') }}
          </UiText>
        </template>
        <ReceiptAssignees
          v-else
          v-model="editing.line.assignments"
          v-model:method="editing.line.method"
          v-model:people="people"
          :amount="receiptAmount(editing.line.amount, currency)"
          :currency="currency"
          :quantity="editing.line.quantity"
          :label="t('Participants')"
          :debt-id="debtId"
        />
        <div class="form-actions">
          <UiButton
            variant="secondary"
            @click="close"
          >
            {{ t('Cancel') }}
          </UiButton>
          <UiButton @click="save">
            {{ t('Done') }}
          </UiButton>
        </div>
      </UiDialog>
    </Teleport>
  </div>
</template>
