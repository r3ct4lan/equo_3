<script setup lang="ts">
import type { Guest, GuestInvitation } from '~/types/guests'
import { toApiClientError } from '~/utils/api-error'
import { setInvitationFeedback } from '~/utils/connect-invitations'
import { guestToken, telegramGuestUrl } from '~/utils/telegram-launch'

const props = defineProps<{ guestId: string }>()
const { t } = useTranslation()
const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const miniApp = useState('telegram-mini-app', () => false)
const { public: config } = useRuntimeConfig()
const guest = shallowRef<Guest | null>(null)
const link = shallowRef<string | null>(null)
const code = ref('')
const codeError = ref('')
const notice = ref('')
const error = ref('')
const canShare = ref(false)
const action = ref<'refresh' | 'issue' | 'revoke' | 'confirm' | 'copy' | 'share' | null>(null)
const endpoint = computed(() => '/v1/guests/' + encodeURIComponent(props.guestId))
const busy = computed(() => !!action.value)
let generation = 0

function resetLink(): void {
  link.value = null
  code.value = codeError.value = ''
  if (guest.value) guest.value = { ...guest.value, invitationExpiresAt: null, pending: null }
}
const expires = useGuestExpiry(() => guest.value?.invitationExpiresAt ?? null, () => {
  resetLink()
  notice.value = 'The link expired. You can create a new one.'
})

function clear(): void {
  ++generation
  guest.value = null
  action.value = null
  error.value = notice.value = ''
  resetLink()
}

async function run(command: NonNullable<typeof action.value>): Promise<void> {
  if (busy.value || state.value.status !== 'authenticated') return
  const current = generation
  const target = guest.value
  const url = link.value
  action.value = command
  notice.value = error.value = codeError.value = ''
  try {
    if (command === 'refresh') {
      const result = await $auth.protectedRequest<{ items: Guest[] }>('/v1/guests')
      if (current !== generation) return
      const found = result.items.find(item => item.id === props.guestId)
      if (!found || found.pending || found.invitationExpiresAt !== target?.invitationExpiresAt) resetLink()
      guest.value = found ?? null
      if (!found) error.value = 'This participant is no longer available. Check your connections.'
      return
    }
    if (!target) return
    if (command === 'issue') {
      const issued = await $auth.protectedRequest<GuestInvitation>(endpoint.value + '/invitations', { method: 'POST' })
      if (current !== generation) return
      const token = guestToken(issued.token)
      if (!token) throw new Error()
      const telegram = miniApp.value ? telegramGuestUrl(token, config.telegramBotUsername) : null
      link.value = telegram ?? window.location.origin + '/guest#' + token
      guest.value = { ...target, invitationExpiresAt: issued.expiresAt, pending: null }
    }
    else if (command === 'revoke') {
      await $auth.protectedRequest(endpoint.value + '/invitation', { method: 'DELETE' })
      if (current !== generation) return
      resetLink()
      notice.value = 'Link revoked. The expense history is unchanged.'
    }
    else if (command === 'confirm' && target.pending) {
      if (!/^[0-9]{6}$/u.test(code.value)) {
        codeError.value = 'Enter all six digits of the code.'
        return
      }
      const result = await $auth.protectedRequest<{ status: 'linked' }>(endpoint.value + '/confirm', {
        method: 'POST', body: { claimId: target.pending.claimId, verificationCode: code.value }
      })
      if (current !== generation) return
      if (result.status !== 'linked') throw new Error()
      clear()
      setInvitationFeedback('success', 'History linked. Your connections have been updated.')
      await navigateTo('/connects', { replace: true })
    }
    else if (url) {
      if (command === 'copy') await navigator.clipboard.writeText(url)
      else if (command === 'share') await navigator.share({ title: t('Link your expense history'), url })
      if (current === generation && url === link.value) notice.value = command === 'copy' ? 'Link copied.' : 'Invitation shared.'
    }
  }
  catch (failure) {
    if (current !== generation) return
    if (command === 'share' || command === 'copy') {
      error.value = command === 'share' ? 'Sharing was cancelled or unavailable. You can copy the invitation instead.' : 'Allow clipboard access or try a different browser.'
      return
    }
    const problem = toApiClientError(failure)
    code.value = ''
    switch (problem.code) {
      case 'VALIDATION_ERROR':
        codeError.value = 'Check the code with the sender. Five incorrect attempts cancel the request.'
        break
      case 'GUEST_CONFLICT':
        error.value = 'These histories overlap. Check the account with this person before sending a new link.'
        break
      case 'RATE_LIMIT_EXCEEDED':
      case 'MERGE_BUSY':
        error.value = 'Please wait before trying again.'
        break
      default:
        // The pair or pending request may have changed. Reload before another command.
        guest.value = null
        resetLink()
        if (problem.code === 'GUEST_CLAIM_PENDING') error.value = 'A request is pending. Refresh the status to review it.'
        else if (problem.status === 410) error.value = 'This link or request is no longer valid. Refresh the status before creating a new link.'
        else if (problem.code === 'INACTIVE_USER') error.value = 'Both accounts must be active to accept an invitation.'
        else if (problem.code === 'RESOURCE_NOT_FOUND') error.value = 'This participant is no longer available. Check your connections.'
        else error.value = 'We could not verify the status. Refresh it or check your connections before trying again.'
    }
  }
  finally {
    if (current === generation) action.value = null
  }
}

onMounted(() => {
  canShare.value = typeof navigator.share === 'function'
  void run('refresh')
})
watch([() => state.value.user?.id, () => props.guestId], clear, { flush: 'sync' })
onBeforeUnmount(clear)
</script>

<template>
  <UiCard
    class="stack"
    aria-labelledby="guest-manager-title"
  >
    <UiText
      id="guest-manager-title"
      variant="heading2"
    >
      {{ t('Link to an account') }}
    </UiText>
    <UiNotice
      v-if="error"
      tone="error"
    >
      {{ t(error) }}
    </UiNotice>
    <UiText
      v-if="notice"
      role="status"
    >
      {{ t(notice) }}
    </UiText>
    <AppLoadingState
      v-if="!guest && busy"
      :message="t('Loading invitation…')"
    />
    <template v-if="guest">
      <UiText
        v-if="guest.pending"
        role="status"
        class="wrap-anywhere"
      >
        {{ t('Request from') }} <strong>{{ guest.pending.candidateName }}</strong>
      </UiText>
      <UiText v-else>
        {{ t('Send this person a private link, valid for 24 hours. Refresh the status here when they send you a code.') }}
      </UiText>
      <UiText
        v-if="expires"
        variant="help"
      >
        {{ t('Valid until') }} {{ expires }}
      </UiText>
      <form
        v-if="guest.pending"
        class="stack"
        novalidate
        @submit.prevent="run('confirm')"
      >
        <UiText>{{ t('Ask this person for their code through a channel you both know. A matching name alone is not enough.') }}</UiText>
        <UiNotice tone="warning">
          {{ t('This account will receive the entire history, including transactions with others and access to receipts under the usual rules. You cannot undo this.') }}
        </UiNotice>
        <UiField>
          <label for="guest-verification">{{ t('Verification code') }}</label>
          <UiInput
            id="guest-verification"
            v-model="code"
            required
            autocomplete="off"
            inputmode="numeric"
            maxlength="6"
            :aria-invalid="!!codeError"
            :aria-describedby="codeError ? 'guest-verification-error' : undefined"
            :disabled="busy"
            @input="codeError = ''"
          />
          <FormFieldError
            id="guest-verification-error"
            :messages="codeError ? [codeError] : []"
          />
        </UiField>
        <UiButton
          compact
          type="submit"
          :disabled="busy"
          :pending="action === 'confirm'"
        >
          {{ t('Confirm link') }}
        </UiButton>
      </form>
      <template v-else>
        <UiText
          v-if="expires"
          variant="help"
        >
          {{ t('Replacing the link will disable the previous one.') }}
        </UiText>
        <div class="form-actions">
          <UiButton
            v-if="link"
            :disabled="busy"
            @click="run('copy')"
          >
            {{ t('Copy link') }}
          </UiButton>
          <UiButton
            v-if="link && canShare"
            variant="secondary"
            :disabled="busy"
            @click="run('share')"
          >
            {{ t('Share invitation') }}
          </UiButton>
          <UiButton
            :variant="expires ? 'secondary' : 'primary'"
            :disabled="busy"
            :pending="action === 'issue'"
            @click="run('issue')"
          >
            {{ expires ? t('Replace link') : t('Create link') }}
          </UiButton>
        </div>
      </template>
    </template>
    <div
      v-if="guest?.invitationExpiresAt || !guest"
      class="form-actions"
    >
      <UiButton
        variant="secondary"
        :disabled="busy"
        :pending="action === 'refresh'"
        @click="run('refresh')"
      >
        {{ t('Refresh status') }}
      </UiButton>
      <UiButton
        v-if="guest"
        variant="danger"
        :disabled="busy"
        :pending="action === 'revoke'"
        @click="run('revoke')"
      >
        {{ guest.pending ? t('Revoke request') : t('Revoke link') }}
      </UiButton>
    </div>
  </UiCard>
</template>
