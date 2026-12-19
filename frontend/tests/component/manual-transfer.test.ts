import { selectValue } from '../helpers/select'
import { config, enableAutoUnmount, flushPromises } from '@vue/test-utils'
import { mockNuxtImport, mountSuspended } from '@nuxt/test-utils/runtime'
import { afterAll, afterEach, beforeEach, describe, expect, it, vi } from 'vitest'
import CreateManualTransferForm from '../../app/components/CreateManualTransferForm.vue'
import ManageManualTransfer from '../../app/components/ManageManualTransfer.vue'
import ConnectCard from '../../app/pages/connects/[id].vue'
import TransferCard from '../../app/pages/transfers/[id].vue'
import { ApiClientError } from '../../app/utils/api-error'

enableAutoUnmount(afterEach)

const { auth } = vi.hoisted(() => ({ auth: { protectedRequest: vi.fn(), bootstrap: vi.fn() } }))
mockNuxtImport('useNuxtApp', original => () => new Proxy(original(), {
  get(target, property, receiver) {
    if (property === '$auth') return auth
    return Reflect.get(target, property, receiver)
  }
}))
const self = { id: 'self', name: 'Alex', isActive: true }
const other = { id: 'other', name: 'Boris', isActive: true }
const connect = { id: 'connect', otherUser: other, balanceAmount: 501, canCreateDebt: true, canCreateTransfer: true, createdAt: '2026-10-11T12:00:00Z' }
const transfer = { id: 'manual', connectId: 'connect', sender: other, receiver: self, amount: 700, type: 'MANUAL', createdBy: self, debtReference: null, relatedTransferId: null, isDeleted: false, canEdit: true, canDelete: true, version: 1, createdAt: connect.createdAt }
afterAll(() => {
  delete config.global.stubs.RelatedShareSelector
})
function signedIn(id = 'self'): void {
  useCurrentUser().setAuthenticated({ id, name: 'Alex', email: 'private@example.test', isActive: true, createdAt: connect.createdAt })
}
async function mountForm() {
  const wrapper = await mountSuspended(CreateManualTransferForm, { props: { connect } })
  signedIn()
  await flushPromises()
  return wrapper
}
async function fill(wrapper: Awaited<ReturnType<typeof mountForm>>): Promise<void> {
  await selectValue(wrapper, 'payment-direction', 'other')
  await wrapper.get('#payment-amount').setValue('7.00')
}
function expectIncomingPayment(wrapper: Awaited<ReturnType<typeof mountSuspended>>): void {
  const item = wrapper.get('.transfer-history__item')
  const link = item.get('a[href="/transfers/manual"]')
  expect(link.text()).toBe('Payment')
  expect(link.attributes('aria-label')).toBe('Payment · €7.00')
  expect(item.get('.transfer-history__details').text()).toContain('Boris → Alex')
  expect(item.get('.transfer-history__amount--incoming').text()).toBe('€7.00')
}
describe('manual payment components', () => {
  beforeEach(() => {
    config.global.stubs.RelatedShareSelector = true
    auth.protectedRequest.mockReset().mockResolvedValue(transfer)
    auth.bootstrap.mockReset().mockResolvedValue(undefined)
    signedIn()
  })
  it('selects a related share without exposing an unavailable expense', async () => {
    config.global.stubs.RelatedShareSelector = false
    const share = { ...transfer, id: 'share', type: 'DEBT_SHARE', debtReference: { id: 'hidden', isAccessible: false }, amount: 501 }
    auth.protectedRequest.mockImplementation(async (_path, options) => options?.method === 'POST'
      ? transfer
      : { items: [share], pagination: { nextCursor: null, hasMore: false } })
    const wrapper = await mountForm()
    await wrapper.get('#related-share').trigger('focus')
    expect(wrapper.text()).toContain('Expense unavailable')
    expect(wrapper.text()).not.toContain('hidden')
    await selectValue(wrapper, 'related-share', 'share')
    expect(wrapper.get('#payment-amount').element).toHaveProperty('value', '5.01')
    await wrapper.get('#payment-amount').setValue('7.00')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/connects/connect/transfers', expect.objectContaining({
      body: expect.objectContaining({ relatedTransferId: 'share', amount: 700 })
    }))
    wrapper.unmount()
  })
  it('validates, previews overpayment and guards double submission until confirmed', async () => {
    let resolve: (value: unknown) => void = () => undefined
    auth.protectedRequest.mockImplementation(() => new Promise((done) => {
      resolve = done
    }))
    const wrapper = await mountForm()
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).not.toHaveBeenCalled()
    await fill(wrapper)
    expect(wrapper.text()).toContain('Expected balance: -€1.99')
    expect(wrapper.text()).toContain('You would owe them')
    await wrapper.get('form').trigger('submit')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledTimes(1)
    expect(wrapper.emitted('created')).toBeUndefined()
    expect(auth.protectedRequest.mock.calls[0]![1].body).toEqual({ senderId: 'other', receiverId: 'self', amount: 700, currency: 'EUR' })
    resolve(transfer)
    await flushPromises()
    expect(wrapper.emitted('created')).toEqual([[transfer]])
    wrapper.unmount()
  })
  it.each([null, 500])('explicitly retries the identical frozen payment after uncertain %s', async (status) => {
    auth.protectedRequest.mockRejectedValueOnce(new ApiClientError({ kind: status === null ? 'network' : 'api', status, code: 'INTERNAL_SERVER_ERROR', message: 'Unsafe SQL trace' })).mockResolvedValue(transfer)
    const wrapper = await mountForm()
    await fill(wrapper)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('Retry same payment')
    expect(wrapper.text()).not.toContain('SQL')
    expect(wrapper.get('fieldset').attributes('disabled')).toBeDefined()
    expect(auth.protectedRequest).toHaveBeenCalledTimes(1)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest.mock.calls[0]).toEqual(auth.protectedRequest.mock.calls[1])
    expect(wrapper.emitted('created')).toHaveLength(1)
    wrapper.unmount()
  })
  it('uses a fresh key for a corrected definitively rejected command', async () => {
    auth.protectedRequest.mockRejectedValueOnce(new ApiClientError({ kind: 'api', status: 422, code: 'VALIDATION_ERROR', message: 'Unsafe details' })).mockResolvedValue(transfer)
    const wrapper = await mountForm()
    await fill(wrapper)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.get('fieldset').attributes('disabled')).toBeUndefined()
    await wrapper.get('#payment-amount').setValue('8.00')
    await selectValue(wrapper, 'payment-direction', 'you')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const [first, second] = auth.protectedRequest.mock.calls
    expect(first![1].headers['Idempotency-Key']).not.toEqual(second![1].headers['Idempotency-Key'])
    expect(second![1].body).toEqual({ senderId: 'self', receiverId: 'other', amount: 800, currency: 'EUR' })
    wrapper.unmount()
  })
  it.each(['session', 'connect', 'unmount'])('discards late success after %s changes', async (change) => {
    let resolve: (value: unknown) => void = () => undefined
    auth.protectedRequest.mockImplementation(() => new Promise((done) => {
      resolve = done
    }))
    const wrapper = await mountForm()
    await fill(wrapper)
    await wrapper.get('form').trigger('submit')
    if (change === 'session') signedIn('new-user')
    else if (change === 'connect') await wrapper.setProps({ connect: { ...connect, id: 'other-connect' } })
    else wrapper.unmount()
    await flushPromises()
    resolve(transfer)
    await flushPromises()
    expect(wrapper.emitted('created')).toBeUndefined()
    if (change !== 'unmount') wrapper.unmount()
  })
  it('refreshes balance and operations from the server after a confirmed payment', async () => {
    let created = false
    auth.protectedRequest.mockImplementation(async (path, options) => {
      if (options?.method === 'POST') {
        created = true
        return transfer
      }
      if (path === '/v1/connects/connect') return { ...connect, balanceAmount: created ? -199 : 501 }
      return { items: created ? [transfer] : [], pagination: { nextCursor: null, hasMore: false } }
    })
    const wrapper = await mountSuspended(ConnectCard, { route: '/connects/connect' })
    signedIn()
    await flushPromises()
    expect(wrapper.get('.connect-balance__amount').text()).toBe('€5.01')
    expect(wrapper.text()).toContain('They owe you')
    expect((wrapper.get('dialog').element as HTMLDialogElement).open).toBe(false)
    await wrapper.findAll('button').find(button => button.text() === 'Make a payment')!.trigger('click')
    await flushPromises()
    expect((wrapper.get('dialog').element as HTMLDialogElement).open).toBe(true)
    await selectValue(wrapper, 'payment-direction', 'other')
    await wrapper.get('#payment-amount').setValue('7.00')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('Payment recorded')
    expect(wrapper.get('.connect-balance__amount').text()).toBe('-€1.99')
    expect(wrapper.text()).toContain('You owe them')
    expect((wrapper.get('dialog').element as HTMLDialogElement).open).toBe(false)
    expectIncomingPayment(wrapper)
    expect(auth.protectedRequest.mock.calls.filter(call => call[0] === '/v1/connects/connect').length).toBeGreaterThanOrEqual(2)
    expect(auth.protectedRequest.mock.calls.filter(call => call[0] === '/v1/connects/connect/transfers' && call[1]?.method !== 'POST').length).toBeGreaterThanOrEqual(2)
    expect(wrapper.text()).not.toContain('private@example.test')
    wrapper.unmount()
  })
  it('opens as a dialog, preserves a draft across close and restores trigger focus', async () => {
    auth.protectedRequest.mockImplementation(async path => path === '/v1/connects/connect'
      ? connect
      : { items: [], pagination: { nextCursor: null, hasMore: false } })
    const wrapper = await mountSuspended(ConnectCard, { route: '/connects/connect' })
    signedIn()
    await flushPromises()
    const trigger = wrapper.findAll('button').find(button => button.text() === 'Make a payment')!
    const directionFocus = vi.spyOn(wrapper.get('#payment-direction').element as HTMLInputElement, 'focus')
    const triggerFocus = vi.spyOn(trigger.element as HTMLButtonElement, 'focus')
    await trigger.trigger('click')
    await flushPromises()
    const dialog = wrapper.get('dialog')
    expect((dialog.element as HTMLDialogElement).open).toBe(true)
    expect(directionFocus).toHaveBeenCalledOnce()
    await wrapper.get('#payment-amount').setValue('7.00')
    await dialog.trigger('cancel')
    await flushPromises()
    expect((dialog.element as HTMLDialogElement).open).toBe(false)
    expect(triggerFocus).toHaveBeenCalledOnce()
    await trigger.trigger('click')
    await flushPromises()
    expect(wrapper.get('#payment-amount').element.value).toBe('7.00')
    await wrapper.get('button[aria-label="Close"]').trigger('click')
    expect((dialog.element as HTMLDialogElement).open).toBe(false)
    wrapper.unmount()
  })
  it('preserves the identical retry after an uncertain payment while the dialog is closed', async () => {
    let attempts = 0
    auth.protectedRequest.mockImplementation(async (path, options) => {
      if (options?.method === 'POST') {
        if (++attempts === 1) throw new ApiClientError({ kind: 'network', code: 'NETWORK_ERROR', message: 'Unsafe details' })
        return transfer
      }
      if (path === '/v1/connects/connect') return connect
      return { items: [], pagination: { nextCursor: null, hasMore: false } }
    })
    const wrapper = await mountSuspended(ConnectCard, { route: '/connects/connect' })
    signedIn()
    await flushPromises()
    const trigger = wrapper.findAll('button').find(button => button.text() === 'Make a payment')!
    await trigger.trigger('click')
    await selectValue(wrapper, 'payment-direction', 'other')
    await wrapper.get('#payment-amount').setValue('7.00')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('Retry same payment')
    const firstPost = auth.protectedRequest.mock.calls.find(call => call[1]?.method === 'POST')!
    await wrapper.get('button[aria-label="Close"]').trigger('click')
    await trigger.trigger('click')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const posts = auth.protectedRequest.mock.calls.filter(call => call[1]?.method === 'POST')
    expect(posts).toHaveLength(2)
    expect(posts[1]).toEqual(firstPost)
    expect(wrapper.text()).toContain('Payment recorded')
    wrapper.unmount()
  })
  it('hides the form for an inactive counterpart while preserving history', async () => {
    auth.protectedRequest.mockImplementation(async path => path === '/v1/connects/connect'
      ? { ...connect, otherUser: { ...other, isActive: false }, canCreateTransfer: false, canCreateDebt: false }
      : { items: [transfer], pagination: { nextCursor: null, hasMore: false } })
    const wrapper = await mountSuspended(ConnectCard, { route: '/connects/connect' })
    signedIn()
    await flushPromises()
    expect(wrapper.find('form').exists()).toBe(false)
    expect(wrapper.text()).toContain('This account is inactive')
    expectIncomingPayment(wrapper)
    wrapper.unmount()
  })
})

describe('manual payment correction components', () => {
  beforeEach(() => {
    config.global.stubs.RelatedShareSelector = true
    auth.protectedRequest.mockReset().mockResolvedValue(transfer)
    auth.bootstrap.mockReset().mockResolvedValue(undefined)
    signedIn()
  })

  it('prefills the selected share when editing and leaves the amount editable', async () => {
    config.global.stubs.RelatedShareSelector = false
    const share = { ...transfer, id: 'share', sender: self, receiver: other, type: 'DEBT_SHARE', amount: 501 }
    auth.protectedRequest.mockImplementation(async (_path, options) => options?.method === 'PUT'
      ? transfer
      : { items: [share], pagination: { nextCursor: null, hasMore: false } })
    const wrapper = await mountSuspended(ManageManualTransfer, { props: { transfer, etag: '"7"' } })
    signedIn()
    await flushPromises()
    await wrapper.get('button').trigger('click')
    await wrapper.findAll('button').find(button => button.text().includes('Link an expense share'))!.trigger('click')
    await flushPromises()
    await selectValue(wrapper, 'related-share', 'share')
    expect(wrapper.get('#edit-payment-amount').element).toHaveProperty('value', '5.01')
    await wrapper.get('#edit-payment-amount').setValue('3.00')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/transfers/manual', expect.objectContaining({ body: expect.objectContaining({ amount: 300, relatedTransferId: 'share' }) }))
    wrapper.unmount()
  })

  it.each([true, false])('edits a payment linked to an expense, detach=%s', async (detach) => {
    const historical = {
      ...transfer, type: 'MANUAL' as const, relatedDebtId: 'd1', currency: 'EUR', settlementRate: '100', shareCurrency: 'RSD',
      shareRemainingAmount: 0, availableBeforePayment: 50000, creditedAmount: 50000,
      debtReference: { id: 'd1', isAccessible: false }
    }
    const wrapper = await mountSuspended(ManageManualTransfer, { props: { transfer: historical, etag: '"7"' } })
    await wrapper.get('button').trigger('click')
    await flushPromises()
    await wrapper.get('#edit-payment-amount').setValue('8')
    expect(wrapper.text()).toContain('Overpayment · €3.00')
    expect(wrapper.text()).toContain('Related expense unavailable')
    if (detach) await wrapper.findAll('button').find(button => button.text() === 'Unlink expense')!.trigger('click')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/transfers/manual', expect.objectContaining({
      body: { senderId: 'other', receiverId: 'self', amount: 800, ...(detach ? { relatedDebtId: null } : {}) }
    }))
  })

  it('can clear an existing historical share link while editing', async () => {
    config.global.stubs.RelatedShareSelector = false
    const historical = { ...transfer, relatedTransferId: 'old-share' }
    auth.protectedRequest.mockImplementation(async (_path, options) => options?.method === 'PUT'
      ? transfer
      : { items: [], pagination: { nextCursor: null, hasMore: false } })
    const wrapper = await mountSuspended(ManageManualTransfer, { props: { transfer: historical, etag: '"7"' } })
    await wrapper.get('button').trigger('click')
    await wrapper.findAll('button').find(button => button.text() === 'Change related expense share')!.trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Previously linked expense share')
    await selectValue(wrapper, 'related-share', '')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/transfers/manual', expect.objectContaining({
      body: expect.objectContaining({ relatedTransferId: null })
    }))
    wrapper.unmount()
  })

  it('edits amount and direction once with the actual If-Match and then reloads', async () => {
    let resolve: (value?: unknown) => void = () => undefined
    auth.protectedRequest.mockImplementation((_path, options) => new Promise((done) => {
      options?.onResponse?.({ response: { status: 200 } })
      resolve = done
    }))
    const wrapper = await mountSuspended(ManageManualTransfer, { props: { transfer, etag: '"7"' } })
    await wrapper.get('button').trigger('click')
    await selectValue(wrapper, 'edit-payment-direction', 'self')
    await wrapper.get('#edit-payment-amount').setValue('8.00')
    await wrapper.get('form').trigger('submit')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledTimes(1)
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/transfers/manual', expect.objectContaining({ method: 'PUT', headers: { 'If-Match': '"7"' }, body: { senderId: 'self', receiverId: 'other', amount: 800 } }))
    resolve()
    await flushPromises()
    expect(wrapper.emitted('reload')).toHaveLength(1)
    wrapper.unmount()
  })

  it('requires a separate irreversible confirmation before one DELETE', async () => {
    auth.protectedRequest.mockImplementation(async (_path, options) => {
      options?.onResponse?.({ response: { status: 204 } })
    })
    const wrapper = await mountSuspended(ManageManualTransfer, { props: { transfer, etag: '"7"' } })
    await wrapper.findAll('button').find(button => button.text() === 'Remove payment')!.trigger('click')
    expect(auth.protectedRequest).not.toHaveBeenCalled()
    expect(wrapper.get('[role="alertdialog"]').text()).toContain('cannot be undone')
    await wrapper.findAll('button').find(button => button.text() === 'Yes, remove payment')!.trigger('click')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/transfers/manual', expect.objectContaining({ method: 'DELETE', headers: { 'If-Match': '"7"' } }))
    expect(wrapper.emitted('removed')).toEqual([['incoming']])
    wrapper.unmount()
  })

  it.each([
    [409, 'VERSION_CONFLICT', 'Someone changed this payment'],
    [null, 'NETWORK_ERROR', 'The result is not confirmed'],
    [409, 'TRANSFER_FROZEN', 'This payment can no longer be changed']
  ])('blocks %s/%s until an explicit reload', async (status, code, message) => {
    auth.protectedRequest.mockRejectedValue(new ApiClientError({ kind: status === null ? 'network' : 'api', status: status as number | null, code: code as string, message: 'Internal detail' }))
    const wrapper = await mountSuspended(ManageManualTransfer, { props: { transfer, etag: '"7"' } })
    await wrapper.get('button').trigger('click')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain(message)
    expect(wrapper.text()).not.toContain('Internal detail')
    expect(wrapper.findAll('button').some(button => button.text() === 'Reload payment')).toBe(true)
    await wrapper.findAll('button').find(button => button.text() === 'Reload payment')!.trigger('click')
    expect(wrapper.emitted('reload')).toHaveLength(1)
    wrapper.unmount()
  })

  it('renders writer actions only for an editable manual response with an actual ETag', async () => {
    auth.protectedRequest.mockImplementation(async (_path, options) => {
      options?.onResponse?.({ response: { ok: true, headers: new Headers({ ETag: '"1"' }) } })
      return transfer
    })
    const wrapper = await mountSuspended(TransferCard, { route: '/transfers/manual' })
    signedIn()
    await flushPromises()
    expect(wrapper.findAll('button').some(button => button.text() === 'Edit payment')).toBe(true)
    signedIn('other')
    await flushPromises()
    expect(wrapper.findAll('button').some(button => button.text() === 'Edit payment')).toBe(false)
    wrapper.unmount()
  })
})
