<script setup lang="ts">
import type { SelectOption } from '~/types/ui'

defineProps<{ label: string, options?: SelectOption[] }>()
const currency = defineModel<string>({ required: true })
const emit = defineEmits<{ requestOptions: [] }>()
const id = useId()
</script>

<template>
  <UiField>
    <label
      v-if="options && !$slots.amount"
      :for="id"
    >{{ label }}</label>
    <div :class="{ 'amount-currency': $slots.amount }">
      <slot name="amount" />
      <div
        v-if="options"
        @focusin="emit('requestOptions')"
        @pointerdown="emit('requestOptions')"
      >
        <UiSelect
          :id="id"
          v-model="currency"
          :label="label"
          :options="options"
          :placeholder="$slots.amount ? 'Currency' : undefined"
        />
      </div>
      <span
        v-else
        class="amount-currency__fixed"
      >
        <span class="visually-hidden">{{ label }} </span>{{ currency }}
      </span>
    </div>
    <slot />
  </UiField>
</template>
