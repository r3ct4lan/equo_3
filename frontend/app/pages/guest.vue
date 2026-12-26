<script setup lang="ts">
import type { GuestClaim } from '~/types/guests'
import { toApiClientError } from '~/utils/api-error'
import { forgetInvitation } from '~/utils/connect-invitations'
import { rememberGuestInvitation, takeGuestInvitation } from '~/utils/guest-invitations'

definePageMeta({ middleware: 'guest-link', scrollToTop: false })
useHead({ title: 'Equo', meta: [{ name: 'referrer', content: 'no-referrer' }] })
const { t } = useTranslation()
const { $auth } = useNuxtApp()
const { state } = useCurrentUser()
const router = useRouter()
const ready = ref(false)
const token = shallowRef<string | null>(null)
const claim = shallowRef<GuestClaim | null>(null)
const pending = ref(false)
const message = ref('')
let generation = 0

const expires = useGuestExpiry(() => claim.value?.expiresAt ?? null, () => {
  claim.value = null
  message.value = 'This request expired. Check your connections or ask for a new link.'
})

function clear(): void {
  ++generation
  token.value = claim.value = null
  pending.value = false
  message.value = ''
}

function open(): void {
  clear()
  forgetInvitation()
  token.value = takeGuestInvitation()
  ready.value = true
}

onMounted(open)
watch(router.currentRoute, (route) => {
  if (route.path === '/guest' && route.redirectedFrom?.hash) open()
})
watch(() => state.value.user?.id, (_, previous) => {
  if (previous) clear()
}, { flush: 'sync' })
onBeforeUnmount(clear)

function claimError(code: string): string {
  switch (code) {
    case 'VALIDATION_ERROR': return 'This is your own link. Send it to the person whose expenses you recorded.'
    case 'TOKEN_EXPIRED': return 'This request expired. Check your connections or ask for a new link.'
    case 'TOKEN_USED': return 'This link has been used. If you lost your code, ask the sender to revoke the request and send a new link.'
    case 'RESOURCE_NOT_FOUND':
    case 'TOKEN_INVALIDATED': return 'This link is no longer valid. Ask the sender for a new one.'
    case 'INACTIVE_USER': return 'Both accounts must be active to accept an invitation.'
    case 'GUEST_CONFLICT': return 'These histories overlap. Check which account you are using with the sender.'
    default: return 'We could not verify the request. Ask the sender to check its status, revoke it and send a new link.'
  }
}

async function request(): Promise<void> {
  if (pending.value || !token.value || state.value.status !== 'authenticated') return
  const current = generation
  pending.value = true
  message.value = ''
  try {
    const result = await $auth.protectedRequest<GuestClaim>('/v1/guest-invitations/claim', {
      method: 'POST', body: { token: token.value }
    })
    if (current !== generation) return
    token.value = null
    claim.value = result
  }
  catch (failure) {
    if (current !== generation) return
    const error = toApiClientError(failure)
    if (error.code === 'RATE_LIMIT_EXCEEDED' || error.code === 'MERGE_BUSY') {
      message.value = 'Please wait before trying again.'
      return
    }
    token.value = null
    message.value = claimError(error.code)
  }
  finally {
    if (current === generation) pending.value = false
  }
}
</script>

<template>
  <UiCard
    class="stack"
    aria-labelledby="guest-title"
  >
    <UiText
      id="guest-title"
      variant="heading1"
    >
      {{ t('Link your expense history') }}
    </UiText>
    <AppLoadingState
      v-if="!ready || state.status === 'unknown'"
      :message="t('Checking your session…')"
    />
    <AppErrorState
      v-else-if="state.status === 'error'"
      :title="t('Your session could not be checked')"
      :message="t('Try again to check your session.')"
      :retry-label="t('Try again')"
      @retry="$auth.retryBootstrap()"
    />
    <template v-else>
      <UiNotice
        v-if="message"
        tone="error"
      >
        {{ t(message) }}
      </UiNotice>
      <template v-if="claim && state.status === 'authenticated'">
        <div
          class="stack"
          role="status"
        >
          <UiText>{{ t('Verification code') }}</UiText>
          <UiText
            id="guest-code"
            variant="amount"
          >
            {{ claim.verificationCode }}
          </UiText>
          <UiText variant="help">
            {{ t('Valid until') }} {{ expires }}
          </UiText>
        </div>
        <UiText>{{ t('Give this code directly to the sender through a channel you both know. You will see your history after they confirm.') }}</UiText>
        <UiText variant="help">
          {{ t('Keep this page open. If you lose the code, ask the sender to revoke the request and send a new link.') }}
        </UiText>
      </template>
      <template v-else-if="token && state.status === 'anonymous'">
        <UiText>{{ t('Sign in or create your own account. After email activation or Telegram sign-in, reopen the original link.') }}</UiText>
        <div class="form-actions">
          <UiButton
            to="/login?redirect=/guest"
            @click="rememberGuestInvitation(token)"
          >
            {{ t('Sign in') }}
          </UiButton>
          <UiButton
            variant="secondary"
            to="/register"
          >
            {{ t('Create an account') }}
          </UiButton>
        </div>
      </template>
      <template v-else-if="token && state.user">
        <UiText class="wrap-anywhere">
          {{ t('Your account') }} · <strong>{{ state.user.name }}</strong>
          <template v-if="state.user.email">
            · {{ state.user.email }}
          </template>
        </UiText>
        <UiText>{{ t('The sender recorded expenses for you. Once they confirm, your account will receive the entire history, including past transactions with other people. This cannot be undone.') }}</UiText>
        <UiButton
          compact
          :pending="pending"
          @click="request"
        >
          {{ t('That’s me') }}
        </UiButton>
      </template>
      <AppEmptyState
        v-else-if="!message"
        :title="t('Open your invitation again')"
        :message="t('Return to the invitation link to continue connecting.')"
      />
      <UiLink
        v-if="state.status === 'authenticated' && !token"
        to="/connects"
      >
        {{ t('Your connections') }}
      </UiLink>
    </template>
  </UiCard>
</template>
