<script setup lang="ts">
import type { BriefUser } from '~/types/finance'
import type { Assignments } from '~/types/receipt'
import { expenseSplitOptions, isWeightedSplit, type WeightedSplitMethod } from '~/utils/expense-split'

type Person = BriefUser & { email?: string | null }
const props = defineProps<{ quantity: string, label: string, amount: number | null, currency: string, debtId?: string, review?: boolean }>()
const assignments = defineModel<Assignments>({ required: true })
const method = defineModel<WeightedSplitMethod | undefined>('method')
const people = defineModel<Person[]>('people', { required: true })
const emit = defineEmits<{ confirm: [] }>()
const { t } = useTranslation()
const id = useId()
const byQuantity = ref(!method.value && Object.values(assignments.value).some(value => value !== null))
watch([method, assignments], ([value, current]) => {
  if (value) byQuantity.value = false
  else if (Object.values(current).some(entry => entry !== null)) byQuantity.value = true
})
const options = computed(() => {
  const choices = expenseSplitOptions.map(option => ({ value: String(option.value), label: t(option.label) }))
  if (byQuantity.value || props.quantity !== '1') {
    choices.splice(1, 0, { value: 'quantity', label: t('Assign by quantity') })
  }
  return choices
})
const knownPeople = computed(() => new Map(people.value.map(person => [person.id, person])))
const selected = computed({
  get: () => Object.keys(assignments.value).flatMap(id => knownPeople.value.get(id) ?? []),
  set: (selection: Person[]) => {
    const updates = selection.filter(person => knownPeople.value.get(person.id) !== person)
    if (updates.length) {
      const known = new Map(knownPeople.value)
      for (const person of updates) known.set(person.id, person)
      people.value = [...known.values()]
    }
    if (selection.length === Object.keys(assignments.value).length && selection.every(person => Object.hasOwn(assignments.value, person.id))) return
    assignments.value = Object.fromEntries(selection.map(person => [person.id, byQuantity.value ? (assignments.value[person.id] ?? '') : null]))
    emit('confirm')
  }
})
function changeMethod(value: string) {
  const next = isWeightedSplit(value) ? value : undefined
  if (next === method.value && byQuantity.value === (value === 'quantity')) return
  method.value = next
  byQuantity.value = value === 'quantity'
  assignments.value = Object.fromEntries(selected.value.map(person => [person.id, byQuantity.value ? '' : null]))
  emit('confirm')
}
</script>

<template>
  <div
    class="stack"
    data-testid="receipt-assignment"
  >
    <DebtPeoplePicker
      v-model="selected"
      :label="label"
      :debt-id="debtId"
      selected-list
    />
    <UiField v-if="selected.length">
      <label :for="id + '-method'">{{ t('Split method') }}</label>
      <UiSelect
        :id="id + '-method'"
        :label="t('Split method')"
        :model-value="method ?? (byQuantity ? 'quantity' : 'equal')"
        :options="options"
        @update:model-value="changeMethod"
      />
    </UiField>
    <ExpenseSplitFields
      v-if="method"
      v-model="assignments"
      :method="method"
      :total="amount"
      :people="selected"
      :currency="currency"
      :autofill="!debtId"
      hide-preview
    />
    <template v-else-if="byQuantity">
      <UiField
        v-for="person in selected"
        :key="person.id"
        :data-assignment-user-id="person.id"
      >
        <label :for="id + person.id">{{ t('Quantity') }} · {{ person.name }}</label>
        <UiInput
          :id="id + person.id"
          :model-value="assignments[person.id] ?? ''"
          inputmode="decimal"
          @update:model-value="assignments = { ...assignments, [person.id]: $event }; emit('confirm')"
        />
      </UiField>
    </template>
    <UiButton
      v-if="review && selected.length"
      variant="secondary"
      @click="emit('confirm')"
    >
      {{ t('Confirm remaining recipients') }}
    </UiButton>
  </div>
</template>
