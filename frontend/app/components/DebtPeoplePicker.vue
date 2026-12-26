<script setup lang="ts">
import type { BriefUser, Page } from '~/types/finance'
import type { SelectOption } from '~/types/ui'

type Person = BriefUser & { email?: string | null }
const props = withDefaults(defineProps<{
  label: string
  debtId?: string
  excludeIds?: string[]
  lockedIds?: string[]
  single?: boolean
  selectedList?: boolean
  choices?: Person[]
  fixedPeople?: Person[]
  disabled?: boolean
  emptyText?: string
  addLabel?: string
  removeLabel?: string
  activeOnly?: boolean
  notFoundText?: string
}>(), {
  debtId: undefined,
  excludeIds: () => [],
  lockedIds: () => [],
  single: false,
  selectedList: false,
  choices: undefined,
  fixedPeople: () => [],
  disabled: false,
  emptyText: undefined,
  addLabel: undefined,
  removeLabel: undefined,
  notFoundText: undefined
})
const selected = defineModel<Person[]>({ required: true })
const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const open = ref(false)
const query = ref('')
const results = ref<Person[]>([])
const cursor = ref<string | null>(null)
const loading = ref(false)
const failed = ref(false)
const choiceLimit = ref(5)
const panelId = useId()
const picker = useTemplateRef<{ close: () => void, focus: () => void }>('picker')
let retryCursor: string | null = null
let controller: AbortController | null = null
let timer: ReturnType<typeof setTimeout> | undefined
let generation = 0
const selectedIds = computed(() => new Set([...props.fixedPeople, ...selected.value].map(person => person.id)))
function available(person: Person): boolean {
  return (!props.activeOnly || person.isActive) && !props.excludeIds.includes(person.id) && (!props.selectedList || !selectedIds.value.has(person.id))
}

const matchingChoices = computed(() => {
  const search = query.value.trim().toLocaleLowerCase()
  return (props.choices ?? []).filter(person => available(person) && (person.name.toLocaleLowerCase().includes(search) || person.email?.toLocaleLowerCase().includes(search)))
})
const visible = computed(() => props.choices ? matchingChoices.value.slice(0, choiceLimit.value) : results.value.filter(available))
function displayName(person: Person): string {
  const name = person.id === state.value.user?.id ? t('Me') : personLabel(person)
  return name + (person.isActive ? '' : t(' (inactive)'))
}

function option(person: Person): SelectOption {
  return { value: person.id, label: displayName(person), description: person.email, $isDisabled: props.lockedIds.includes(person.id) }
}
const options = computed(() => visible.value.map(option))
const selection = computed(() => props.single ? (selected.value[0] ? option(selected.value[0]) : null) : selected.value.map(option))
const selectedRows = computed(() => [...props.fixedPeople, ...selected.value].map((person) => {
  const self = state.value.user
  const isSelf = person.id === self?.id
  return {
    person,
    id: person.id,
    locked: props.fixedPeople.some(fixed => fixed.id === person.id) || props.lockedIds.includes(person.id),
    name: displayName(person),
    email: isSelf ? self.email : person.email,
    isSelf
  }
}))
const emptyText = computed(() => {
  if (loading.value || failed.value) {
    return ''
  }
  else {
    const defaultText = t('No people found')
    if (query.value !== '') {
      return props.notFoundText !== undefined ? props.notFoundText : defaultText
    }
    else {
      return props.emptyText !== undefined ? props.emptyText : defaultText
    }
  }
})
function update(value: SelectOption | SelectOption[] | null): void {
  if (props.disabled) return
  if (props.selectedList) {
    if (value && !Array.isArray(value)) {
      const person = visible.value.find(person => person.id === value.value)
      if (person) selected.value = [...selected.value, person]
    }
    return
  }
  const people = new Map([...selected.value, ...visible.value].map(person => [person.id, person]))
  const values = value ? (Array.isArray(value) ? value : [value]) : []
  const next = values.flatMap(item => people.has(item.value) ? [people.get(item.value)!] : [])
  const locked = selected.value.filter(person => props.lockedIds.includes(person.id) && !next.some(item => item.id === person.id))
  selected.value = [...locked, ...next]
}

async function remove(id: string, event: MouseEvent): Promise<void> {
  if (props.disabled || props.lockedIds.includes(id)) return
  const fromKeyboard = event.detail === 0 && event.currentTarget === document.activeElement
  selected.value = selected.value.filter(person => person.id !== id)
  if (fromKeyboard) {
    await nextTick()
    picker.value?.focus()
  }
}

const missingEmails = computed(() => props.selectedList && !props.choices
  ? selected.value.filter(person => person.id !== state.value.user?.id && !person.isGuest && person.email === undefined).map(person => person.id).join(',')
  : '')
watch([missingEmails, () => state.value.status, () => state.value.user?.id, () => props.debtId], async ([ids, status, viewer, debtId], _, cleanup) => {
  if (!ids || status !== 'authenticated') return
  const request = new AbortController()
  const { signal } = request
  cleanup(() => request.abort())
  const requested = ids.split(',')
  const emails = new Map<string, string | null>()
  try {
    for (let offset = 0; offset < requested.length; offset += 25) {
      if (signal.aborted) return
      const page = await $auth.protectedRequest<Page<Person>>('/v1/debt-people', {
        query: { ids: requested.slice(offset, offset + 25).join(','), ...(debtId ? { debtId } : {}) }, signal
      })
      for (const person of page.items) emails.set(person.id, person.email ?? null)
    }
    if (signal.aborted || state.value.user?.id !== viewer || props.debtId !== debtId) return
    selected.value = selected.value.map(person => person.email === undefined && emails.has(person.id)
      ? { ...person, email: emails.get(person.id) }
      : person)
  }
  catch {
    // A lookup failure leaves the participant's name visible.
  }
}, { immediate: true })
function cancel(): void {
  ++generation
  controller?.abort()
  clearTimeout(timer)
  loading.value = false
}
async function load(next: string | null = null): Promise<void> {
  if (props.disabled || props.choices || !open.value || state.value.status !== 'authenticated') return
  controller?.abort()
  const current = ++generation
  const viewer = state.value.user?.id
  controller = new AbortController()
  retryCursor = next
  loading.value = true
  failed.value = false
  try {
    const page = await $auth.protectedRequest<Page<Person>>('/v1/debt-people', {
      query: { q: query.value.trim(), ...(props.debtId ? { debtId: props.debtId } : {}), ...(next ? { cursor: next } : {}) }, signal: controller.signal
    })
    if (current !== generation || viewer !== state.value.user?.id) return
    results.value = next ? [...results.value, ...page.items] : page.items
    cursor.value = page.pagination.nextCursor
    const updates = new Map(page.items.map(person => [person.id, person]))
    selected.value = selected.value.map(person => updates.get(person.id) ?? person)
  }
  catch {
    if (current === generation) failed.value = true
  }
  finally {
    if (current === generation) loading.value = false
  }
}
function onOpen(): void {
  open.value = true
  void load()
}
function onClose(): void {
  open.value = false
  cancel()
}
function loadPage(next: string | null): void {
  picker.value?.focus()
  void load(next)
}
function moreChoices(): void {
  picker.value?.focus()
  choiceLimit.value += 5
}
watch(query, () => {
  cancel()
  results.value = []
  cursor.value = null
  choiceLimit.value = 5
  failed.value = false
  if (!props.choices && open.value) {
    loading.value = true
    timer = setTimeout(() => {
      void load()
    }, 250)
  }
})
watch(() => [state.value.status, state.value.user?.id, props.debtId], () => {
  cancel()
  results.value = []
  cursor.value = null
  open.value = false
  query.value = ''
  failed.value = false
  picker.value?.close()
})
onBeforeUnmount(cancel)

const { t, personLabel } = useTranslation()
</script>

<template>
  <div
    class="people-picker"
    :data-selected-list="selectedList || undefined"
  >
    <label :for="panelId">{{ label }}</label>
    <ul
      v-if="selectedList && selectedRows.length"
      class="people-picker__selected"
    >
      <li
        v-for="person in selectedRows"
        :key="person.id"
        class="people-picker__person"
        :data-participant-id="person.id"
      >
        <div>
          <UiText as="span">
            {{ person.name }}
          </UiText>
          <UiText
            v-if="person.email"
            variant="help"
          >
            {{ person.email }}
          </UiText>
        </div>
        <div
          v-if="$slots.selected || !person.locked"
          class="people-picker__row-actions"
        >
          <slot
            name="selected"
            :person="person.person"
          />
          <UiButton
            v-if="!person.locked"
            variant="link"
            size="icon"
            icon="close"
            :aria-label="removeLabel ? removeLabel + ' · ' + person.name : person.isSelf ? t('Remove me') : `${t('Remove')} ${person.name}`"
            :disabled="disabled"
            @click="remove(person.id, $event)"
          />
        </div>
      </li>
    </ul>
    <UiMultiselect
      :id="panelId"
      :key="`${state.status}:${state.user?.id}:${debtId}`"
      ref="picker"
      detailed
      :label="label"
      :model-value="selectedList ? null : selection"
      :options="options"
      :multiple="!single && !selectedList"
      :clear-search-on-select="selectedList"
      :prefer-below="selectedList"
      :internal-search="false"
      :loading="loading"
      :disabled="disabled"
      :empty-text="emptyText"
      :placeholder="addLabel ?? (selectedList ? t('Add participant') : t('Choose people'))"
      @update:model-value="update"
      @search="query = $event"
      @open="onOpen"
      @close="onClose"
    >
      <template
        v-if="loading || failed || (cursor && !loading && !failed) || (choices && matchingChoices.length > choiceLimit)"
        #footer
      >
        <div
          role="status"
          aria-live="polite"
        >
          <span v-if="loading">{{ t('Loading people…') }}</span>
          <span v-else-if="failed">{{ t('People could not be loaded.') }}</span>
        </div>
        <UiButton
          v-if="failed"
          variant="secondary"
          @click="loadPage(retryCursor)"
        >
          {{ t('Retry') }}
        </UiButton>
        <UiButton
          v-if="cursor && !loading && !failed"
          variant="secondary"
          @click="loadPage(cursor)"
        >
          {{ t('Load more') }}
        </UiButton>
        <UiButton
          v-if="choices && matchingChoices.length > choiceLimit"
          variant="secondary"
          @click="moreChoices"
        >
          {{ t('Load more') }}
        </UiButton>
      </template>
    </UiMultiselect>
  </div>
</template>
