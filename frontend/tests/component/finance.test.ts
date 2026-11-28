import {
  enableAutoUnmount, flushPromises
} from '@vue/test-utils'
import {
  mockNuxtImport, mountSuspended
} from '@nuxt/test-utils/runtime'
import {
  afterEach, beforeEach, describe, expect, it, vi
} from 'vitest'
import ReceiptDistribution from '../../app/components/ReceiptDistribution.vue'
import ReceiptEditor from '../../app/components/ReceiptEditor.vue'
import ReceiptScan from '../../app/components/ReceiptScan.vue'
import { editableLine } from '../../app/utils/receipt'
import CurrencySelect from '../../app/components/CurrencySelect.vue'
import CreateDebtForm from '../../app/components/CreateDebtForm.vue'
import NewDebtPage from '../../app/pages/debts/new.vue'
import ConnectPage from '../../app/pages/connects/[id].vue'
import DebtsPage from '../../app/pages/debts/index.vue'
import ConnectsPage from '../../app/pages/connects/index.vue'
import DebtCard from '../../app/pages/debts/[id]/index.vue'
import TransferCard from '../../app/pages/transfers/[id].vue'
import TransferHistory from '../../app/components/TransferHistory.vue'
import ConnectBalance from '../../app/components/ConnectBalance.vue'
import {
  ApiClientError
} from '../../app/utils/api-error'

enableAutoUnmount(afterEach)

const {
  auth, navigation
} = vi.hoisted(() => ({
  auth: {
    protectedRequest: vi.fn(), bootstrap: vi.fn()
  }, navigation: vi.fn()
}))
mockNuxtImport('useNuxtApp', original => () => new Proxy(original(), {
  get(target, property, receiver) {
    if (property === '$auth') return auth
    return Reflect.get(target, property, receiver)
  }
}))
mockNuxtImport('navigateTo', () => navigation)
const self = {
  id: 'self', name: 'Alex', isActive: true
}
const other = {
  id: 'other', name: 'Boris', isActive: true
}
const debt = {
  id: 'debt', title: 'Dinner', description: 'Food', totalAmount: 1001, payer: self, createdBy: self, participantCount: 2, shareAmount: 501, includePayerInSplit: true, canEdit: true, canDelete: true, isDeleted: false, version: 1, createdAt: '2026-10-11T12:00:00Z', participants: [{
    debtParticipantId: 'p0', user: self, isPayer: true, isAuthor: true, shareAmount: 501, transferId: null, connectId: null
  }, {
    debtParticipantId: 'p1', user: other, isPayer: false, isAuthor: false, shareAmount: 501, transferId: 'transfer', connectId: 'connect'
  }]
}
const transfer = {
  id: 'transfer', connectId: 'connect', sender: self, receiver: other, amount: 501, type: 'DEBT_SHARE', debtReference: {
    id: 'debt', isAccessible: true, title: 'Dinner', isDeleted: false
  }, createdBy: null, relatedTransferId: null, isDeleted: false, canEdit: false, canDelete: false, version: 1, createdAt: debt.createdAt
}
const page = (items: unknown[], nextCursor: string | null = null) => ({
  items, pagination: {
    nextCursor, hasMore: !!nextCursor
  }
})
function signedIn(id = 'self'): void {
  useCurrentUser().setAuthenticated({
    id, name: 'Alex', email: 'private@example.test', isActive: true, createdAt: debt.createdAt
  })
}
function options(path: string) {
  if (path === '/v1/debt-people') return page([self, other])
  if (path === '/v1/connects') return page([{
    otherUser: other
  }])
  if (path === '/v1/debts') return page([])
  return debt
}
async function fill(wrapper: Awaited<ReturnType<typeof mountSuspended>>): Promise<void> {
  await wrapper.get('#debt-title').setValue('Dinner')
  await wrapper.get('#debt-amount').setValue('10.01')
  await wrapper.findAll('.people-picker input[role="combobox"]')[0]!.trigger('focus')
  await flushPromises()
  await wrapper.get('[data-value="other"]').trigger('click')
}
describe('financial journey components', () => {
  beforeEach(() => {
    auth.protectedRequest.mockReset().mockImplementation(async (path: string) => options(path))
    auth.bootstrap.mockReset().mockResolvedValue(undefined)
    navigation.mockReset().mockResolvedValue(undefined)
    signedIn()
  })
  it('opens receipt capture with an empty currency and rejects four photos before calling the API', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    await wrapper.get('[data-testid="scan-receipt"]').trigger('click')
    const input = wrapper.get('input[type=file]')
    Object.defineProperty(input.element, 'files', { value: Array.from({ length: 4 }, () => new File(['image'], 'receipt.png', { type: 'image/png' })) })
    await input.trigger('change')
    expect(wrapper.text()).toContain('Choose one to three receipt photos.')
    expect(auth.protectedRequest.mock.calls.some(([path]) => path.includes('receipt-uploads'))).toBe(false)
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
  })
  it('reports oversized drops and reads a camera JPEG with an unspecified media type', async () => {
    const wrapper = await mountSuspended(ReceiptScan)
    const zone = wrapper.get('label')
    const large = new File([new Uint8Array(4194305)], 'large.jpg')
    await zone.trigger('drop', { dataTransfer: { files: [large] } })
    expect(wrapper.get('[role=alert]').text()).toContain('4 MiB')
    expect(wrapper.find('img').exists()).toBe(false)
    expect(auth.protectedRequest).not.toHaveBeenCalled()
    auth.protectedRequest.mockResolvedValue({ id: 'u', state: 'ready', draft: { currency: null, lines: [] } })
    const input = wrapper.get('input[type=file]')
    const file = new File([new Uint8Array([255, 216, 255, 224])], 'image.jpg')
    Object.defineProperty(input.element, 'files', { value: [file] })
    await input.trigger('change')
    expect(wrapper.text()).toContain('Reading receipt')
    await vi.waitFor(() => expect(wrapper.emitted('ready')).toHaveLength(1))
    expect(auth.protectedRequest.mock.calls[0]?.[1].body.photos).toEqual(['data:image/jpeg;base64,/9j/4A=='])
    expect(wrapper.find('[role=alert]').exists()).toBe(false)
  })
  it('keeps the last two edited receipt values and recalculates the third in the same item', async () => {
    const draft = reactive({ uploadId: 'u', discount: 0, remainder: {}, lines: [editableLine()] })
    const wrapper = await mountSuspended(ReceiptEditor, { props: { modelValue: draft, currency: 'EUR', total: '20' } })
    const quantity = wrapper.get('input[id^=qty-]')
    const price = wrapper.get('input[id^=price-]')
    const amount = wrapper.get('input[id^=amount-]')
    await quantity.setValue('2')
    await price.setValue('4.5')
    expect(draft.lines[0]!.amount).toBe('9.00')
    await amount.setValue('18')
    expect(draft.lines[0]!.quantity).toBe('4')
    await quantity.setValue('3')
    expect(draft.lines[0]!.unitPrice).toBe('6')
  })
  it('assigns eighteen initially empty rows to everyone and keeps the other rows when one changes', async () => {
    const draft = reactive({ uploadId: 'upload', discount: 0, remainder: {}, lines: Array.from({ length: 18 }, () => ({ ...editableLine(), amount: '1' })) })
    const wrapper = await mountSuspended(ReceiptDistribution, { props: { modelValue: draft, people: [self, other], currency: 'EUR', total: '18' } })
    expect(wrapper.findAll('[data-testid="receipt-assignment"]')).toHaveLength(18)
    expect(wrapper.findAll('fieldset').every(item => item.find('[data-testid=receipt-assignment]').exists())).toBe(true)
    expect(draft.lines.every(row => !Object.keys(row.assignments).length)).toBe(true)
    await wrapper.get('button').trigger('click')
    expect(draft.lines.every(row => Object.keys(row.assignments).length === 2)).toBe(true)
    const first = wrapper.getComponent({ name: 'ReceiptAssignees' })
    first.vm.$emit('update:modelValue', { other: null })
    await flushPromises()
    expect(draft.lines[0]!.assignments).toEqual({ other: null })
    expect(draft.lines[1]!.assignments).toEqual({ self: null, other: null })
  })
  it('preserves raw prices and an unknown currency through recognition, editing and catalog loading', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    await wrapper.get('[data-testid="scan-receipt"]').trigger('click')
    wrapper.getComponent(ReceiptScan).vm.$emit('ready', { id: 'u', state: 'ready', photos: [1], draft: { total: '600', currency: null, lines: [{ name: 'Kafa', quantity: '1', amount: '600', unitPrice: '600' }] } }, '')
    await flushPromises()
    expect(wrapper.getComponent(CurrencySelect).props('modelValue')).toBe('')
    expect(wrapper.getComponent(ReceiptEditor).props('modelValue').lines[0]?.amount).toBe('600')
    wrapper.getComponent(CurrencySelect).vm.$emit('update:modelValue', 'RSD')
    await flushPromises()
    expect(wrapper.get('#debt-amount').element.value).toBe('600')
    expect(wrapper.getComponent(ReceiptEditor).props('modelValue').lines[0]?.name).toBe('Kafa')
  })
  it('keeps currency options when the same profile reloads during the request', async () => {
    const wrapper = await mountSuspended(CurrencySelect, { props: { modelValue: 'EUR', label: 'Profile currency' } })
    signedIn()
    const { promise, resolve } = Promise.withResolvers<string[]>()
    auth.protectedRequest.mockReturnValueOnce(promise)
    await wrapper.get('input').trigger('focusin')
    signedIn()
    resolve(['EUR', 'RSD'])
    await flushPromises()
    await wrapper.get('input').trigger('focus')
    expect(wrapper.find('[data-value="RSD"]').exists()).toBe(true)
  })
  it.each(['en', 'ru'] as const)('keeps a one-off HUF expense separate from the %s profile', async (locale) => {
    auth.protectedRequest.mockImplementation(async (path, request) => {
      if (path === '/v1/currencies/options') return ['EUR', 'USD', 'HUF']
      if (path === '/v1/currencies/EUR/HUF') return { rate: '400' }
      if (request?.method === 'POST') return debt
      return options(path)
    })
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    useLocale().setLocale(locale)
    await flushPromises()
    const field = wrapper.getComponent({ name: 'CurrencySelect' })
    expect(field.props('modelValue')).toBe('EUR')
    await field.get('input').trigger('focusin')
    await flushPromises()
    await field.get('input').trigger('focus')
    expect(field.findAll('[data-value]').map(option => option.attributes('data-value'))).toEqual(['EUR', 'USD', 'HUF'])
    await field.get('[data-value="HUF"]').trigger('click')
    await flushPromises()
    const rate = wrapper.getComponent({ name: 'OperationRateField' })
    await rate.get('button').trigger('click')
    expect(rate.get('input').element.value).toBe('400')
    await rate.get('input').setValue('399')
    await fill(wrapper)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const command = auth.protectedRequest.mock.calls.find(call => call[1]?.method === 'POST')![1]
    expect(command.body).toMatchObject({ currency: 'HUF', manualRate: '399' })
    expect(auth.protectedRequest.mock.calls.some(call => call[0] === '/v1/me/currency')).toBe(false)
    wrapper.unmount()
    useLocale().setLocale('en')
  })
  it('creates once, previews rounding and waits for confirmation before navigation', async () => {
    let resolve: (value: typeof debt) => void = () => undefined
    auth.protectedRequest.mockImplementation((path, options_) => options_?.method === 'POST'
      ? new Promise((done) => {
          resolve = done
        })
      : Promise.resolve(options(path)))
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    expect(wrapper.text()).toContain('Each share: €5.01')
    await wrapper.get('form').trigger('submit')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest.mock.calls.filter(call => call[1]?.method === 'POST')).toHaveLength(1)
    expect(navigation).not.toHaveBeenCalled()
    resolve(debt)
    await flushPromises()
    expect(navigation).toHaveBeenCalledWith('/debts/debt')
    const command = auth.protectedRequest.mock.calls.find(call => call[1]?.method === 'POST')![1]
    expect(command.body.totalAmount).toBe(1001)
    expect(command.body.participantIds).toEqual(['other'])
    wrapper.unmount()
  })
  it('filters nonnumeric money input and requests a decimal mobile keyboard', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    const amount = wrapper.get('#debt-amount')
    expect(amount.attributes('inputmode')).toBe('decimal')
    await amount.setValue('ab12,345x')
    expect((amount.element as HTMLInputElement).value).toBe('12,34')
    wrapper.unmount()
  })
  it('freezes an uncertain command and reuses its body and key only on explicit retry', async () => {
    let attempts = 0
    auth.protectedRequest.mockImplementation(async (path, options_) => {
      if (options_?.method !== 'POST') return options(path)
      if (++attempts === 1) throw new ApiClientError({
        kind: 'network', code: 'NETWORK_ERROR', message: 'Unsafe SQL details'
      })
      return debt
    })
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.text()).toContain('Retry same expense')
    expect(wrapper.text()).not.toContain('SQL')
    expect(wrapper.get('fieldset').attributes('disabled')).toBeDefined()
    expect(attempts).toBe(1)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const calls = auth.protectedRequest.mock.calls.filter(call => call[1]?.method === 'POST')
    expect(calls[0]).toEqual(calls[1])
    expect(navigation).toHaveBeenCalledWith('/debts/debt')
    wrapper.unmount()
  })
  it('discards a create response after session changes', async () => {
    let resolve: (value: typeof debt) => void = () => undefined
    auth.protectedRequest.mockImplementation((path, options_) => options_?.method === 'POST'
      ? new Promise((done) => {
          resolve = done
        })
      : Promise.resolve(options(path)))
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    await wrapper.get('form').trigger('submit')
    useCurrentUser().setAnonymous()
    await flushPromises()
    resolve(debt)
    await flushPromises()
    expect(navigation).not.toHaveBeenCalled()
    expect(wrapper.text()).not.toContain('Boris')
    wrapper.unmount()
  })
  it('validates before writing and requires an author who is not payer in the split', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await wrapper.get('form').trigger('submit')
    expect(wrapper.text()).toContain('Enter a title')
    await fill(wrapper)
    await wrapper.findAll('.people-picker input[role="combobox"]')[1]!.trigger('focus')
    await wrapper.findAll('.people-picker')[1]!.get('[data-value="other"]').trigger('click')
    await wrapper.findAll('.people-picker')[0]!.get('[data-value="self"]').trigger('click')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest.mock.calls.filter(call => call[1]?.method === 'POST')).toHaveLength(0)
    wrapper.unmount()
  })
  it('allows the author to pay without sharing and keeps them available as payer', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    await wrapper.findAll('.people-picker')[0]!.get('[data-value="self"]').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('.people-picker')[1]!.get('.multiselect__single').text()).toBe('You')
    expect(wrapper.text()).toContain('Each share: €10.01')
    await wrapper.findAll('.people-picker input[role="combobox"]')[1]!.trigger('focus')
    await wrapper.findAll('.people-picker')[1]!.get('[data-value="other"]').trigger('click')
    await wrapper.findAll('.people-picker input[role="combobox"]')[1]!.trigger('focus')
    await wrapper.findAll('.people-picker')[1]!.get('[data-value="self"]').trigger('click')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    const command = auth.protectedRequest.mock.calls.find(call => call[1]?.method === 'POST')![1].body
    expect(command).toMatchObject({ payerId: 'self', participantIds: ['other'], includePayerInSplit: false })
    wrapper.unmount()
  })
  it('prefills the connection participant when opening a new expense from a connection', async () => {
    auth.protectedRequest.mockImplementation(async (path: string) => path === '/v1/connects/connect'
      ? { id: 'connect', otherUser: other, canCreateDebt: true, canCreateTransfer: false, balanceAmount: 0, createdAt: debt.createdAt }
      : path === '/v1/connects/connect/transfers' ? page([]) : options(path))
    const connection = await mountSuspended(ConnectPage, { route: '/connects/connect' })
    await flushPromises()
    expect(connection.get('a[href="/debts/new?connect=connect"]').text()).toContain('New expense')
    connection.unmount()
    const wrapper = await mountSuspended(NewDebtPage, { route: '/debts/new?connect=connect' })
    await flushPromises()
    const pickers = wrapper.findAll('.people-picker')
    expect(pickers[0]!.get('.multiselect__tag').text()).toContain('Boris')
    expect(pickers[0]!.text()).not.toContain('You')
    expect(pickers[1]!.get('.multiselect__single').text()).toBe('You')
    await wrapper.get('#debt-title').setValue('Dinner')
    await wrapper.get('#debt-amount').setValue('10.01')
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest.mock.calls.find(call => call[1]?.method === 'POST')![1].body)
      .toMatchObject({ payerId: 'self', participantIds: ['other'], includePayerInSplit: false })
    wrapper.unmount()
  })
  it('prefills only the author when opening a new expense without a connection', async () => {
    const wrapper = await mountSuspended(NewDebtPage, { route: '/debts/new' })
    await flushPromises()
    expect(wrapper.findAll('.people-picker')[0]!.get('.multiselect__tag').text()).toContain('You')
    expect(wrapper.findAll('.people-picker')[1]!.get('.multiselect__single').text()).toBe('You')
    expect(wrapper.findAll('.people-picker')[0]!.get('label').text()).toBe('Participants')
    expect(wrapper.get('fieldset > :last-child label').text()).toBe('Comment')
    expect(wrapper.get('fieldset > :last-child').classes()).toContain('optional-field')
    wrapper.unmount()
  })
  it('clears the payer when they are removed from the selected participants', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    await wrapper.findAll('.people-picker input[role="combobox"]')[1]!.trigger('focus')
    await wrapper.findAll('.people-picker')[1]!.get('[data-value="other"]').trigger('click')
    await wrapper.findAll('.people-picker')[0]!.get('[data-value="other"]').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('.people-picker')[1]!.find('[data-value="other"]').exists()).toBe(false)
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest.mock.calls.filter(call => call[1]?.method === 'POST')).toHaveLength(0)
    wrapper.unmount()
  })
  it('keeps the new account selected after resetting an expense draft', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    signedIn('new-viewer')
    await flushPromises()
    const pickers = wrapper.findAll('.people-picker')
    expect(pickers[0]!.get('.multiselect__tag').text()).toContain('You')
    expect(pickers[0]!.text()).not.toContain('Boris')
    expect(pickers[1]!.get('.multiselect__single').text()).toBe('You')
    expect(wrapper.get('#debt-title').element.value).toBe('')
    wrapper.unmount()
  })
  it('loads debt pages and clears old data on an account switch', async () => {
    auth.protectedRequest.mockResolvedValueOnce(page([{ ...debt, totalAmount: 120050, equivalentAmount: 1001, currency: 'RSD', viewerCurrency: 'EUR' }], 'next')).mockResolvedValueOnce(page([{
      ...debt, id: 'second', title: 'Lunch'
    }])).mockResolvedValue(page([]))
    const wrapper = await mountSuspended(DebtsPage)
    await flushPromises()
    expect(wrapper.text()).toContain('Dinner')
    expect(wrapper.get('.dashboard-expense a').attributes('href')).toBe('/debts/debt')
    expect(wrapper.get('.dashboard-expense time').attributes('datetime')).toBe(debt.createdAt)
    expect(wrapper.get('.dashboard-expense-cost strong').text()).toBe('€10.01')
    expect(wrapper.get('.dashboard-expense-cost small').text()).toMatch(/RSD.*1,200\.50/u)
    await wrapper.get('button').trigger('click')
    await flushPromises()
    expect(wrapper.text()).toContain('Lunch')
    signedIn('new-account')
    await flushPromises()
    expect(wrapper.text()).not.toContain('Dinner')
    expect(wrapper.text()).toContain('No expenses yet')
    wrapper.unmount()
  })
  it('shows removed and inactive payer notices on expense rows', async () => {
    auth.protectedRequest.mockResolvedValue(page([{ ...debt, isDeleted: true, payer: { ...self, isActive: false } }]))
    const wrapper = await mountSuspended(DebtsPage)
    await flushPromises()
    expect(wrapper.get('.dashboard-expense').text()).toContain('Removed')
    expect(wrapper.get('.dashboard-expense').text()).toContain('Payer inactive')
    wrapper.unmount()
  })
  it('shows roles, inactive people and removed expense without premature writer controls', async () => {
    auth.protectedRequest.mockResolvedValue({
      ...debt, isDeleted: true, payer: {
        ...self, isActive: false
      }
    })
    const wrapper = await mountSuspended(DebtCard, {
      route: '/debts/debt'
    })
    await flushPromises()
    expect(wrapper.text()).toContain('Removed expense')
    expect(wrapper.text()).toContain('payer')
    expect(wrapper.text()).toContain('author')
    expect(wrapper.text()).toContain('(inactive)')
    expect(wrapper.text()).toContain('€5.01')
    expect(wrapper.text()).not.toContain('private@example.test')
    expect(wrapper.find('a[href="/connects/connect"]').text()).toBe('Boris')
    expect(wrapper.find('a[href="/connects/null"]').exists()).toBe(false)
    expect(wrapper.findAll('button')).toHaveLength(0)
    wrapper.unmount()
  })
  it('hides details of an inaccessible debt and safely reports an unavailable card', async () => {
    auth.protectedRequest.mockRejectedValue(new ApiClientError({
      kind: 'api', code: 'DEBT_NOT_AVAILABLE', status: 404, message: 'Unsafe Dinner'
    }))
    const wrapper = await mountSuspended(DebtCard, {
      route: '/debts/debt'
    })
    await flushPromises()
    expect(wrapper.text()).toContain('Expense unavailable')
    expect(wrapper.text()).not.toContain('Dinner')
    wrapper.unmount()
  })
  it('renders removed operation history and links only an accessible expense', async () => {
    auth.protectedRequest.mockResolvedValue(page([{
      ...transfer, isDeleted: true, debtReference: {
        id: 'debt', isAccessible: false
      }
    }]))
    const wrapper = await mountSuspended(TransferHistory, {
      props: {
        connectId: 'connect'
      }
    })
    await flushPromises()
    expect(wrapper.text()).toContain('Removed')
    expect(wrapper.text()).toContain('Related expense unavailable')
    expect(wrapper.text()).not.toContain('Dinner')
    expect(wrapper.find('a[href="/debts/debt"]').exists()).toBe(false)
    wrapper.unmount()
  })
  it('renders the operation card and displays payment as a distinct type', async () => {
    auth.protectedRequest.mockResolvedValue({
      ...transfer, type: 'MANUAL', createdBy: self, debtReference: null, isDeleted: true
    })
    const wrapper = await mountSuspended(TransferCard, {
      route: '/transfers/transfer'
    })
    await flushPromises()
    expect(wrapper.text()).toContain('Payment · €5.01')
    expect(wrapper.text()).toContain('Recorded by Alex')
    expect(wrapper.text()).toContain('Removed')
    wrapper.unmount()
  })

  it('allows removing a participant after a definitive rejection', async () => {
    let reloaded = false
    auth.protectedRequest.mockImplementation(async (path, options_) => {
      if (options_?.method === 'POST') {
        reloaded = true
        throw new ApiClientError({ kind: 'api', status: 422, code: 'INACTIVE_USER', message: 'Safe error' })
      }
      if (path === '/v1/debt-people') return page(reloaded ? [self] : [self, other])
      return page([])
    })
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    await wrapper.get('button[aria-label="Remove Boris"]').trigger('click')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest.mock.calls.filter(call => call[1]?.method === 'POST')).toHaveLength(1)
    expect(wrapper.text()).toContain('Enter a title')
    wrapper.unmount()
  })
  it('clears connection balances immediately when a new account list is still pending', async () => {
    let resolve: (value: unknown) => void = () => undefined
    auth.protectedRequest.mockResolvedValueOnce(page([{ id: 'connect', otherUser: other, balanceAmount: 501, canCreateDebt: true, canCreateTransfer: true, createdAt: debt.createdAt }]))
      .mockImplementation(() => new Promise((done) => { resolve = done }))
    const wrapper = await mountSuspended(ConnectsPage)
    await flushPromises()
    expect(wrapper.text()).toContain('Boris')
    signedIn('other-viewer')
    await flushPromises()
    expect(wrapper.text()).not.toContain('Boris')
    expect(wrapper.text()).not.toContain('€5.01')
    resolve(page([]))
    await flushPromises()
    expect(wrapper.text()).toContain('No connections yet')
    wrapper.unmount()
  })

  it.each([
    [501, '€5.01', 'They owe you', 'connect-balance__value--positive'],
    [-501, '-€5.01', 'You owe them', 'connect-balance__value--negative'],
    [0, '€0.00', 'You are settled up', null]
  ])('shows balance %s once with its viewer-relative meaning', async (amount, balance, meaning, tone) => {
    const wrapper = await mountSuspended(ConnectBalance, {
      props: {
        amount: amount as number
      }
    })
    expect(wrapper.get('.connect-balance__amount').text()).toBe(balance)
    expect(wrapper.text()).toContain(meaning)
    expect(wrapper.findAll('strong')).toHaveLength(1)
    expect(wrapper.text().match(/€/gu)).toHaveLength(1)
    expect(wrapper.get('.connect-balance__amount').classes()).toContain('connect-balance__amount')
    if (tone) expect(wrapper.get('.connect-balance__value').classes()).toContain(tone)
    else expect(wrapper.get('.connect-balance__value').classes()).toEqual(['connect-balance__value'])
    wrapper.unmount()
  })
})
