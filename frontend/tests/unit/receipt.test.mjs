import test from 'node:test'
import assert from 'node:assert/strict'
import { editableLine, itemizedAmount, prepareReceipt, receiptDebtMembers } from '../../app/utils/receipt.ts'

const row = (amount, assignments, quantity = '1') => ({ ...editableLine(), amount, quantity, assignments })
const draft = (lines, discount = 0, remainder = {}) => ({ uploadId: 'receipt', lines, discount, remainder })
test('previews final individual shares and requires every unit and the printed difference to be allocated', () => {
  const preview = (lines, total, discount = 0, remainder = {}) => prepareReceipt(draft(lines, discount, remainder), total, 'EUR')?.shares
  assert.deepEqual(preview([row('8', { anna: null }), row('12', { boris: null }), row('4', { anna: null, boris: null })], '24'), { anna: 1000, boris: 1400 })
  assert.deepEqual(preview([row('12', { anna: '1', boris: '2' }, '3')], '12'), { anna: 400, boris: 800 })
  assert.equal(preview([row('12', { anna: '1' }, '3')], '12'), undefined)
  assert.equal(preview([row('12', { anna: null })], '13'), undefined)
  assert.deepEqual(preview([row('12', { anna: null })], '13', 0, { boris: null }), { anna: 1200, boris: 100 })
  const all = { anna: null, boris: null, vera: null }
  assert.deepEqual(preview([row('1', all), row('2', all)], '3'), { anna: 100, boris: 100, vera: 100 })
  assert.deepEqual(preview([row('20', { anna: null }), row('10', { boris: null })], '24', 600), { anna: 1600, boris: 800 })
})

test('excludes zero weights on free items and preserves explicit gift recipients', () => {
  const lines = [
    row('12', { anna: null, boris: null }),
    { ...row('0', { anna: '100', vera: '0' }), method: 'percent' },
    { ...row('0', { boris: '1', vera: '0' }), method: 'parts' },
    { ...row('0', { guest: '0' }), method: 'exact' }
  ]
  const { shares, receipt } = prepareReceipt(draft(lines), '12', 'EUR')
  assert.deepEqual(shares, { anna: 600, boris: 600, guest: 0 })
  assert.deepEqual(receipt.lines[1].assignments, { anna: 100 })
  assert.deepEqual(receipt.lines[2].assignments, { boris: 1 })
  assert.deepEqual(receipt.lines[3].assignments, { guest: 0 })
})

test('derives distinct expense members from item and remainder assignments while retaining a non-paying author', () => {
  const receipt = draft([row('2', { anna: null }), row('1', { anna: null, boris: null })], 0, { vera: null })
  const { shares } = prepareReceipt(receipt, '4', 'EUR')
  assert.deepEqual(receiptDebtMembers(shares, 'anna', 'anna'), { participantIds: ['boris', 'vera'], includePayerInSplit: true })
  assert.deepEqual(receiptDebtMembers(shares, 'payer', 'author'), { participantIds: ['anna', 'boris', 'vera', 'author'], includePayerInSplit: false })
})

test('fills any one missing receipt value and leaves ambiguous or zero-divisor inputs editable', () => {
  const fill = (quantity, unitPrice, amount, currency = 'EUR') => editableLine({ quantity, unitPrice, amount }, currency)
  assert.equal(fill('2,5', '4.20', null).amount, '10.50')
  assert.equal(fill(null, '4.20', '10.50').quantity, '2.5')
  assert.equal(fill('2.5', null, '10.50').unitPrice, '4.2')
  assert.equal(fill(null, '0', '10.50').quantity, '')
  assert.equal(fill(null, null, '10.50').quantity, '')
  assert.equal(fill('3', null, '10', 'JPY').unitPrice, '3')
})

test('adds line totals with the exact precision of the expense currency', () => {
  assert.equal(itemizedAmount(draft([row('0.10', {}), row('0,20', {}), row('0', {})]), 'EUR'), '0.30')
  assert.equal(itemizedAmount(draft([row('0.005', {}), row('1.015', {})]), 'KWD'), '1.020')
  assert.equal(itemizedAmount(draft([row('10', {}), row('20', {})]), 'JPY'), '30')
  assert.equal(itemizedAmount(draft([row('10.1', {})]), 'JPY'), '')
  assert.equal(itemizedAmount(draft([]), 'EUR'), '0.00')
})
