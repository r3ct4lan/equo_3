<script setup lang="ts">
import type { InputType } from '~/types/ui'
import { Input as RegistryInput } from '~/components/ui/input'
import { limitFractionDigits } from '~/utils/money'

const props = withDefaults(defineProps<{ type?: InputType | 'file', money?: boolean, digits?: number, decimalPoint?: boolean, numericFormat?: 'whole' | 'decimal' }>(), { type: 'text', money: false, digits: 2 })
const model = defineModel<string>({ default: '' })
const input = useTemplateRef<{ $el: HTMLInputElement }>('input')
const file = useTemplateRef<HTMLInputElement>('file')
defineExpose({
  chooseFile: () => file.value?.click(),
  focus: () => input.value?.$el.focus(),
  setCustomValidity: (message: string) => input.value?.$el.setCustomValidity(message)
})

function normalizeSeparator(value: string): string {
  return props.decimalPoint ? value.replaceAll(',', '.') : value
}

function acceptsNumber(value: string): boolean {
  return props.numericFormat === 'whole' ? /^\d*$/u.test(value) : limitFractionDigits(value, props.digits) === value
}

function limitMoneyInput(event: Event): void {
  if (event instanceof InputEvent && event.isComposing) return
  const element = event.target as HTMLInputElement
  const original = element.value
  if (props.numericFormat) {
    if (!acceptsNumber(original)) {
      element.value = model.value
      event.stopImmediatePropagation()
    }
    return
  }
  if (!props.money) return
  const normalized = normalizeSeparator(original)
  const corrected = limitFractionDigits(normalized, props.digits)
  if (corrected === original) return
  const start = element.selectionStart ?? original.length
  const end = element.selectionEnd ?? start
  element.value = corrected
  element.setSelectionRange(limitFractionDigits(normalized.slice(0, start), props.digits).length, limitFractionDigits(normalized.slice(0, end), props.digits).length)
}

function preserveMoneyOnInsert(event: InputEvent): void {
  if ((!props.money && !props.numericFormat) || event.isComposing || event.inputType !== 'insertText' || event.data?.length !== 1) return
  const element = event.target as HTMLInputElement
  const start = element.selectionStart ?? element.value.length
  const end = element.selectionEnd ?? start
  const candidate = normalizeSeparator(element.value.slice(0, start) + event.data + element.value.slice(end))
  if (props.numericFormat ? !acceptsNumber(candidate) : limitFractionDigits(candidate, props.digits) !== candidate) event.preventDefault()
}
</script>

<template>
  <input
    v-if="type === 'file'"
    ref="file"
    type="file"
    class="ui-control"
  >
  <RegistryInput
    v-else
    ref="input"
    :model-value="model"
    class="ui-control"
    :type="type"
    @beforeinput="preserveMoneyOnInsert"
    @input.capture="limitMoneyInput"
    @update:model-value="model = String($event)"
  />
</template>
