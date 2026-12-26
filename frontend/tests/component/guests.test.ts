import { enableAutoUnmount, flushPromises, type VueWrapper } from '@vue/test-utils'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import CreateInvitation from '../../app/components/CreateInvitation.vue'
import GuestManager from '../../app/components/GuestManager.vue'
import Connection from '../../app/pages/connects/[id].vue'
import GuestPage from '../../app/pages/guest.vue'
import { ApiClientError } from '../../app/utils/api-error'
import { recalledInvitation, rememberInvitation, takeInvitationFeedback } from '../../app/utils/connect-invitations'
import { rememberGuestInvitation, takeGuestInvitation } from '../../app/utils/guest-invitations'
import { readTelegramGuest } from '../../app/utils/telegram-launch'

enableAutoUnmount(afterEach)
const { auth, navigate } = vi.hoisted(() => ({
  auth: { protectedRequest: vi.fn(), bootstrap: vi.fn(), retryBootstrap: vi.fn() },
  navigate: vi.fn()
}))
mockNuxtImport('useNuxtApp', original => () => new Proxy(original(), {
  get(target, property, receiver) {
    return property === '$auth' ? auth : Reflect.get(target, property, receiver)
  }
}))
mockNuxtImport('navigateTo', () => navigate)

const guest = { id: 'guest', name: 'Alex', connectId: 'pair', invitationExpiresAt: null, pending: null }
const token = 'v1.' + 'x'.repeat(43)
const pending = { claimId: 'candidate', candidateName: 'Alex Example', expiresAt: '' }
const props = { guestId: guest.id }
function signedIn(id = 'viewer', locale: 'en' | 'ru' = 'en') {
  useCurrentUser().setAuthenticated({ id, locale, name: 'Person', email: 'profile@example.test', isActive: true, createdAt: '' })
}
function failure(code: string, status: number) {
  return new ApiClientError({ kind: 'api', code, status, message: 'Private details' })
}
function button(wrapper: VueWrapper, label: string) {
  const found = wrapper.findAll('button').find(button => button.text() === label)
  if (!found) throw new Error('Missing button ' + label)
  return found
}
function activeRequest() {
  return { ...guest, pending, invitationExpiresAt: pending.expiresAt }
}

beforeEach(() => {
  pending.expiresAt = new Date(Date.now() + 3600000).toISOString()
  auth.protectedRequest.mockReset()
  navigate.mockReset()
  takeGuestInvitation()
  takeInvitationFeedback()
  useState('telegram-mini-app', () => false).value = false
  Object.assign(useRuntimeConfig().public, { telegramBotUsername: 'EquoDemoBot' })
  signedIn()
})

describe('claiming guest history', () => {
  it('removes the web fragment, offers sign-in and registration and resumes only in this tab', async () => {
    useCurrentUser().setAnonymous()
    rememberInvitation('ordinary')
    const wrapper = await mountSuspended(GuestPage, { route: '/guest#' + token })
    await flushPromises()
    useCurrentUser().setAnonymous()
    await flushPromises()
    expect(useRouter().currentRoute.value.hash.length).toBe(0)
    expect(wrapper.html().includes(token)).toBe(false)
    expect(recalledInvitation()).toBeNull()
    expect(wrapper.get('a[href="/register"]').text()).toBe('Create an account')
    const login = wrapper.findAll('a').find(link => link.text() === 'Sign in')!
    expect(decodeURIComponent(login.attributes('href')!)).toBe('/login?redirect=/guest')
    await login.trigger('click')
    await flushPromises()
    expect(auth.protectedRequest).not.toHaveBeenCalled()
    wrapper.unmount()

    signedIn()
    const returned = await mountSuspended(GuestPage, { route: '/guest' })
    await flushPromises()
    expect(returned.text()).toContain('profile@example.test')
    expect(returned.text()).toContain('entire history')
    expect(takeGuestInvitation()).toBeNull()
    expect(auth.protectedRequest).not.toHaveBeenCalled()
  })

  it.each([false, true])('submits only on explicit intent, displays leading zeroes, clears on account change (Telegram %s)', async (miniApp) => {
    signedIn('viewer', 'ru')
    if (miniApp) rememberGuestInvitation(token)
    useState('telegram-mini-app', () => false).value = miniApp
    auth.protectedRequest.mockResolvedValueOnce({ ...pending, verificationCode: '012345' })
    const wrapper = await mountSuspended(GuestPage, { route: miniApp ? '/guest' : '/guest#' + token })
    await flushPromises()
    expect(auth.protectedRequest).not.toHaveBeenCalled()
    expect(wrapper.text()).toContain('ваш аккаунт получит всю историю')
    await button(wrapper, 'Это я').trigger('click')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledTimes(1)
    const [path, options] = auth.protectedRequest.mock.calls[0]!
    expect(path).toBe('/v1/guest-invitations/claim')
    expect(options.method).toBe('POST')
    expect(options.body.token === token).toBe(true)
    expect(wrapper.get('#guest-code').text()).toBe('012345')
    expect(wrapper.html().includes(token)).toBe(false)
    signedIn('other')
    await flushPromises()
    expect(wrapper.find('#guest-code').exists()).toBe(false)
    expect(wrapper.text()).not.toContain('That’s me')
  })

  it('discards late claim results and the original link after account change', async () => {
    let resolve: (v: unknown) => void = () => undefined
    auth.protectedRequest.mockImplementationOnce(() => new Promise((done) => {
      resolve = done
    }))
    const wrapper = await mountSuspended(GuestPage, { route: '/guest#' + token })
    await flushPromises()
    await button(wrapper, 'That’s me').trigger('click')
    signedIn('other')
    resolve({ ...pending, verificationCode: '012345' })
    await flushPromises()
    expect(wrapper.text()).not.toContain('That’s me')
    expect(wrapper.find('#guest-code').exists()).toBe(false)
  })

  it.each([
    ['TOKEN_EXPIRED', 410, 'request expired'],
    ['TOKEN_USED', 410, 'link has been used'],
    ['TOKEN_INVALIDATED', 410, 'no longer valid'],
    ['VALIDATION_ERROR', 422, 'own link'],
    ['NETWORK_ERROR', 502, 'could not verify']
  ] as const)('handles %s without automatically trying again', async (code, status, message) => {
    auth.protectedRequest.mockRejectedValueOnce(failure(code, status))
    const wrapper = await mountSuspended(GuestPage, { route: '/guest#' + token })
    await flushPromises()
    await button(wrapper, 'That’s me').trigger('click')
    await flushPromises()
    expect(wrapper.get('[role="alert"]').text()).toContain(message)
    expect(wrapper.text()).not.toMatch(/That’s me|Private details/)
    expect(auth.protectedRequest).toHaveBeenCalledTimes(1)
  })
})

describe('owner without an existing connection', () => {
  it('validates Unicode length and retries the frozen creation after an uncertain response', async () => {
    const wrapper = await mountSuspended(CreateInvitation, { props: { home: true } })
    await button(wrapper, 'Add someone without an account').trigger('click')
    for (const name of ['   ', 'я'.repeat(101)]) {
      await wrapper.get('#guest-name').setValue(name)
      await wrapper.get('form').trigger('submit')
      expect(wrapper.get('#guest-name-error').text()).toContain('100')
    }
    expect(auth.protectedRequest).not.toHaveBeenCalled()
    auth.protectedRequest.mockRejectedValueOnce(new Error('Private details')).mockResolvedValueOnce(guest)
    const name = '🙂'.repeat(100)
    await wrapper.get('#guest-name').setValue(' ' + name + ' ')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('#guest-name').attributes('disabled')).toBeDefined()
    expect(wrapper.text()).not.toContain('Private details')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledTimes(2)
    expect(auth.protectedRequest.mock.calls[0]).toEqual(['/v1/guests', {
      method: 'POST', body: { name }, headers: { 'Idempotency-Key': expect.any(String) }
    }])
    expect(auth.protectedRequest.mock.calls[1]).toEqual(auth.protectedRequest.mock.calls[0])
    expect(navigate).toHaveBeenCalledWith('/connects/pair')
  })

  it('hides management and new expenses for another user’s guest, while allowing payments', async () => {
    auth.protectedRequest.mockImplementation(async (path: string) => path.endsWith('/pair')
      ? { id: 'pair', canCreateDebt: false, canCreateTransfer: true, balanceAmount: 0, otherUser: { id: 'guest', name: 'Alex', isActive: true, isGuest: true } }
      : { items: [], pagination: { nextCursor: null } })
    const wrapper = await mountSuspended(Connection, { route: '/connects/pair' })
    await flushPromises()
    expect(wrapper.text()).toContain('No account')
    expect(wrapper.text()).toContain('Make a payment')
    expect(wrapper.text()).not.toMatch(/New expense|Link to an account/)
    expect(auth.protectedRequest.mock.calls.some(([path]) => path === '/v1/guests')).toBe(false)
  })
})

describe('guest invitation management', () => {
  it.each([false, true])('issues a private link, replaces it, copies it and revokes it (Telegram %s)', async (miniApp) => {
    useState('telegram-mini-app', () => false).value = miniApp
    const writeText = vi.fn()
    Object.defineProperty(navigator, 'clipboard', { configurable: true, value: { writeText } })
    auth.protectedRequest.mockResolvedValueOnce({ items: [guest] })
      .mockResolvedValueOnce({ token, expiresAt: pending.expiresAt })
      .mockResolvedValueOnce({ token: 'v2' + token.slice(2), expiresAt: pending.expiresAt })
      .mockResolvedValueOnce(undefined)
    const wrapper = await mountSuspended(GuestManager, { props })
    await flushPromises()
    await button(wrapper, 'Create link').trigger('click')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenLastCalledWith('/v1/guests/guest/invitations', { method: 'POST' })
    expect(wrapper.text()).toContain('Valid until')
    expect(wrapper.html().includes(token)).toBe(false)
    await button(wrapper, 'Copy link').trigger('click')
    await flushPromises()
    const copied = new URL(writeText.mock.calls[0]![0])
    if (miniApp) {
      expect(copied.host + copied.pathname).toBe('t.me/EquoDemoBot')
      expect(readTelegramGuest(copied.searchParams.get('startapp')!) === token).toBe(true)
    }
    else {
      expect(copied.pathname + copied.search).toBe('/guest')
      expect(copied.hash.slice(1) === token).toBe(true)
    }
    await button(wrapper, 'Replace link').trigger('click')
    await flushPromises()
    await button(wrapper, 'Copy link').trigger('click')
    await flushPromises()
    expect(writeText.mock.calls[0]![0] !== writeText.mock.calls[1]![0]).toBe(true)
    await button(wrapper, 'Revoke link').trigger('click')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenLastCalledWith('/v1/guests/guest/invitation', { method: 'DELETE' })
    expect(wrapper.text()).not.toContain('Copy link')
    expect(wrapper.text()).toContain('Link revoked')
  })

  it('refreshes a pending claim, requires a code and redirects to reread connections', async () => {
    signedIn('viewer', 'ru')
    auth.protectedRequest.mockResolvedValueOnce({ items: [{ ...guest, invitationExpiresAt: pending.expiresAt }] })
      .mockResolvedValueOnce({ items: [activeRequest()] })
      .mockRejectedValueOnce(failure('VALIDATION_ERROR', 422))
      .mockResolvedValueOnce({ status: 'linked' })
    const wrapper = await mountSuspended(GuestManager, { props })
    await flushPromises()
    await button(wrapper, 'Обновить статус').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain(pending.candidateName)
    expect(wrapper.text()).toContain('Отменить привязку нельзя')
    expect(wrapper.text()).not.toContain('Заменить ссылку')
    await wrapper.get('#guest-verification').setValue('123')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledTimes(2)
    await wrapper.get('#guest-verification').setValue('000000')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('После пяти ошибок')
    await wrapper.get('#guest-verification').setValue('012345')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenLastCalledWith('/v1/guests/guest/confirm', {
      method: 'POST', body: { claimId: pending.claimId, verificationCode: '012345' }
    })
    expect(navigate).toHaveBeenCalledWith('/connects', { replace: true })
    expect(takeInvitationFeedback()?.kind).toBe('success')
  })

  it.each([
    ['GUEST_CONFLICT', 409, 'histories overlap', true],
    ['MERGE_BUSY', 409, 'wait', true],
    ['TOKEN_INVALIDATED', 410, 'no longer valid', false],
    ['NETWORK_ERROR', 503, 'could not verify', false]
  ] as const)('handles %s without revealing details or silently repeating confirmation', async (error, status, text, retry) => {
    auth.protectedRequest.mockResolvedValueOnce({ items: [activeRequest()] }).mockRejectedValueOnce(failure(error, status))
    const wrapper = await mountSuspended(GuestManager, { props })
    await flushPromises()
    await wrapper.get('#guest-verification').setValue('012345')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain(text)
    expect(wrapper.text()).not.toContain('Private details')
    expect(wrapper.find('#guest-verification').exists()).toBe(retry)
    expect(auth.protectedRequest).toHaveBeenCalledTimes(2)
    expect(navigate).not.toHaveBeenCalled()
  })

  it('removes the expired request and its code input', async () => {
    pending.expiresAt = new Date(Date.now() - 1).toISOString()
    auth.protectedRequest.mockResolvedValueOnce({ items: [activeRequest()] })
    const wrapper = await mountSuspended(GuestManager, { props })
    await flushPromises()
    await new Promise(resolve => setTimeout(resolve, 10))
    expect(wrapper.text()).toContain('link expired')
    expect(wrapper.text()).not.toContain(pending.candidateName)
    expect(wrapper.find('#guest-verification').exists()).toBe(false)
  })
})
