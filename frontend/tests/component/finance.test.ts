import {
  enableAutoUnmount, flushPromises
} from '@vue/test-utils'
import { selectValue } from '../helpers/select'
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
import DebtPeoplePicker from '../../app/components/DebtPeoplePicker.vue'
import EditDebtForm from '../../app/components/EditDebtForm.vue'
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

async function selectSplitMethod(wrapper: Awaited<ReturnType<typeof mountSuspended>>, value: 'equal' | 'items' | 'exact' | 'percent' | 'parts'): Promise<void> {
  await wrapper.get('input[aria-label="Split method"]').trigger('focus')
  await wrapper.get(`[data-value="${value}"]`).trigger('click')
}

describe('financial journey components', () => {
  beforeEach(() => {
    auth.protectedRequest.mockReset().mockImplementation(async (path: string) => options(path))
    auth.bootstrap.mockReset().mockResolvedValue(undefined)
    navigation.mockReset().mockResolvedValue(undefined)
    signedIn()
  })
  it('splits the unpaid amount in payer order, independently of participation, and posts the displayed amounts', async () => {
    const gleb = { id: 'gleb', name: 'Gleb', isActive: true }
    auth.protectedRequest.mockImplementation(async path => path === '/v1/debt-people' ? page([self, other, gleb]) : options(path))
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await wrapper.get('#debt-title').setValue('Tickets')
    await wrapper.get('#debt-amount').setValue('120.01')
    await wrapper.get('[data-testid="edit-payers"]').trigger('click')
    const picker = wrapper.get('[data-testid="expense-payers"]')
    const add = async (id: string) => {
      await picker.get('input[role="combobox"]').trigger('focus')
      await flushPromises()
      await picker.get('[data-value="' + id + '"]').trigger('click')
    }
    const input = (id: string) => picker.get<HTMLInputElement>('[data-testid="contribution-' + id + '"]')
    await input('self').setValue('70')
    await add('other')
    expect(input('other').element.placeholder).toBe('50.01')
    await add('gleb')
    expect(input('other').element.placeholder).toBe('25.00')
    expect(input('gleb').element.placeholder).toBe('25.01')
    await input('other').setValue('0')
    expect(input('other').attributes('aria-invalid')).toBe('true')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest.mock.calls.some(([, request]) => request?.method === 'POST')).toBe(false)
    await input('other').setValue('30')
    expect(input('gleb').element.placeholder).toBe('20.01')
    await input('other').setValue('')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts', expect.objectContaining({
      body: {
        title: 'Tickets', totalAmount: 12001, currency: 'EUR', description: null, participantIds: ['self'],
        payers: [{ userId: 'self', amount: 7000 }, { userId: 'other', amount: 2500 }, { userId: 'gleb', amount: 2501 }]
      }
    }))
  })

  it('restores all saved contributions and replaces an inactive payer without changing receipt assignments', async () => {
    const inactive = { id: 'former', name: 'Former', isActive: false }
    const replacement = { id: 'new', name: 'Gleb', isActive: true }
    const wrapper = await mountSuspended(EditDebtForm, { props: {
      debt: {
        ...debt, payer: inactive, includePayerInSplit: false, totalAmount: 9000,
        payers: [{ user: inactive, amount: 3000, connectId: 'former' }, { user: self, amount: 6000, connectId: null }],
        receipt: { uploadId: null, photos: [], discount: 0, remainder: {}, lines: [
          { name: 'Tickets', quantity: '1', amount: 9000, unitPrice: 9000, assignments: { self: null, other: null } }
        ] }
      }, etag: '"7"'
    } })
    await flushPromises()
    expect(wrapper.get<HTMLInputElement>('[data-testid="contribution-former"]').element.value).toBe('30.00')
    expect(wrapper.get<HTMLInputElement>('[data-testid="contribution-self"]').element.value).toBe('60.00')
    wrapper.getComponent(DebtPeoplePicker).vm.$emit('update:modelValue', [self, replacement])
    await flushPromises()
    expect(wrapper.get<HTMLInputElement>('[data-testid="contribution-new"]').element.placeholder).toBe('30.00')
    await wrapper.get('form').trigger('submit')
    const command = auth.protectedRequest.mock.calls.find(([, request]) => request?.method === 'PUT')?.[1]
    expect(command.headers).toEqual({ 'If-Match': '"7"' })
    expect(command.body).toMatchObject({
      payers: [{ userId: 'self', amount: 6000 }, { userId: 'new', amount: 3000 }], participantIds: ['other', 'self'],
      receipt: { lines: [{ assignments: { self: null, other: null } }] }
    })
    expect(command.body).not.toHaveProperty('includePayerInSplit')
  })

  it('upgrades an existing weighted expense in Russian, retaining the original split and localizing automatic inputs', async () => {
    const wrapper = await mountSuspended(EditDebtForm, { props: {
      debt: { ...debt, currency: 'EUR', totalAmount: 12001, split: { method: 'percent', values: { self: 60, other: 40 } } },
      etag: '"2"'
    } })
    signedIn()
    useLocale().setLocale('ru')
    try {
      await flushPromises()
      const edit = wrapper.get('[data-testid="edit-payers"]')
      expect(edit.text()).toBe('Добавить или изменить плательщиков')
      await edit.trigger('click')
      const picker = wrapper.get('[data-testid="expense-payers"]')
      await picker.get('[aria-label="Вклад · Alex"]').setValue('70')
      await picker.get('input[role="combobox"]').trigger('focus')
      await flushPromises()
      await picker.get('[data-value="other"]').trigger('click')
      const field = picker.get('[aria-label="Вклад · Boris"]')
      expect(field.attributes('placeholder')).toBe('50,01')
      expect(field.attributes('inputmode')).toBe('decimal')
      expect(picker.get('[aria-label="Убрать плательщика · Boris"]').exists()).toBe(true)
      await wrapper.get('form').trigger('submit')
      const command = auth.protectedRequest.mock.calls.find(([, options]) => options?.method === 'PUT')?.[1]
      expect(command.body).toMatchObject({
        payers: [{ userId: 'self', amount: 7000 }, { userId: 'other', amount: 5001 }], participantIds: ['other', 'self'],
        split: { method: 'percent', values: { self: 60, other: 40 } }
      })
      expect(command.body).not.toHaveProperty('includePayerInSplit')
    }
    finally {
      useLocale().setLocale('en')
    }
  })

  it('fills and recalculates an exact remainder until the author types into it', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    const vera = { id: 'vera', name: 'Vera', isActive: true, email: null }
    await fill(wrapper)
    await wrapper.get('#debt-amount').setValue('30')
    wrapper.getComponent(DebtPeoplePicker).vm.$emit('update:modelValue', [self, { ...other, email: null }, vera])
    await selectSplitMethod(wrapper, 'exact')
    const input = (id: string) => wrapper.get<HTMLInputElement>('[data-testid="split-value-' + id + '"]')
    await input('self').setValue('8')
    await input('other').setValue('9')
    expect(input('vera').element.value).toBe('13.00')
    await input('self').setValue('10')
    expect(input('vera').element.value).toBe('11.00')
    await input('vera').setValue('13')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
    await input('self').setValue('8')
    expect(input('vera').element.value).toBe('13')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeUndefined()
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts', expect.objectContaining({
      body: expect.objectContaining({ split: { method: 'exact', values: { self: 800, other: 900, vera: 1300 } } })
    }))
  })

  it('shows percentage previews and blocks fractional or excessive values', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    await wrapper.get('#debt-title').setValue('Dinner')
    await wrapper.get('#debt-amount').setValue('80')
    wrapper.getComponent(DebtPeoplePicker).vm.$emit('update:modelValue', [self, other, { id: 'vera', name: 'Vera', isActive: true }])
    await selectSplitMethod(wrapper, 'percent')
    const input = (id: string) => wrapper.get<HTMLInputElement>('[data-testid="split-value-' + id + '"]')
    await input('self').setValue('50')
    await input('other').setValue('30')
    expect(input('vera').element.value).toBe('20')
    expect(wrapper.text()).toContain('€24.00')
    await input('self').setValue('70.5')
    expect(input('self').element.value).toBe('50')
    await input('self').setValue('75')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
    await input('self').setValue('60')
    expect(input('vera').element.value).toBe('10')
    await input('vera').setValue('20')
    await input('self').setValue('50')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeUndefined()
  })

  it.each([
    ['percent', '80', '50', '30', '20'],
    ['exact', '30', '8', '9', '13.00']
  ] as const)('fills the last blank %s again after the author clears two fields', async (method, total, first, second, rest) => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await wrapper.get('#debt-amount').setValue(total)
    wrapper.getComponent(DebtPeoplePicker).vm.$emit('update:modelValue', [self, other, { id: 'vera', name: 'Vera', isActive: true }])
    await selectSplitMethod(wrapper, method)
    const input = (id: string) => wrapper.get<HTMLInputElement>('[data-testid="split-value-' + id + '"]')
    await input('self').setValue(first)
    await input('other').setValue(second)
    expect(input('vera').element.value).toBe(rest)
    await input('vera').setValue('')
    await input('other').setValue('')
    expect(input('other').element.value).toBe('')
    expect(input('vera').element.value).toBe('')
    await input('other').setValue(second)
    expect(input('vera').element.value).toBe(rest)
    expect(input('vera').element.closest('[data-participant-id]')?.getAttribute('data-participant-id')).toBe('vera')
    await input('other').setValue('abc')
    expect(input('other').element.value).toBe(second)
    if (method === 'exact') {
      await input('other').setValue('9,50')
      expect(input('vera').element.value).toBe('12.50')
      await input('other').setValue('9,500')
      expect(input('other').element.value).toBe('9,50')
    }
  })

  it('defaults parts to one for existing and newly selected people', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await wrapper.get('#debt-amount').setValue('60')
    const picker = wrapper.getComponent(DebtPeoplePicker)
    picker.vm.$emit('update:modelValue', [self, other])
    await selectSplitMethod(wrapper, 'parts')
    const input = (id: string) => wrapper.get<HTMLInputElement>('[data-testid="split-value-' + id + '"]')
    expect(input('self').element.value).toBe('1')
    expect(input('other').element.value).toBe('1')
    await input('other').setValue('2')
    picker.vm.$emit('update:modelValue', [self, other, { id: 'vera', name: 'Vera', isActive: true }])
    await flushPromises()
    expect(input('other').element.value).toBe('2')
    expect(input('vera').element.value).toBe('1')
    await input('other').setValue('2.5')
    expect(input('other').element.value).toBe('2')
    expect(input('vera').element.closest('[data-participant-id]')?.getAttribute('data-participant-id')).toBe('vera')
  })

  it('previews equal shares when replacing saved percentages without changing the total or people', async () => {
    const wrapper = await mountSuspended(EditDebtForm, { props: {
      debt: {
        ...debt, currency: 'EUR', totalAmount: 8000, shareAmount: null, split: { method: 'percent', values: { self: 70, other: 30 } },
        participants: debt.participants.map(person => ({ ...person, shareAmount: person.isPayer ? 5600 : 2400 }))
      },
      etag: '"1"'
    } })
    signedIn()
    await flushPromises()
    await selectSplitMethod(wrapper, 'equal')
    expect(wrapper.text()).toContain('Each share: €40.00')
    expect(wrapper.text()).toContain('Every current share will be recalculated.')
    expect(wrapper.text()).not.toContain('Current shares will stay the same.')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts/debt', expect.objectContaining({
      body: expect.objectContaining({ split: { method: 'equal' } })
    }))
  })

  it.each([
    ['percent', '70', '30', { self: 70, other: 30 }],
    ['exact', '56', '24.00', { self: 5600, other: 2400 }]
  ] as const)('fills and submits the last blank when changing an equal expense to %s', async (method, first, rest, values) => {
    const wrapper = await mountSuspended(EditDebtForm, { props: {
      debt: { ...debt, currency: 'EUR', totalAmount: 8000, shareAmount: 4000 },
      etag: '"1"'
    } })
    signedIn()
    await flushPromises()
    await selectSplitMethod(wrapper, method)
    await wrapper.get('[data-testid="split-value-self"]').setValue(first)
    expect(wrapper.get<HTMLInputElement>('[data-testid="split-value-other"]').element.value).toBe(rest)
    expect(wrapper.get<HTMLButtonElement>('button[type=submit]').element.disabled).toBe(false)
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts/debt', expect.objectContaining({
      body: expect.objectContaining({ split: { method, values } })
    }))
  })

  it('keeps saved exact assignments when the expense total changes', async () => {
    const wrapper = await mountSuspended(EditDebtForm, { props: {
      debt: { ...debt, currency: 'EUR', totalAmount: 3000, split: { method: 'exact', values: { self: 800, other: 2200 } } },
      etag: '"1"'
    } })
    await wrapper.get('#edit-amount').setValue('32')
    const input = (id: string) => wrapper.get<HTMLInputElement>('[data-testid="split-value-' + id + '"]')
    expect(input('self').element.value).toBe('8.00')
    expect(input('other').element.value).toBe('22.00')
    expect(wrapper.text()).toContain('€2.00')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
    await input('self').setValue('10')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeUndefined()
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts/debt', expect.objectContaining({
      body: expect.objectContaining({ split: { method: 'exact', values: { self: 1000, other: 2200 } } })
    }))
  })

  it.each([
    ['percent', { self: 50, other: 30, vera: 20 }, 'Left to assign: 20%', true],
    ['parts', { self: 1, other: 2, vera: 3 }, '€40.00', false]
  ] as const)('keeps the remaining %s values after removing a participant', async (method, values, preview, disabled) => {
    const wrapper = await mountSuspended(EditDebtForm, { props: {
      debt: {
        ...debt, currency: 'EUR', totalAmount: 6000, split: { method, values },
        participants: [...debt.participants, { ...debt.participants[1]!, debtParticipantId: 'p2', user: { id: 'vera', name: 'Vera', isActive: true } }]
      },
      etag: '"1"'
    } })
    await wrapper.get('button[aria-label="Remove Vera"]').trigger('click')
    expect(wrapper.get<HTMLInputElement>('[data-testid="split-value-other"]').element.value).toBe(String(values.other))
    expect(wrapper.text()).toContain(preview)
    expect(wrapper.get<HTMLButtonElement>('button[type=submit]').element.disabled).toBe(disabled)
  })

  it.each([
    ['percent', '25', '75', { self: 25, other: 75 }],
    ['exact', '3', '9.00', { self: 300, other: 900 }]
  ] as const)('fills the last blank when editing a receipt item from equal to %s', async (method, first, rest, assignments) => {
    const wrapper = await mountSuspended(EditDebtForm, {
      props: {
        debt: {
          ...debt, currency: 'EUR', totalAmount: 1200, shareAmount: 600, receipt: {
            uploadId: null, photos: [], discount: 0, remainder: {}, lines: [
              { name: 'Pizza', quantity: '1', amount: 1200, unitPrice: 1200, assignments: { self: null, other: null } }
            ]
          }
        },
        etag: '"1"'
      },
      attachTo: document.body,
      global: { stubs: { Teleport: true } }
    })
    signedIn()
    await flushPromises()
    await wrapper.get('[data-testid="receipt-item-participants"]').trigger('click')
    await selectSplitMethod(wrapper, method)
    await wrapper.get('[data-testid="split-value-self"]').setValue(first)
    expect(wrapper.get<HTMLInputElement>('[data-testid="split-value-other"]').element.value).toBe(rest)
    await wrapper.findAll('button').find(button => button.text() === 'Done')!.trigger('click')
    expect(wrapper.text()).toContain('€9.00')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts/debt', expect.objectContaining({
      body: expect.objectContaining({ receipt: expect.objectContaining({ lines: [expect.objectContaining({ method, assignments })] }) })
    }))
  })

  it('restores each receipt line independently and recalculates after removing a recipient', async () => {
    const vera = { id: 'vera', name: 'Vera', isActive: true }
    const wrapper = await mountSuspended(EditDebtForm, {
      props: {
        debt: {
          ...debt, currency: 'EUR', totalAmount: 1600, receipt: {
            uploadId: null, photos: [], discount: 0, remainder: {}, lines: [
              { name: 'Pizza', quantity: '1', amount: 1200, unitPrice: 1200, method: 'parts', assignments: { self: 1, other: 1, vera: 2 } },
              { name: 'Water', quantity: '1', amount: 400, unitPrice: 400, assignments: { self: null, other: null } }
            ]
          },
          participants: [...debt.participants, { ...debt.participants[1]!, debtParticipantId: 'p2', user: vera, shareAmount: 600 }]
        },
        etag: '"1"'
      },
      attachTo: document.body,
      global: { stubs: { Teleport: true } }
    })
    signedIn()
    await flushPromises()
    await wrapper.get('[data-testid="receipt-item-participants"]').trigger('click')
    expect(wrapper.get<HTMLInputElement>('[data-testid="split-value-vera"]').element.value).toBe('2')
    await wrapper.findAll('button').find(button => button.text() === 'Cancel')!.trigger('click')
    await wrapper.get('button[aria-label="Remove Vera from all items"]').trigger('click')
    expect(wrapper.text()).toContain('€8.00')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts/debt', expect.objectContaining({
      body: expect.objectContaining({ receipt: expect.objectContaining({ lines: [
        expect.objectContaining({ method: 'parts', assignments: { self: 1, other: 1 } }),
        expect.objectContaining({ name: 'Water', assignments: { self: null, other: null } })
      ] }) })
    }))
  })

  it('opens receipt capture with the current currency and rejects four photos before calling the API', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    const fields = () => wrapper.findAll('#debt-title, #debt-amount, input[aria-label="Who paid?"], input[aria-label="Split method"], input[type=file]')
      .map(field => field.attributes('aria-label'))
    expect(wrapper.text()).toContain('Equally')
    expect(fields()).toEqual(['Title', 'Split method', 'Amount', 'Who paid?'])
    expect(wrapper.find('input[type=file]').exists()).toBe(false)
    await selectSplitMethod(wrapper, 'items')
    expect(fields()).toEqual(['Title', 'Split method', 'Receipt photos', 'Amount', 'Who paid?'])
    expect(wrapper.find('[data-testid="expense-people"]').exists()).toBe(false)
    expect(wrapper.getComponent(CurrencySelect).props('modelValue')).toBe('EUR')
    expect(wrapper.get('#debt-amount').attributes()).toMatchObject({ 'aria-label': 'Amount', 'placeholder': 'Amount' })
    const input = wrapper.get('input[type=file]')
    Object.defineProperty(input.element, 'files', { value: Array.from({ length: 4 }, () => new File(['image'], 'receipt.png', { type: 'image/png' })) })
    await input.trigger('change')
    expect(wrapper.text()).toContain('Choose one to three receipt photos.')
    expect(auth.protectedRequest.mock.calls.some(([path]) => path.includes('receipt-uploads'))).toBe(false)
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
    await selectSplitMethod(wrapper, 'equal')
    expect(fields()).toEqual(['Title', 'Split method', 'Amount', 'Who paid?'])
    expect(wrapper.find('[data-testid="expense-people"]').exists()).toBe(true)
    expect(wrapper.find('input[type=file]').exists()).toBe(false)
    expect(wrapper.getComponent(CurrencySelect).props('modelValue')).toBe('EUR')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeUndefined()
  })
  it('inherits the Equally currency in Itemize and falls back to the profile currency if it is blank', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    const selectCurrency = async (code: string) => {
      wrapper.getComponent(CurrencySelect).vm.$emit('update:modelValue', code)
      await flushPromises()
    }
    const selectedCurrency = () => wrapper.getComponent(CurrencySelect).props('modelValue')
    await selectCurrency('USD')
    await selectSplitMethod(wrapper, 'items')
    expect(selectedCurrency()).toBe('USD')
    await selectCurrency('CHF')
    expect(selectedCurrency()).toBe('CHF')
    await selectSplitMethod(wrapper, 'equal')
    expect(selectedCurrency()).toBe('USD')
    await selectCurrency('')
    await selectSplitMethod(wrapper, 'items')
    expect(selectedCurrency()).toBe('EUR')
  })
  it('reports oversized drops and reads a camera JPEG with an unspecified media type', async () => {
    const wrapper = await mountSuspended(ReceiptScan)
    const zone = wrapper.get('label')
    const large = new File([new Uint8Array(4194305)], 'large.jpg')
    await zone.trigger('drop', { dataTransfer: { files: [large] } })
    expect(wrapper.get('[role=alert]').text()).toContain('4 MiB')
    expect(wrapper.find('img').exists()).toBe(false)
    expect(auth.protectedRequest).not.toHaveBeenCalled()
    const response = Promise.withResolvers<{ id: string, state: 'ready', draft: { currency: null, lines: [] } }>()
    auth.protectedRequest.mockReturnValueOnce(response.promise)
    const input = wrapper.get('input[type=file]')
    const file = new File([new Uint8Array([255, 216, 255, 224])], 'image.jpg')
    Object.defineProperty(input.element, 'files', { value: [file] })
    await input.trigger('change')
    await vi.waitFor(() => expect(wrapper.find('.receipt-gallery__spinner').exists()).toBe(true))
    expect(wrapper.get('button[aria-label="Photo 1"]').attributes('disabled')).toBeDefined()
    expect(wrapper.find('button[aria-label="Remove photo 1"]').exists()).toBe(false)
    response.resolve({ id: 'u', state: 'ready', draft: { currency: null, lines: [] } })
    await vi.waitFor(() => expect(wrapper.emitted('ready')).toHaveLength(1))
    expect(auth.protectedRequest.mock.calls[0]?.[1].body.photos).toEqual(['data:image/jpeg;base64,/9j/4A=='])
    expect(wrapper.find('[role=alert]').exists()).toBe(false)
    expect(wrapper.find('.receipt-gallery__spinner').exists()).toBe(false)
    await wrapper.get('button[aria-label="Remove photo 1"]').trigger('click')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/debts/receipt-uploads/u/photos/1', { method: 'DELETE' })
    expect(wrapper.find('.receipt-gallery__thumbnail').exists()).toBe(false)
    expect(wrapper.emitted('reset')).toHaveLength(2)
  })
  it('calculates and submits the item total without uploading a receipt photo', async () => {
    const wrapper = await mountSuspended(CreateDebtForm, { attachTo: document.body, global: { stubs: { Teleport: true } } })
    signedIn()
    await flushPromises()
    await selectSplitMethod(wrapper, 'items')
    const addItem = () => wrapper.findAll('button').find(button => button.text() === 'Add item')!.trigger('click')
    await addItem()
    await flushPromises()
    expect(wrapper.get('dialog h2').text()).toBe('Edit item')
    await wrapper.get('input[id^="name-"]').setValue('Discarded')
    await wrapper.findAll('button').find(button => button.text() === 'Cancel')!.trigger('click')
    expect(wrapper.find('[data-testid="receipt-item"]').exists()).toBe(false)
    expect(wrapper.find('dialog').exists()).toBe(false)
    expect(wrapper.findAll('button').filter(button => button.text() === 'Add item')).toHaveLength(1)
    expect(wrapper.findAll('h2').some(heading => heading.text() === 'Items')).toBe(false)
    expect(wrapper.getComponent(CurrencySelect).props('modelValue')).toBe('EUR')
    expect(wrapper.get('#debt-amount').attributes('aria-label')).toBe('Amount')
    expect(wrapper.get('#debt-amount').element.readOnly).toBe(true)
    const amountAndPayer = wrapper.findAll('#debt-amount, input[aria-label="Who paid?"]')
    expect(amountAndPayer.map(field => field.attributes('aria-label'))).toEqual(['Amount', 'Who paid?'])
    await wrapper.get('#debt-title').setValue('Dinner')
    await addItem()
    expect(wrapper.get('input[id^="name-"]').element.value).toBe('')
    await wrapper.get('input[id^="name-"]').setValue('Coffee')
    await wrapper.get('input[id^="amount-"]').setValue('10.01')
    await wrapper.findAll('button').find(button => button.text() === 'Done')!.trigger('click')
    expect(wrapper.findAll('[data-testid="receipt-item"]')).toHaveLength(1)
    expect(wrapper.get('#debt-amount').element.value).toBe('10.01')
    await addItem()
    await wrapper.get('input[id^="name-"]').setValue('Cake')
    await wrapper.get('input[id^="amount-"]').setValue('2,99')
    await wrapper.findAll('button').find(button => button.text() === 'Done')!.trigger('click')
    expect(wrapper.get('#debt-amount').element.value).toBe('13.00')
    await wrapper.get('button[aria-label="Remove item · Cake"]').trigger('click')
    expect(wrapper.get('#debt-amount').element.value).toBe('10.01')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeDefined()
    await wrapper.get('[data-testid="receipt-item-participants"]').trigger('click')
    wrapper.getComponent({ name: 'ReceiptAssignees' }).getComponent(DebtPeoplePicker).vm.$emit('update:modelValue', [other])
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'Done')!.trigger('click')
    expect(wrapper.get('button[type=submit]').attributes('disabled')).toBeUndefined()
    await wrapper.get('form').trigger('submit')
    await flushPromises()
    expect(wrapper.find('[role=alert]').exists()).toBe(false)
    expect(auth.protectedRequest.mock.calls.some(([path]) => path.includes('receipt-uploads'))).toBe(false)
    const request = auth.protectedRequest.mock.calls.find(([path, request]) => path === '/v1/debts' && request?.method === 'POST')
    expect(request?.[1].body).toMatchObject({
      totalAmount: 1001, payerId: 'self', participantIds: ['other'], includePayerInSplit: false,
      receipt: { uploadId: null, lines: [{ name: 'Coffee', amount: 1001, assignments: { other: null } }] }
    })
  })
  it('preserves existing receipt values and validates the item before applying changes', async () => {
    const line = { ...editableLine(), quantity: '2', unitPrice: '4.50', amount: '9.00' }
    const draft = reactive({ uploadId: 'u', discount: 0, remainder: {}, lines: [line] })
    const wrapper = await mountSuspended(ReceiptEditor, {
      attachTo: document.body, global: { stubs: { Teleport: true } },
      props: { modelValue: draft, currency: 'EUR', total: '20', people: [] }
    })
    const details = wrapper.get('[data-testid="receipt-item-details"]')
    await details.trigger('click')
    await wrapper.get('input[id^=name-]').setValue('Discarded')
    await wrapper.findAll('button').find(button => button.text() === 'Cancel')!.trigger('click')
    expect(draft.lines[0]!.name).toBe('')
    await details.trigger('click')
    const quantity = wrapper.get('input[id^=qty-]')
    const price = wrapper.get('input[id^=price-]')
    const amount = () => wrapper.get('input[id^=amount-]')
    const done = () => wrapper.findAll('button').find(button => button.text() === 'Done')!.trigger('click')
    await price.setValue('6')
    await quantity.setValue('3')
    expect(amount().element.value).toBe('9.00')
    await done()
    expect(wrapper.get('[role=alert]').text()).toBe('Line total must equal quantity × unit price.')
    expect(draft.lines[0]).toMatchObject({ quantity: '2', unitPrice: '4.50', amount: '9.00' })
    await amount().setValue('invalid')
    await done()
    expect(wrapper.get('[role=alert]').text()).toBe('Enter a valid quantity, unit price and line total.')
    await amount().setValue('')
    await done()
    expect(wrapper.find('dialog').exists()).toBe(false)
    expect(draft.lines[0]).toMatchObject({ quantity: '3', unitPrice: '6', amount: '18.00' })
    expect(details.text()).toContain('€18.00')
  })
  it('completes a missing recognized receipt field while preserving supplied values', () => {
    const recognized = { name: 'Item', photo: 1, context: null, quantity: '2', unitPrice: '4.50', amount: '9.00' }
    expect(editableLine({ ...recognized, quantity: null }, 'EUR')).toMatchObject({ quantity: '2', unitPrice: '4.50', amount: '9.00' })
    expect(editableLine({ ...recognized, unitPrice: null }, 'EUR')).toMatchObject({ quantity: '2', unitPrice: '4.5', amount: '9.00' })
    expect(editableLine({ ...recognized, amount: null }, 'EUR')).toMatchObject({ quantity: '2', unitPrice: '4.50', amount: '9.00' })
    expect(editableLine({ ...recognized, amount: '10' }, 'EUR')).toMatchObject({ quantity: '2', unitPrice: '4.50', amount: '10' })
  })
  it('assigns people individually and keeps the other rows when one changes', async () => {
    const draft = reactive({ uploadId: 'upload', discount: 0, remainder: {}, lines: [
      { ...editableLine(), amount: '1' }, { ...editableLine(), amount: '1', assignments: { self: null } }
    ] })
    const third = { id: 'third', name: 'Casey', isActive: true }
    const wrapper = await mountSuspended(ReceiptDistribution, {
      attachTo: document.body, global: { stubs: { Teleport: true } },
      props: { modelValue: draft, people: [self], currency: 'EUR', total: '2' }
    })
    expect(wrapper.find('[data-testid="receipt-assignment"]').exists()).toBe(false)
    const first = wrapper.get('[data-testid="receipt-item-participants"]')
    expect(first.text()).toBe('Choose people')
    expect(first.attributes('data-variant')).toBe('secondary')
    await first.trigger('click')
    expect(wrapper.find('dialog .people-picker__selected').exists()).toBe(false)
    wrapper.getComponent(DebtPeoplePicker).vm.$emit('update:modelValue', [self, other, third])
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'Done')!.trigger('click')
    expect(first.text()).toBe('3 participants')
    await first.trigger('click')
    expect(wrapper.findAll('[data-testid="receipt-assignment"] [data-participant-id]')).toHaveLength(3)
    await wrapper.get('[data-testid="receipt-assignment"] [data-participant-id="self"] button').trigger('click')
    await wrapper.findAll('button').find(button => button.text() === 'Cancel')!.trigger('click')
    expect(first.text()).toBe('3 participants')
    await first.trigger('click')
    wrapper.getComponent({ name: 'ReceiptAssignees' }).vm.$emit('update:modelValue', { other: null })
    await flushPromises()
    await wrapper.findAll('button').find(button => button.text() === 'Done')!.trigger('click')
    expect(draft.lines[0]!.assignments).toEqual({ other: null })
    expect(first.text()).toBe(other.name)
    expect(draft.lines[1]!.assignments).toEqual({ self: null })
  })
  it('keeps the chosen currency for an unknown receipt and applies a recognized currency', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    await selectSplitMethod(wrapper, 'items')
    wrapper.getComponent(CurrencySelect).vm.$emit('update:modelValue', 'USD')
    await flushPromises()
    const scan = wrapper.getComponent(ReceiptScan)
    const receipt = { id: 'u', state: 'ready', photos: [1], draft: { total: '600', currency: null, lines: [{ name: 'Kafa', quantity: '1', amount: '600', unitPrice: '600' }] } }
    scan.vm.$emit('ready', receipt, '')
    await flushPromises()
    expect(wrapper.getComponent(CurrencySelect).props('modelValue')).toBe('USD')
    const total = wrapper.get('.amount-currency')
    expect(total.get('#debt-amount').attributes()).toMatchObject({ 'aria-label': 'Amount', 'placeholder': 'Amount' })
    expect(total.get('#debt-amount').element.readOnly).toBe(false)
    expect(total.get('[role="combobox"]').attributes('aria-label')).toBe('Expense currency')
    expect(wrapper.getComponent(ReceiptEditor).props('modelValue').lines[0]?.amount).toBe('600')
    scan.vm.$emit('ready', { ...receipt, draft: { ...receipt.draft, currency: 'RSD' } }, 'RSD')
    await flushPromises()
    expect(wrapper.getComponent(CurrencySelect).props('modelValue')).toBe('RSD')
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
      if (path === '/v1/currencies/EUR/HUF') return { rate: '400.5' }
      if (request?.method === 'POST') return debt
      return options(path)
    })
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    useLocale().setLocale(locale)
    await flushPromises()
    const selfRow = wrapper.get('[data-participant-id="self"]')
    expect(selfRow.get('.ui-text').text()).toBe(locale === 'en' ? 'Me' : 'Я')
    expect(selfRow.get('button').attributes('aria-label')).toBe(locale === 'en' ? 'Remove me' : 'Удалить себя')
    const field = wrapper.getComponent({ name: 'CurrencySelect' })
    expect(field.props('modelValue')).toBe('EUR')
    const picker = field.get('input[role="combobox"]')
    await picker.trigger('focusin')
    await flushPromises()
    await picker.trigger('focus')
    expect(field.findAll('[data-value]').map(option => option.attributes('data-value'))).toEqual(['EUR', 'USD', 'HUF'])
    await field.get('[data-value="HUF"]').trigger('click')
    await flushPromises()
    const rate = wrapper.getComponent({ name: 'OperationRateField' })
    const changeRate = rate.get('button')
    expect(field.get('.amount-currency').element.nextElementSibling).toBe(rate.element)
    expect(changeRate.classes()).toContain('justify-self-end')
    await changeRate.trigger('click')
    expect(rate.get('button').element).toBe(changeRate.element)
    expect(changeRate.text()).toBe(locale === 'en' ? 'Use automatic rate' : 'Использовать автоматический курс')
    expect(changeRate.attributes('aria-expanded')).toBe('true')
    const equation = rate.get('.exchange-rate-equation')
    expect(changeRate.element.nextElementSibling).toBe(equation.element)
    expect(equation.classes()).toContain('justify-end')
    const [base, converted] = rate.findAll('input')
    expect(base!.element.value).toBe('1')
    expect(converted!.element.value).toBe('400.5')
    await base!.setValue('0')
    expect(converted!.element.checkValidity()).toBe(false)
    await base!.setValue('a100-')
    expect(base!.element.value).toBe('100')
    expect(converted!.element.value).toBe('400.5')
    expect(converted!.element.checkValidity()).toBe(true)
    await converted!.setValue('39900')
    await changeRate.trigger('click')
    expect(changeRate.attributes('aria-expanded')).toBe('false')
    expect(rate.find('input').exists()).toBe(false)
    await changeRate.trigger('click')
    const [resetBase, resetConverted] = rate.findAll('input')
    expect(resetBase!.element.value).toBe('1')
    expect(resetConverted!.element.value).toBe('400.5')
    await resetBase!.setValue('100')
    await resetConverted!.setValue('39900,0x.0')
    expect(resetConverted!.element.value).toBe('39900.00')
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
    const field = wrapper.get('.amount-currency')
    expect(field.get('[role="combobox"]').attributes('aria-label')).toBe('Expense currency')
    const amount = field.get('#debt-amount')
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
    await wrapper.get('[data-participant-id="self"] button').trigger('click')
    await wrapper.get('form').trigger('submit')
    expect(auth.protectedRequest.mock.calls.filter(call => call[1]?.method === 'POST')).toHaveLength(0)
    wrapper.unmount()
  })
  it('allows the author to pay without sharing and keeps them available as payer', async () => {
    const wrapper = await mountSuspended(CreateDebtForm)
    signedIn()
    await flushPromises()
    await fill(wrapper)
    await wrapper.get('[data-participant-id="self"] button').trigger('click')
    await flushPromises()
    expect(wrapper.findAll('.people-picker')[1]!.get('.multiselect__single').text()).toBe('Me')
    expect(wrapper.text()).toContain('Each share: €10.01')
    await wrapper.findAll('.people-picker input[role="combobox"]')[1]!.trigger('focus')
    expect(wrapper.findAll('.people-picker')[1]!.get('[data-value="self"]').text()).toBe('Me')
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
    auth.protectedRequest.mockImplementation(async (path: string, request) => {
      if (path === '/v1/connects/connect') return { id: 'connect', otherUser: other, canCreateDebt: true, canCreateTransfer: false, balanceAmount: 0, createdAt: debt.createdAt }
      if (path === '/v1/connects/connect/transfers') return page([])
      if (path === '/v1/debt-people' && request?.query?.ids === other.id) return page([{ ...other, email: 'boris@example.test' }])
      return options(path)
    })
    const connection = await mountSuspended(ConnectPage, { route: '/connects/connect' })
    await flushPromises()
    expect(connection.get('a[href="/debts/new?connect=connect"]').text()).toContain('New expense')
    connection.unmount()
    const wrapper = await mountSuspended(NewDebtPage, { route: '/debts/new?connect=connect' })
    await flushPromises()
    const pickers = wrapper.findAll('.people-picker')
    const row = pickers[0]!.get('[data-participant-id="other"]')
    expect(row.text()).toContain('Boris')
    expect(row.get('.form-help').text()).toBe('boris@example.test')
    expect(pickers[0]!.find('[data-participant-id="self"]').exists()).toBe(false)
    expect(pickers[1]!.get('.multiselect__single').text()).toBe('Me')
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
    const row = wrapper.get('[data-participant-id="self"]')
    expect(row.get('.ui-text').text()).toBe('Me')
    expect(row.get('.form-help').text()).toBe('private@example.test')
    expect(wrapper.findAll('.people-picker')[1]!.get('.multiselect__single').text()).toBe('Me')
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
    await wrapper.get('[data-participant-id="other"] button').trigger('click')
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
    expect(pickers[0]!.get('[data-participant-id="new-viewer"] .ui-text').text()).toBe('Me')
    expect(pickers[0]!.text()).not.toContain('Boris')
    expect(pickers[1]!.get('.multiselect__single').text()).toBe('Me')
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
  it('shows all contributions, lets a debtor pay a different creditor and reloads the remaining obligations', async () => {
    const anna = { id: 'anna', name: 'Anna', isActive: true }
    const gleb = { id: 'gleb', name: 'Gleb', isActive: true }
    const dinner = {
      ...debt, payer: anna, totalAmount: 8000, currency: 'EUR', shareAmount: 2000, participantCount: 4,
      payers: [{ user: anna, amount: 4000, connectId: 'ca' }, { user: other, amount: 4000, connectId: 'cb' }],
      participants: [self, anna, other, gleb].map(user => ({ ...debt.participants[0], isPayer: user === anna || user === other, user, debtParticipantId: user.id, shareAmount: 2000 })),
      obligations: [
        { debtorId: 'self', creditorId: 'anna', amount: 2000, remainingAmount: 2000, connectId: 'ca', transferId: 's1' },
        { debtorId: 'gleb', creditorId: 'other', amount: 2000, remainingAmount: 2000, connectId: null, transferId: null }
      ]
    }
    let recorded = false
    auth.protectedRequest.mockImplementation(async (path, request) => {
      if (request?.method === 'POST') {
        recorded = true
        return { ...transfer, id: 'manual', type: 'MANUAL', relatedDebtId: 'debt' }
      }
      if (path === '/v1/connects/ca' || path === '/v1/connects/cb') {
        return { id: path.slice(-2), canCreateTransfer: true, otherUser: path.endsWith('ca') ? anna : other, balanceAmount: 0 }
      }
      return recorded ? { ...dinner, obligations: [{ ...dinner.obligations[1], creditorId: 'anna' }] } : dinner
    })
    const wrapper = await mountSuspended(DebtCard, { route: '/debts/debt' })
    signedIn()
    await flushPromises()
    expect(wrapper.get('.expense-detail__metadata').text()).toContain('Boris')
    expect(wrapper.get('.expense-detail__metadata').text().match(/€40.00/gu)).toHaveLength(2)
    const before = wrapper.get('[data-testid="expense-obligations"]')
    expect(before.text()).toContain('Alex → Anna')
    expect(before.text()).toContain('Gleb → Boris')
    expect(before.get('a[href="/transfers/s1"]').exists()).toBe(true)
    await before.get('button.payment-trigger').trigger('click')
    await flushPromises()
    await selectValue(wrapper, 'payment-counterparty', 'other')
    await flushPromises()
    expect(wrapper.get<HTMLInputElement>('#payment-amount').element.value).toBe('20.00')
    await wrapper.get('#payment-amount').setValue('25.00')
    expect(wrapper.get('dialog').text()).toContain('Overpayment · €5.00')
    expect(wrapper.get('dialog').text()).not.toContain('Expected balance')
    await wrapper.get('dialog form').trigger('submit')
    await flushPromises()
    expect(auth.protectedRequest).toHaveBeenCalledWith('/v1/connects/cb/transfers', expect.objectContaining({
      body: { currency: 'EUR', amount: 2500, senderId: 'self', receiverId: 'other', relatedDebtId: 'debt' }
    }))
    expect(wrapper.get('[data-testid="expense-obligations"]').text()).toContain('Gleb → Anna')
    expect(wrapper.find('.payment-trigger').exists()).toBe(false)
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
