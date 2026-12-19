import test from 'node:test'
import assert from 'node:assert/strict'
import { contributionCommand, resolveContributions } from '../../app/utils/expense-payers.ts'
import { expensePayments } from '../../app/utils/expense-payments.ts'

const resolve = (total, amounts, currency = 'EUR') => resolveContributions(
  total, amounts.map((input, index) => ({ user: { id: String(index) }, input })), currency
)

test('blank contributions split only the remainder, with extra units at the end in form order', () => {
  for (const [total, amounts, expected, currency] of [
    [12000, ['70', ''], [7000, 5000]],
    [12000, ['70', '', ''], [7000, 2500, 2500]],
    [12000, ['70', '30', ''], [7000, 3000, 2000]],
    [12001, ['70', '', ''], [7000, 2500, 2501]],
    [11, ['', '3', '', ''], [2, 3, 3, 3], 'JPY'],
    [10004, ['5,001', ''], [5001, 5003], 'KWD'],
    [2147483647, ['', ''], [1073741823, 1073741824]]
  ]) {
    const result = resolve(total, amounts, currency)
    assert.deepEqual(result.payers, expected.map((amount, index) => ({ userId: String(index), amount })))
  }
})

test('empty, zero, duplicate, malformed and unbalanced contributions never produce a command', () => {
  for (const inputs of [[], ['0', ''], ['.'], ['-1', ''], ['0.001', ''], ['1.01', ''], ['1', ''], ['0.99'], ['1.01']]) {
    assert.equal(resolve(100, inputs).payers, null)
  }
  assert.equal(resolve(1, ['', '']).payers, null)
  assert.equal(resolve(null, ['']).payers, null)
  assert.equal(resolveContributions(100, ['ABC', 'abc'].map(id => ({ user: { id }, input: '' })), 'EUR').payers, null)
})

test('ordinary expenses require the author and two people after zero shares are filtered, receipts keep the author', () => {
  const values = { title: 'Dinner', description: '' }
  const rows = [{ userId: 'anna', amount: 1500 }]
  assert.equal(contributionCommand(values, 1500, rows, ['anna', 'b'], 'anna', { anna: 100, b: 0 }), null)
  assert.equal(contributionCommand(values, 1500, rows, ['anna', 'b'], 'vera'), null)
  assert.deepEqual(contributionCommand(values, 1500, rows, ['b'], 'vera', undefined, true).participantIds, ['b', 'vera'])
  assert.deepEqual(contributionCommand(values, 1500, rows, ['b'], 'anna', undefined, true).participantIds, ['b'])
})

test('the proposed payment and the credit limit are distinct, and either side can report the actual pair', () => {
  const person = (id, isActive = true) => ({ user: { id, isActive }, connectId: 'c-' + id })
  const debt = {
    currency: 'RSD', id: 'd', payers: [person('b'), person('a'), person('c', false)], participants: [person('v'), person('g')],
    obligations: [
      { debtorId: 'v', creditorId: 'a', remainingAmount: 1500 },
      { debtorId: 'g', creditorId: 'a', remainingAmount: 2000 },
      { debtorId: 'v', creditorId: 'b', remainingAmount: 1000 },
      { debtorId: 'v', creditorId: 'c', remainingAmount: 500 }
    ]
  }
  const summarize = id => expensePayments(debt, id).map(row => [row.connectId, row.outgoing, row.suggested, row.available])
  assert.deepEqual(summarize('v'), [['c-b', true, 1000, 1000], ['c-a', true, 1500, 3000]])
  assert.deepEqual(summarize('g'), [['c-a', true, 2000, 2000], ['c-b', true, 1000, 1000]])
  assert.deepEqual(summarize('b'), [['c-v', false, 1000, 1000], ['c-g', false, 1000, 1000]])
  assert.deepEqual(summarize('stranger'), [])
  assert.deepEqual(expensePayments({ ...debt, isDeleted: true }, 'g'), [])
  assert.deepEqual(expensePayments({ ...debt, obligations: [] }, 'g'), [])
})
