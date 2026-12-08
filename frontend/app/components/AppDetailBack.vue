<script setup lang="ts">
import type { LinkTo } from '~/types/ui'

defineProps<{ to: LinkTo }>()
</script>

<template>
  <div>
    <UiButton
      variant="secondary"
      icon="back"
      :to="to"
    >
      <slot />
    </UiButton>
  </div>
</template>
