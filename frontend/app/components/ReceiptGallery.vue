<script setup lang="ts">
import { RiImageLine, RiLoader4Line } from '@remixicon/vue'
import { useViewer } from 'v-viewer/unstyled'
import 'v-viewer/style.css'

const props = defineProps<{
  photos: { number: number, src?: string, busy?: boolean }[]
  removable?: boolean
  disabled?: boolean
  loadingLabel?: string
  photoTestId?: string
}>()
const emit = defineEmits<{ remove: [number: number] }>()
const { t } = useTranslation()
const available = computed(() => props.photos.filter(photo => photo.src))
const viewer = useViewer({
  images: () => available.value.map(photo => ({ src: photo.src!, alt: `${t('Receipt photo')} ${photo.number}` })),
  options: () => ({ button: true, navbar: available.value.length > 1, title: false, toolbar: available.value.length > 1 ? { prev: 1, next: 1 } : false })
})
watch(available, (current, previous) => {
  if (previous.some(photo => !current.some(next => next.number === photo.number && next.src === photo.src))) viewer.destroy()
})

function open(number: number): void {
  const index = available.value.findIndex(photo => photo.number === number)
  if (index >= 0) viewer.show(index)
}
</script>

<template>
  <ul
    v-if="photos.length"
    class="receipt-gallery"
    :aria-label="t('Attached photos')"
  >
    <li
      v-for="photo in photos"
      :key="photo.number"
      class="receipt-gallery__photo"
      :data-testid="photoTestId"
    >
      <UiButton
        variant="secondary"
        class="receipt-gallery__thumbnail"
        :aria-label="`${t('Photo')} ${photo.number}`"
        aria-haspopup="dialog"
        :disabled="disabled || !photo.src || photo.busy"
        @click="open(photo.number)"
      >
        <img
          v-if="photo.src"
          :src="photo.src"
          alt=""
        >
        <RiImageLine
          v-else
          aria-hidden="true"
        />
      </UiButton>
      <span
        v-if="photo.busy"
        class="receipt-gallery__loading"
        aria-hidden="true"
      >
        <RiLoader4Line class="receipt-gallery__spinner" />
      </span>
      <UiButton
        v-else-if="removable"
        class="receipt-gallery__remove"
        variant="secondary"
        size="icon-sm"
        icon="close"
        :aria-label="`${t('Remove photo')} ${photo.number}`"
        :disabled="disabled"
        @click="emit('remove', photo.number)"
      />
    </li>
  </ul>
  <span
    v-if="photos.some(photo => photo.busy)"
    class="visually-hidden"
    role="status"
  >{{ t(loadingLabel ?? 'Loading photo…') }}</span>
</template>
