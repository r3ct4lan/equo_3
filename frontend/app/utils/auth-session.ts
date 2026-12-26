import type { CurrentUser, LoginRequest, LoginResponse, RefreshResponse, ApiClient, ApiRequestOptions } from '../types/api'
import type { AuthSession, LoginOptions, LoginValues } from '../types/session'
import { ApiClientError, type FieldErrorMap } from './api-error.ts'
import { ACTIVATE_ENDPOINT } from './auth-flow.ts'
import { telegramLaunchId } from './telegram-launch.ts'

export const LOGIN_ENDPOINT = '/v1/auth/login'
export const TELEGRAM_MINI_APP_ENDPOINT = '/v1/auth/telegram/mini-app'
const TELEGRAM_REACTIVATE_ENDPOINT = TELEGRAM_MINI_APP_ENDPOINT + '/reactivate'
const TELEGRAM_DEACTIVATE_ENDPOINT = '/v1/account/credentials/telegram/deactivation/confirm'
export const REFRESH_ENDPOINT = '/v1/auth/refresh'
export const LOGOUT_ENDPOINT = '/v1/auth/logout'
export const LOGOUT_ALL_ENDPOINT = '/v1/auth/logout-all'
export const PASSWORD_RESET_ENDPOINT = '/v1/auth/password-reset'
export const PASSWORD_CHANGE_ENDPOINT = '/v1/account/password-change'
export const ACCOUNT_DEACTIVATE_ENDPOINT = '/v1/account/deactivate'
export const ME_ENDPOINT = '/v1/me'
export const AUTH_REFRESH_LOCK = 'equo:auth-refresh'
export const SESSION_ENDED_EVENT = 'session-ended'
export const AUTH_CHANNEL = 'equo:auth'

const EMAIL_PATTERN = /^[^\s@]+@[^\s@]+\.[^\s@]+$/u
const CSRF_COOKIE_NAME = '__Host-equo_csrf'
export const SIGNED_OUT_KEY = 'equo:signed-out'
const TELEGRAM_LAUNCH_KEY = 'equo:telegram-launch'
const TELEGRAM_SIGNED_OUT_KEY = 'equo:telegram-ended-launch'

export interface LoginErrorPresentation {
  title: string
  message: string
  retryable: boolean
}

export interface AuthSessionDependencies {
  api: ApiClient
  currentUser: {
    state: Readonly<{ value: { status: string, user?: Pick<CurrentUser, 'id'> | null } }>
    setAuthenticated: (user: CurrentUser) => void
    setAnonymous: () => void
    setError: (error: ApiClientError) => void
  }
  navigateTo?: (path: string) => Promise<unknown> | unknown
  document?: Pick<Document, 'cookie'>
  navigator?: Pick<Navigator, 'locks'>
  createBroadcastChannel?: (name: string) => Pick<BroadcastChannel, 'postMessage' | 'close' | 'addEventListener'>
  sessionStorage?: Pick<Storage, 'getItem' | 'setItem' | 'removeItem'>
  signedOut?: boolean
  telegramInitData?: string
  telegramAccountId?: string
  rememberTelegramAccount?: (id: string) => void
  continueTelegramLaunch?: (startParam: string) => Promise<void>
}

export function validateLogin(values: Readonly<LoginValues>): FieldErrorMap {
  const errors: FieldErrorMap = {}

  if (values.email.trim() === '') {
    errors.email = ['Enter your email address.']
  }
  else if (!EMAIL_PATTERN.test(values.email.trim())) {
    errors.email = ['Enter an email address in a valid format.']
  }

  if (values.password === '') {
    errors.password = ['Enter your password.']
  }

  return errors
}

export function loginErrorPresentation(error: {
  code: string
  status: number | null
  retryAfterSeconds?: number | null
  fieldErrors: FieldErrorMap
}): LoginErrorPresentation {
  switch (error.code) {
    case 'INVALID_CREDENTIALS':
      return {
        title: 'Email or password is incorrect',
        message: 'Check your details and try again.',
        retryable: false
      }
    case 'ACCOUNT_INACTIVE':
      return {
        title: 'Account is not active',
        message: 'Activate your account before signing in.',
        retryable: false
      }
    case 'RATE_LIMIT_EXCEEDED':
      return {
        title: 'Too many sign-in attempts',
        message: 'Please wait before trying again.',
        retryable: false
      }
    case 'VALIDATION_ERROR':
      return {
        title: 'Check the form',
        message: Object.keys(error.fieldErrors).length > 0
          ? 'Correct the highlighted fields and submit again.'
          : 'Check the entered values and submit again.',
        retryable: false
      }
    default:
      if (error.status !== null && error.status < 500) {
        return {
          title: 'Sign-in is unavailable',
          message: 'This sign-in request could not be completed.',
          retryable: false
        }
      }

      return {
        title: 'We could not sign you in',
        message: 'Try again when the service is reachable.',
        retryable: true
      }
  }
}

export function readCsrfCookie(source: Pick<Document, 'cookie'> | undefined = globalThis.document): string | null {
  const cookieHeader = source?.cookie

  if (!cookieHeader) {
    return null
  }

  for (const part of cookieHeader.split(';')) {
    const [rawName, ...rawValue] = part.trim().split('=')
    if (rawName !== CSRF_COOKIE_NAME || rawValue.length === 0) {
      continue
    }

    try {
      const value = decodeURIComponent(rawValue.join('='))
      return value === '' ? null : value
    }
    catch {
      return null
    }
  }

  return null
}

export function safeRedirectPath(raw: unknown, fallback = '/me'): string {
  if (typeof raw !== 'string' || raw === '') {
    return fallback
  }

  let decoded: string
  try {
    decoded = decodeURIComponent(raw)
  }
  catch {
    return fallback
  }

  if (!decoded.startsWith('/') || decoded.startsWith('//') || decoded.includes('\\')) {
    return fallback
  }

  try {
    const url = new URL(decoded, 'https://equo.local')
    if (url.origin !== 'https://equo.local') {
      return fallback
    }

    return `${url.pathname}${url.search}${url.hash}`
  }
  catch {
    return fallback
  }
}

export function createAuthSession(dependencies: AuthSessionDependencies): AuthSession {
  let accessToken: string | null = null
  let telegramUserId: string | null = dependencies.telegramAccountId ?? null
  let refreshPromise: Promise<CurrentUser | null> | null = null
  let bootstrapPromise: Promise<void> | null = null
  let logoutPromise: Promise<void> | null = null
  let resetPromise: Promise<void> | null = null
  let changePromise: Promise<void> | null = null
  let deactivationPromise: Promise<void> | null = null
  let generation = 0
  let signedOut = dependencies.signedOut === true
  const newTelegramLaunch = telegramLaunchId(dependencies.telegramInitData)
  let activeTelegramLaunch = newTelegramLaunch
  try {
    const storage = dependencies.sessionStorage
    signedOut ||= storage?.getItem(SIGNED_OUT_KEY) === 'true'
    if (signedOut && newTelegramLaunch !== null && storage?.getItem(TELEGRAM_SIGNED_OUT_KEY) !== newTelegramLaunch) {
      signedOut = false
    }
    if (activeTelegramLaunch === null && dependencies.telegramAccountId !== undefined) {
      activeTelegramLaunch = storage?.getItem(TELEGRAM_LAUNCH_KEY) ?? null
    }
  }
  catch { /* Storage can be unavailable; the in-memory guard still applies. */ }
  const channel = dependencies.createBroadcastChannel?.(AUTH_CHANNEL)

  if (signedOut) {
    endLocalSession()
  }

  channel?.addEventListener('message', (event: MessageEvent<unknown>) => {
    if (event.data === SESSION_ENDED_EVENT || (isRecord(event.data) && event.data.type === SESSION_ENDED_EVENT)) {
      endLocalSession()
      void dependencies.navigateTo?.('/login?signedOut=1')
    }
  })

  async function login(values: LoginValues, options: LoginOptions = {}): Promise<void> {
    if (logoutPromise || resetPromise || changePromise || deactivationPromise) {
      throw authenticationRequired()
    }
    const started = ++generation
    const apply = async (): Promise<void> => {
      if (started !== generation || logoutPromise || resetPromise || changePromise || deactivationPromise) {
        throw authenticationRequired()
      }
      const response = await dependencies.api<LoginResponse>(LOGIN_ENDPOINT, {
        method: 'POST',
        body: {
          email: values.email,
          password: values.password
        } satisfies LoginRequest
      })

      if (started !== generation) {
        throw authenticationRequired()
      }
      adoptSession(response)
    }
    const locks = dependencies.navigator?.locks
    if (locks) await locks.request(AUTH_REFRESH_LOCK, apply)
    else await apply()
    await dependencies.navigateTo?.(safeRedirectPath(options.redirectTo))
  }

  async function activate(token: string): Promise<void> {
    if (logoutPromise || resetPromise || changePromise || deactivationPromise) {
      throw authenticationRequired()
    }
    const started = generation

    const apply = async (): Promise<void> => {
      if (started !== generation || logoutPromise || resetPromise || changePromise || deactivationPromise) {
        throw authenticationRequired()
      }
      const response = await dependencies.api<LoginResponse>(ACTIVATE_ENDPOINT, {
        method: 'POST',
        body: { token }
      })
      if (started !== generation || logoutPromise || resetPromise || changePromise || deactivationPromise) {
        throw authenticationRequired()
      }
      ++generation
      adoptSession(response)
    }

    const locks = dependencies.navigator?.locks
    if (locks) await locks.request(AUTH_REFRESH_LOCK, apply)
    else await apply()
  }

  function adoptSession(response: LoginResponse): void {
    signedOut = false
    try {
      dependencies.sessionStorage?.removeItem(SIGNED_OUT_KEY)
    }
    catch { /* No credential is stored. */ }

    accessToken = response.accessToken
    dependencies.currentUser.setAuthenticated({
      id: response.user.id,
      name: response.user.name,
      email: response.user.email,
      isActive: response.user.isActive,
      locale: response.user.locale,
      createdAt: ''
    })
    bootstrapPromise = Promise.resolve()
  }

  async function bootstrap(): Promise<void> {
    if (signedOut) {
      return
    }
    if (bootstrapPromise) {
      return bootstrapPromise
    }

    bootstrapPromise = runBootstrap()
    return bootstrapPromise
  }

  async function retryBootstrap(): Promise<void> {
    if (signedOut) {
      return
    }
    bootstrapPromise = null
    return bootstrap()
  }

  async function runTelegramLaunch(endpoint: string, started: number): Promise<void> {
    const data = dependencies.telegramInitData
    if (data === undefined) throw authenticationRequired()
    const signIn = async (): Promise<void> => {
      if (started !== generation || signedOut) return
      const response = await dependencies.api<LoginResponse & { startParam?: string }>(endpoint, {
        method: 'POST',
        body: { initData: data }
      })
      if (started !== generation || signedOut) return
      telegramUserId = response.user.id
      dependencies.rememberTelegramAccount?.(telegramUserId)
      if (activeTelegramLaunch !== null) {
        try {
          dependencies.sessionStorage?.setItem(TELEGRAM_LAUNCH_KEY, activeTelegramLaunch)
        }
        catch { /* The launch remains known for the lifetime of this page. */ }
      }
      adoptSession(response)
      if (response.startParam) {
        await dependencies.continueTelegramLaunch?.(response.startParam)
      }
    }
    const locks = dependencies.navigator?.locks
    if (locks) await locks.request(AUTH_REFRESH_LOCK, signIn)
    else await signIn()
  }

  async function reactivateTelegram(): Promise<void> {
    if (signedOut) throw authenticationRequired()
    await runTelegramLaunch(TELEGRAM_REACTIVATE_ENDPOINT, generation)
  }

  async function runBootstrap(): Promise<void> {
    const started = generation
    try {
      if (dependencies.telegramInitData !== undefined) {
        await runTelegramLaunch(TELEGRAM_MINI_APP_ENDPOINT, started)
        return
      }

      const user = await refresh() ?? await authenticatedMe(accessToken)
      if (started !== generation || signedOut) {
        return
      }
      dependencies.currentUser.setAuthenticated(user)
    }
    catch (error: unknown) {
      if (started !== generation || signedOut) {
        return
      }
      const normalized = error instanceof ApiClientError
        ? error
        : new ApiClientError({
            kind: 'unknown',
            code: 'UNEXPECTED_CLIENT_ERROR',
            message: 'The session could not be checked.'
          })

      clearToken()

      if (dependencies.telegramInitData === undefined && (normalized.status === 401 || normalized.code === 'ACCOUNT_INACTIVE')) {
        dependencies.currentUser.setAnonymous()
        return
      }

      dependencies.currentUser.setError(normalized)
    }
  }

  async function protectedRequest<T>(path: string, options: ApiRequestOptions = {}): Promise<T> {
    if (signedOut) {
      throw authenticationRequired()
    }
    const started = generation
    if (!accessToken) {
      await bootstrap()
    }

    if (!accessToken) {
      throw new ApiClientError({
        kind: 'api',
        status: 401,
        code: 'AUTHENTICATION_REQUIRED',
        message: 'Authentication is required.'
      })
    }

    try {
      const result = await dependencies.api<T>(path, { ...options, accessToken })
      if (started !== generation || signedOut) {
        throw authenticationRequired()
      }
      return result
    }
    catch (error: unknown) {
      const normalized = error instanceof ApiClientError ? error : null
      if (normalized?.status !== 401 || normalized.code === 'INVALID_CREDENTIALS') {
        throw error
      }
    }

    if (started !== generation || signedOut) {
      throw authenticationRequired()
    }

    const profile = await refresh()
    if (started !== generation || signedOut) throw authenticationRequired()

    if (!accessToken) {
      endSession()
      throw new ApiClientError({
        kind: 'api',
        status: 401,
        code: 'AUTHENTICATION_REQUIRED',
        message: 'Authentication is required.'
      })
    }

    if (profile && path === ME_ENDPOINT && (options.method ?? 'GET').toUpperCase() === 'GET') {
      return profile as T
    }

    try {
      const result = await dependencies.api<T>(path, { ...options, accessToken })
      if (started !== generation || signedOut) {
        throw authenticationRequired()
      }
      return result
    }
    catch (error: unknown) {
      endSessionOnUnauthorized(error, started)
      throw error
    }
  }

  function endSessionOnUnauthorized(error: unknown, started: number): void {
    if (started === generation && !signedOut && error instanceof ApiClientError && error.status === 401 && error.code !== 'INVALID_CREDENTIALS') {
      endSession()
    }
  }

  async function authenticatedMe(token: string | null): Promise<CurrentUser> {
    if (!token) {
      throw new ApiClientError({
        kind: 'api',
        status: 401,
        code: 'AUTHENTICATION_REQUIRED',
        message: 'Authentication is required.'
      })
    }

    return await dependencies.api<CurrentUser>(ME_ENDPOINT, {
      method: 'GET',
      accessToken: token
    })
  }

  async function refresh(): Promise<CurrentUser | null> {
    if (signedOut) {
      throw authenticationRequired()
    }
    if (refreshPromise) {
      return refreshPromise
    }

    refreshPromise = coordinatedRefresh().finally(() => {
      refreshPromise = null
    })

    return refreshPromise
  }

  async function coordinatedRefresh(): Promise<CurrentUser | null> {
    const started = generation
    const locks = dependencies.navigator?.locks

    if (!locks) {
      throw new ApiClientError({
        kind: 'unknown',
        code: 'WEB_LOCKS_UNAVAILABLE',
        message: 'Session refresh cannot be coordinated in this browser.'
      })
    }

    return locks.request(AUTH_REFRESH_LOCK, async () => {
      if (started !== generation || signedOut) {
        throw authenticationRequired()
      }
      const csrfToken = readCsrfCookie(dependencies.document)
      const response = await dependencies.api<RefreshResponse>(REFRESH_ENDPOINT, {
        method: 'POST',
        ...(csrfToken
          ? {
              headers: {
                'X-CSRF-Token': csrfToken
              }
            }
          : {})
      })
      // A cookie may now belong to another tab's account. Never replay a
      // protected request (in particular a guest claim) as a different person.
      const expected = telegramUserId ?? dependencies.currentUser.state.value.user?.id
      if (started !== generation || signedOut) throw authenticationRequired()
      let profile: CurrentUser | null = null
      if (expected) {
        try {
          profile = await authenticatedMe(response.accessToken)
        }
        catch (error: unknown) {
          endSessionOnUnauthorized(error, started)
          throw error
        }
      }
      if (started !== generation || signedOut) throw authenticationRequired()
      if (expected && profile?.id !== expected) {
        const error = telegramUserId ? telegramAuthenticationFailed() : authenticationRequired()
        clearToken()
        dependencies.currentUser.setError(error)
        throw error
      }
      accessToken = response.accessToken
      return profile
    })
  }

  function telegramAuthenticationFailed(): ApiClientError {
    return new ApiClientError({
      kind: 'api',
      status: 401,
      code: 'TELEGRAM_AUTHENTICATION_FAILED',
      message: 'The Telegram session could not be verified.'
    })
  }

  function logout(): Promise<void> {
    return logoutAction(false)
  }

  function resetPassword(token: string, newPassword: string): Promise<void> {
    if (resetPromise) {
      return resetPromise
    }
    const apply = async (): Promise<void> => {
      await dependencies.api<undefined>(PASSWORD_RESET_ENDPOINT, {
        method: 'POST',
        body: { token, newPassword },
        onResponse: ({ response }) => {
          if (response.status >= 200 && response.status < 300 && response.status !== 204) {
            throw new ApiClientError({ kind: 'unknown', code: 'PASSWORD_RESET_UNCONFIRMED', message: 'Password reset was not confirmed.' })
          }
        }
      })
      endLocalSession()
      channel?.postMessage({ type: SESSION_ENDED_EVENT })
      await dependencies.navigateTo?.('/login?signedOut=1&passwordReset=1')
    }
    // Serialize cookie clearing with refresh. Recovery also works without an existing session or Web Locks.
    const coordinated = async (): Promise<void> => {
      const locks = dependencies.navigator?.locks
      if (locks) await locks.request(AUTH_REFRESH_LOCK, apply)
      else await apply()
    }
    resetPromise = coordinated().finally(() => {
      resetPromise = null
    })
    return resetPromise
  }

  function changePassword(currentPassword: string, newPassword: string): Promise<void> {
    if (changePromise) return changePromise
    const apply = async (): Promise<void> => {
      if (signedOut || logoutPromise || resetPromise) throw authenticationRequired()
      const started = generation
      if (!accessToken) await bootstrap()
      const locks = dependencies.navigator?.locks
      if (!locks) {
        throw new ApiClientError({ kind: 'unknown', code: 'WEB_LOCKS_UNAVAILABLE', message: 'Password change cannot be coordinated in this browser.' })
      }
      await locks.request(AUTH_REFRESH_LOCK, async () => {
        if (started !== generation || signedOut || !accessToken) throw authenticationRequired()
        const send = async (): Promise<void> => {
          await dependencies.api<undefined>(PASSWORD_CHANGE_ENDPOINT, {
            method: 'POST',
            accessToken,
            body: { currentPassword, newPassword },
            onResponse: ({ response }) => {
              if (response.status >= 200 && response.status < 300 && response.status !== 204) {
                throw new ApiClientError({ kind: 'unknown', code: 'PASSWORD_CHANGE_UNCONFIRMED', message: 'Password change was not confirmed.' })
              }
            }
          })
        }
        try {
          await send()
        }
        catch (error: unknown) {
          // A credential denial is a form error, with no refresh or command retry.
          if (!(error instanceof ApiClientError) || error.status !== 401 || error.code !== 'AUTHENTICATION_REQUIRED') throw error
          if (started !== generation || signedOut) throw authenticationRequired()
          try {
            // Already holding the common lock; do not enter coordinatedRefresh again.
            const bearer = await logoutRefresh()
            if (started !== generation || signedOut) throw authenticationRequired()
            accessToken = bearer
            await send()
          }
          catch (retryError: unknown) {
            if (retryError instanceof ApiClientError && retryError.status === 401 && retryError.code !== 'INVALID_CREDENTIALS') {
              endLocalSession()
              await dependencies.navigateTo?.('/login?signedOut=1')
            }
            throw retryError
          }
        }
        endLocalSession()
        channel?.postMessage({ type: SESSION_ENDED_EVENT })
        await dependencies.navigateTo?.('/login?signedOut=1&passwordChanged=1')
      })
    }
    changePromise = apply().finally(() => {
      changePromise = null
    })
    return changePromise
  }

  function logoutAll(): Promise<void> {
    return logoutAction(true)
  }

  function deactivateAccount(currentPassword: string): Promise<void> {
    return performDeactivation(ACCOUNT_DEACTIVATE_ENDPOINT, '/activate?deactivated=1', { currentPassword })
  }

  function deactivateWithTelegram(): Promise<void> {
    return performDeactivation(TELEGRAM_DEACTIVATE_ENDPOINT, '/login?signedOut=1&deactivated=1')
  }

  function performDeactivation(endpoint: string, destination: string, body?: { currentPassword: string }): Promise<void> {
    if (deactivationPromise) return deactivationPromise
    const apply = async (): Promise<void> => {
      if (signedOut || logoutPromise || resetPromise || changePromise) throw authenticationRequired()
      const started = generation
      if (!accessToken) await bootstrap()
      const locks = dependencies.navigator?.locks
      if (!locks) {
        throw new ApiClientError({ kind: 'unknown', code: 'WEB_LOCKS_UNAVAILABLE', message: 'Account deactivation cannot be coordinated in this browser.' })
      }
      await locks.request(AUTH_REFRESH_LOCK, async () => {
        if (started !== generation || signedOut || !accessToken) throw authenticationRequired()
        const send = async (): Promise<void> => {
          await dependencies.api<undefined>(endpoint, {
            method: 'POST',
            accessToken,
            ...(body ? { body } : {}),
            onResponse: ({ response }) => {
              if (response.status >= 200 && response.status < 300 && response.status !== 204) {
                throw new ApiClientError({ kind: 'unknown', code: 'ACCOUNT_DEACTIVATION_UNCONFIRMED', message: 'Account deactivation was not confirmed.' })
              }
            }
          })
        }
        try {
          await send()
        }
        catch (error: unknown) {
          if (!(error instanceof ApiClientError) || error.status !== 401 || error.code !== 'AUTHENTICATION_REQUIRED') throw error
          if (started !== generation || signedOut) throw authenticationRequired()
          try {
            accessToken = await logoutRefresh()
            if (started !== generation || signedOut) throw authenticationRequired()
            await send()
          }
          catch (retryError: unknown) {
            if (retryError instanceof ApiClientError && retryError.status === 401 && retryError.code !== 'INVALID_CREDENTIALS') {
              endLocalSession()
              await dependencies.navigateTo?.('/login?signedOut=1')
            }
            throw retryError
          }
        }
        endLocalSession()
        channel?.postMessage({ type: SESSION_ENDED_EVENT })
        await dependencies.navigateTo?.(destination)
      })
    }
    deactivationPromise = apply().finally(() => {
      deactivationPromise = null
    })
    return deactivationPromise
  }

  function logoutAction(all: boolean): Promise<void> {
    if (logoutPromise) {
      return logoutPromise
    }
    const token = accessToken
    endLocalSession()
    const started = generation
    logoutPromise = performLogout(all, token, started).finally(() => {
      logoutPromise = null
    })
    return logoutPromise
  }

  async function performLogout(all: boolean, token: string | null, started: number): Promise<void> {
    try {
      const locks = dependencies.navigator?.locks
      if (!locks) {
        throw authenticationRequired()
      }
      await locks.request(AUTH_REFRESH_LOCK, async () => {
        if (started !== generation) {
          throw authenticationRequired()
        }
        if (!all) {
          const csrfToken = readCsrfCookie(dependencies.document)
          await dependencies.api<undefined>(LOGOUT_ENDPOINT, {
            method: 'POST',
            onResponse: requireLogoutSuccess,
            ...(csrfToken ? { headers: { 'X-CSRF-Token': csrfToken } } : {})
          })
          return
        }

        let bearer = token
        let refreshed = false
        if (!bearer) {
          bearer = await logoutRefresh()
          refreshed = true
        }
        if (started !== generation) {
          throw authenticationRequired()
        }
        try {
          await dependencies.api<undefined>(LOGOUT_ALL_ENDPOINT, { method: 'POST', accessToken: bearer, onResponse: requireLogoutSuccess })
        }
        catch (error: unknown) {
          if (!(error instanceof ApiClientError) || error.status !== 401 || refreshed) {
            throw error
          }
          if (started !== generation) {
            throw authenticationRequired()
          }
          bearer = await logoutRefresh()
          if (started !== generation) {
            throw authenticationRequired()
          }
          await dependencies.api<undefined>(LOGOUT_ALL_ENDPOINT, { method: 'POST', accessToken: bearer, onResponse: requireLogoutSuccess })
        }
      })
    }
    catch {
      await dependencies.navigateTo?.(`/logout?scope=${all ? 'all' : 'current'}`)
      throw new ApiClientError({
        kind: 'unknown',
        code: 'LOGOUT_UNCONFIRMED',
        message: 'You are signed out here. We could not confirm sign-out on the server.'
      })
    }
    channel?.postMessage({ type: SESSION_ENDED_EVENT })
    await dependencies.navigateTo?.('/login?signedOut=1')
  }

  async function logoutRefresh(): Promise<string> {
    const csrfToken = readCsrfCookie(dependencies.document)
    const response = await dependencies.api<RefreshResponse>(REFRESH_ENDPOINT, {
      method: 'POST',
      ...(csrfToken ? { headers: { 'X-CSRF-Token': csrfToken } } : {})
    })
    if (telegramUserId && (await authenticatedMe(response.accessToken)).id !== telegramUserId) throw telegramAuthenticationFailed()
    return response.accessToken
  }

  function requireLogoutSuccess({ response }: { response: { status: number } }): void {
    if (response.status >= 200 && response.status < 300 && response.status !== 204) {
      throw new ApiClientError({ kind: 'unknown', code: 'LOGOUT_UNCONFIRMED', message: 'Server sign-out was not confirmed.' })
    }
  }

  function endSession(): void {
    endLocalSession()
  }

  function endLocalSession(): void {
    ++generation
    signedOut = true
    clearToken()
    bootstrapPromise = Promise.resolve()
    dependencies.currentUser.setAnonymous()
    try {
      dependencies.sessionStorage?.setItem(SIGNED_OUT_KEY, 'true')
      if (activeTelegramLaunch !== null) {
        dependencies.sessionStorage?.setItem(TELEGRAM_SIGNED_OUT_KEY, activeTelegramLaunch)
      }
    }
    catch { /* This marker contains no token or user data. */ }
  }

  function authenticationRequired(): ApiClientError {
    return new ApiClientError({ kind: 'api', status: 401, code: 'AUTHENTICATION_REQUIRED', message: 'Authentication is required.' })
  }

  function clearToken(): void {
    accessToken = null
  }

  return {
    bootstrap,
    retryBootstrap,
    login,
    activate,
    protectedRequest,
    logout,
    logoutAll,
    resetPassword,
    changePassword,
    deactivateAccount,
    deactivateWithTelegram,
    reactivateTelegram
  }
}

function isRecord(value: unknown): value is Record<string, unknown> {
  return typeof value === 'object' && value !== null
}
