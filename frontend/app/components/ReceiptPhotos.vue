<script setup lang="ts">
import type { DebtView } from '~/types/finance'
import { validDebtEtag } from '~/utils/debt-update'

const props = defineProps<{ debt: DebtView, etag?: string | null, removable?: boolean }>()
const emit = defineEmits<{ reload: [] }>()
const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const { t } = useTranslation()
const images = ref<Record<number, string>>({})
const pending = ref<number | null>(null)
const message = ref('')
const loading = ref(new Set<number>())
const numbers = computed(() => props.debt.receipt?.photos ?? [])
const photos = computed(() => numbers.value.map(number => ({ number, src: images.value[number], busy: loading.value.has(number) || pending.value === number })))
const loadFailed = computed(() => numbers.value.some(number => !loading.value.has(number) && !images.value[number]))
let generation = 0
let controller: AbortController | undefined
async function load(): Promise<void> {
  if (!import.meta.client || state.value.status !== 'authenticated') return
  const current = generation
  controller?.abort()
  controller = new AbortController()
  const { signal } = controller
  const missing = numbers.value.filter(number => !images.value[number])
  loading.value = new Set(missing)
  message.value = ''
  await Promise.all(missing.map(async (number) => {
    try {
      const photo = await $auth.protectedRequest<{ image: string }>(`/v1/debts/${props.debt.id}/photos/${number}`, { signal })
      if (current === generation && !signal.aborted) images.value[number] = photo.image
    }
    catch {
      if (current === generation && !signal.aborted) message.value = 'Could not open photo.'
    }
    finally {
      if (current === generation && !signal.aborted) loading.value.delete(number)
    }
  }))
}
async function remove(number: number) {
  if (pending.value !== null || !props.debt.canEdit || !props.etag || !validDebtEtag(props.etag)) return
  const current = generation
  pending.value = number
  message.value = ''
  try {
    await $auth.protectedRequest('/v1/debts/' + props.debt.id + '/photos/' + number, { method: 'DELETE', headers: { 'If-Match': props.etag } })
    if (current === generation) emit('reload')
  }
  catch {
    if (current === generation) message.value = 'Could not remove photo. Reload the expense.'
  }
  finally {
    if (current === generation) pending.value = null
  }
}
onMounted(() => {
  watch([() => props.debt.id, () => props.debt.version, () => state.value.status, () => state.value.user?.id], () => {
    ++generation
    controller?.abort()
    images.value = {}
    loading.value = new Set()
    pending.value = null
    message.value = ''
    void load()
  }, { immediate: true })
})
onBeforeUnmount(() => {
  ++generation
  controller?.abort()
})
</script>

<template>
  <div class="stack">
    <ReceiptGallery
      :photos="photos"
      :removable="removable && debt.canEdit"
      :disabled="pending !== null || loading.size > 0"
      :loading-label="pending === null ? undefined : 'Removing photo…'"
      photo-test-id="saved-receipt-photo"
      @remove="remove"
    />
    <UiText
      v-if="message"
      role="alert"
    >
      {{ t(message) }}
    </UiText>
    <UiButton
      v-if="message && loadFailed"
      variant="secondary"
      :disabled="pending !== null"
      @click="load"
    >
      {{ t('Try again') }}
    </UiButton>
  </div>
</template>
