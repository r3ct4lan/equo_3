<script setup lang="ts">
import type { BriefUser } from '~/types/finance'
import type { Assignments } from '~/types/receipt'

type Person = BriefUser & { email?: string | null }
defineProps<{ quantity: string, label: string, debtId?: string, review?: boolean }>()
const assignments = defineModel<Assignments>({ required: true })
const people = defineModel<Person[]>('people', { required: true })
const emit = defineEmits<{ confirm: [] }>()
const { t } = useTranslation()
const id = useId()
const byQuantity = computed(() => Object.values(assignments.value).some(v => v !== null))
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
function toggle(enabled: boolean) {
  assignments.value = Object.fromEntries(selected.value.map(person => [person.id, enabled ? '' : null]))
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
    <label
      v-if="selected.length && (quantity !== '1' || byQuantity)"
      class="checkbox-label"
    >
      <UiCheckbox
        :model-value="byQuantity"
        @update:model-value="toggle(Boolean($event))"
      /> {{ t('Assign by quantity') }}
    </label>
    <template v-if="byQuantity">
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
