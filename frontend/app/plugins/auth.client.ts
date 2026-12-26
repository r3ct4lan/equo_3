import { createAuthSession, SIGNED_OUT_KEY } from '~/utils/auth-session'
import { forgetInvitation, rememberInvitation } from '~/utils/connect-invitations'
import { rememberGuestInvitation } from '~/utils/guest-invitations'
import { isTelegramGuest, isTelegramInvitation, readTelegramGuest, readTelegramInitData, readTelegramInvitation } from '~/utils/telegram-launch'

export default defineNuxtPlugin({
  name: 'auth',
  dependsOn: ['api'],
  setup(nuxtApp) {
    const currentUser = useCurrentUser()
    watch(() => currentUser.state.value.user?.id, (_, previous) => {
      if (previous) rememberGuestInvitation(null)
    }, { flush: 'sync' })
    useRouter().afterEach((to) => {
      if (to.path !== '/guest' && !(to.path === '/login' && to.query.redirect === '/guest')) rememberGuestInvitation(null)
    })
    const telegramInitData = readTelegramInitData(window.location.hash)
    let storage: Storage | undefined
    try {
      storage = window.sessionStorage
    }
    catch { /* Session coordination also works when browser storage is unavailable. */ }
    const miniAppStorageKey = 'equo:telegram-account'
    let previousTelegramAccount: string | undefined
    try {
      previousTelegramAccount = storage?.getItem(miniAppStorageKey) ?? undefined
      if (telegramInitData !== null) storage?.removeItem(miniAppStorageKey)
    }
    catch { /* Initial Telegram authentication still uses the launch data. */ }
    useState('telegram-mini-app', () => false).value = telegramInitData !== null || previousTelegramAccount !== undefined
    const signedInThroughTelegram = document.cookie.split(';').some(cookie => cookie.trim() === '__Host-equo_telegram_signed_in=1')
    if (signedInThroughTelegram) {
      document.cookie = '__Host-equo_telegram_signed_in=; Path=/; Secure; SameSite=Lax; Max-Age=0'
      try {
        storage?.removeItem(SIGNED_OUT_KEY)
      }
      catch { /* A successful provider return can still use the session cookies. */ }
    }
    const auth = createAuthSession({
      api: nuxtApp.$api,
      currentUser: {
        state: currentUser.state,
        setAuthenticated: currentUser.setAuthenticated,
        setAnonymous: currentUser.setAnonymous,
        setError: currentUser.setError
      },
      navigateTo,
      document,
      navigator,
      sessionStorage: storage,
      telegramInitData: telegramInitData ?? undefined,
      telegramAccountId: telegramInitData === null ? previousTelegramAccount : undefined,
      rememberTelegramAccount: (accountId) => {
        try {
          storage?.setItem(miniAppStorageKey, accountId)
        }
        catch { /* The current Mini App session stays pinned in memory. */ }
      },
      continueTelegramLaunch: async (startParam) => {
        if (isTelegramGuest(startParam)) {
          forgetInvitation()
          rememberGuestInvitation(readTelegramGuest(startParam))
          await navigateTo('/guest', { replace: true })
          return
        }
        if (!isTelegramInvitation(startParam)) return
        forgetInvitation()
        const token = readTelegramInvitation(startParam)
        if (token) rememberInvitation(token)
        await navigateTo('/connect-invitations/mini-app')
      },
      signedOut: new URL(window.location.href).searchParams.get('signedOut') === '1'
        || window.location.pathname === '/logout',
      createBroadcastChannel: typeof BroadcastChannel === 'undefined'
        ? undefined
        : name => new BroadcastChannel(name)
    })

    onNuxtReady(() => {
      void auth.bootstrap()
    })

    return {
      provide: {
        auth
      }
    }
  }
})
