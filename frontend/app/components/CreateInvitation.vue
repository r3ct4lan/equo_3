<script setup lang="ts">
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
const pending = ref(false)
const error = ref<ApiClientError | null>(null)
const feedback = ref('')
const canShare = ref(false)
const presentation = computed(() => error.value ? invitationErrorPresentation(error.value) : null)
onMounted(() => {
  canShare.value = typeof navigator.share === 'function'
})

async function create(): Promise<void> {
  if (pending.value) return
  pending.value = true
  error.value = null
  feedback.value = ''
  try {
    link.value = await $auth.protectedRequest<InvitationLink>('/v1/connect-invitations', { method: 'POST' })
  }
  catch (failure) {
    error.value = toApiClientError(failure)
  }
  finally {
    pending.value = false
  }
}
async function copy(): Promise<void> {
  if (!shareUrl.value) return
  try {
    await navigator.clipboard.writeText(shareUrl.value)
    feedback.value = 'Invitation copied.'
  }
  catch {
    feedback.value = 'Copy is unavailable in this browser. Use Share on a supported device.'
  }
}
async function share(): Promise<void> {
  if (!shareUrl.value || !canShare.value) return
  try {
    await navigator.share({ title: t('Connect on Equo'), url: shareUrl.value })
    feedback.value = 'Invitation shared.'
  }
  catch {
    feedback.value = 'Sharing was cancelled or unavailable. You can copy the invitation instead.'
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
      {{ pending ? t('Preparing invitation…') : t('Get invitation') }}
    </UiButton>
    <div
      v-if="link"
      class="stack"
    >
      <UiText>{{ t('Invitation ready. Valid until') }} {{ formatDate(new Date(link.expiresAt), locale) }}.</UiText>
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
      </div>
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
