<script setup lang="ts">
import { renderSVG } from 'uqr'
import { generateIdempotencyKey } from '~/utils/auth-flow'
import { formatDate } from '~/utils/locale'
import type { InvitationLink } from '~/types/connects'
import { toApiClientError, type ApiClientError } from '~/utils/api-error'
import { invitationErrorPresentation } from '~/utils/connect-invitations'
import { telegramInvitationUrl } from '~/utils/telegram-launch'

defineProps<{ home?: boolean }>()

const { $auth } = useNuxtApp()
const link = ref<InvitationLink | null>(null)
const miniApp = useState('telegram-mini-app', () => false)
const { public: config } = useRuntimeConfig()
const shareUrl = computed(() => {
  if (!link.value) return null
  const miniAppUrl = miniApp.value ? telegramInvitationUrl(link.value.token, config.telegramBotUsername) : null
  return miniAppUrl ?? link.value.url
})
const showQr = ref(false)
const qrFailed = ref(false)
const qrImage = computed(() => {
  if (!showQr.value || !shareUrl.value) return null
  try {
    return 'data:image/svg+xml;charset=utf-8,' + encodeURIComponent(renderSVG(shareUrl.value, { border: 4 }))
  }
  catch {
    return null
  }
})
const attemptKey = ref<string | null>(null)
const pending = ref(false)
const error = ref<ApiClientError | null>(null)
const feedback = ref('')
const canShare = ref(false)
const presentation = computed(() => {
  if (!error.value) return null
  if (error.value.code === 'RATE_LIMIT_EXCEEDED') return invitationErrorPresentation(error.value)
  return {
    title: 'We could not load the invitation',
    message: attemptKey.value ? 'Try again to get the same invitation.' : 'Try again a little later.'
  }
})
const createLabel = computed(() => {
  if (pending.value) return 'Preparing invitation…'
  if (attemptKey.value) return 'Try again'
  return link.value ? 'Create another invitation' : 'Get invitation'
})
onMounted(() => {
  canShare.value = typeof navigator.share === 'function'
})

async function create(): Promise<void> {
  if (pending.value) return
  pending.value = true
  link.value = null
  showQr.value = qrFailed.value = false
  error.value = null
  feedback.value = ''
  try {
    attemptKey.value ??= generateIdempotencyKey()
    link.value = await $auth.protectedRequest<InvitationLink>('/v1/connect-invitations', {
      method: 'POST',
      headers: { 'Idempotency-Key': attemptKey.value }
    })
    attemptKey.value = null
  }
  catch (failure) {
    error.value = toApiClientError(failure)
    const status = error.value.status
    if (status !== null && status < 500 && status !== 429) attemptKey.value = null
  }
  finally {
    pending.value = false
  }
}
async function copy(): Promise<void> {
  const url = shareUrl.value
  if (!url) return
  try {
    await navigator.clipboard.writeText(url)
    if (url === shareUrl.value) feedback.value = 'Invitation copied.'
  }
  catch {
    if (url === shareUrl.value) feedback.value = 'Copy is unavailable in this browser. Use Share on a supported device.'
  }
}
async function share(): Promise<void> {
  const url = shareUrl.value
  if (!url || !canShare.value) return
  try {
    await navigator.share({ title: t('Connect on Equo'), url })
    if (url === shareUrl.value) feedback.value = 'Invitation shared.'
  }
  catch {
    if (url === shareUrl.value) feedback.value = 'Sharing was cancelled or unavailable. You can copy the invitation instead.'
  }
}

const { locale } = useLocale()

const { t } = useTranslation()
</script>

<template>
  <UiCard
    as="section"
    class="stack"
    aria-labelledby="invite-title"
  >
    <UiText
      id="invite-title"
      :variant="home ? 'heading1' : 'heading2'"
    >
      {{ home ? t('Invite a friend') : t('Invite someone') }}
    </UiText>
    <UiText>{{ t('Send a one-use invitation to someone you know. It stays valid for seven days.') }}</UiText>
    <UiButton
      compact
      :disabled="pending"
      :pending="pending"
      @click="create"
    >
      {{ t(createLabel) }}
    </UiButton>
    <div
      v-if="link"
      class="stack"
    >
      <UiText role="status">
        {{ t('Invitation ready. Valid until') }} {{ formatDate(new Date(link.expiresAt), locale) }}.
      </UiText>
      <div class="form-actions">
        <UiButton
          variant="secondary"
          @click="copy"
        >
          {{ t('Copy invitation') }}
        </UiButton>
        <UiButton
          v-if="canShare"
          variant="secondary"
          @click="share"
        >
          {{ t('Share invitation') }}
        </UiButton>
        <UiButton
          variant="secondary"
          :aria-expanded="showQr"
          @click="showQr = !showQr"
        >
          {{ showQr ? t('Hide QR code') : t('Show QR code') }}
        </UiButton>
      </div>
      <template v-if="showQr">
        <img
          v-if="qrImage && !qrFailed"
          class="mx-auto h-auto max-w-full"
          width="288"
          height="288"
          :src="qrImage"
          :alt="t('Invitation QR code')"
          @error="qrFailed = true"
        >
        <UiText
          v-else
          role="status"
        >
          {{ t('QR code unavailable. Copy the invitation instead.') }}
        </UiText>
      </template>
    </div>
    <UiText
      v-if="feedback"
      role="status"
    >
      {{ t(feedback) }}
    </UiText>
    <AppErrorState
      v-if="presentation"
      :title="presentation.title"
      :message="presentation.message"
      :request-id="error?.requestId"
    />
    <CreateGuest />
  </UiCard>
</template>
