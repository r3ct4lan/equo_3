import type { Assignments, EditableLine, Receipt, ReceiptDraft, ReceiptLine, RecognizedLine } from '../types/receipt'
import { resolveSplit, splitFractions, splitInput, type WeightedSplitMethod } from './expense-split.ts'
import { generateIdempotencyKey } from './auth-flow.ts'
import { currencyDigits, MAX_AMOUNT_CENTS, moneyInput, parseMinorUnits } from './money.ts'

const priceFields = ['quantity', 'unitPrice', 'amount'] as const

export function editableLine(row?: RecognizedLine, currency = ''): EditableLine {
  const line: EditableLine = {
    key: generateIdempotencyKey(), name: row?.name ?? '', quantity: row ? row.quantity ?? '' : '1',
    unitPrice: row?.unitPrice ?? '', amount: row?.amount ?? '', assignments: {}
  }
  fillMissingPriceField(line, currency)
  return line
}

export function fillMissingPriceField(row: EditableLine, currency: string): void {
  const missing = priceFields.filter(field => !row[field].trim())
  if (missing.length !== 1) return
  const field = missing[0]!
  if (field !== 'quantity' && !units(row.quantity)) return
  if (field !== 'unitPrice' && priceValue(row.unitPrice, currency) === null) return
  if (field !== 'amount' && priceValue(row.amount, currency) === null) return
  if (field === 'amount') {
    row.amount = extendedPrice(row, currency) ?? ''
    return
  }
  const numerator = scaledDecimal(row.amount)
  const divisor = scaledDecimal(field === 'quantity' ? row.unitPrice : row.quantity)
  if (numerator === null || !divisor) return
  const digits = field === 'unitPrice' && currency ? currencyDigits(currency) : 6
  const result = (numerator * 10n ** BigInt(digits) + divisor / 2n) / divisor
  if (field === 'quantity' && result === 0n) return
  const raw = result.toString().padStart(digits + 1, '0')
  row[field] = digits ? (raw.slice(0, -digits) + '.' + raw.slice(-digits)).replace(/0+$/u, '').replace(/\.$/u, '') : raw
}

function scaledDecimal(text: string): bigint | null {
  const match = /^(\d{1,10})(?:[.,](\d{0,12}))?$/u.exec(text.trim())
  return match ? BigInt(match[1]! + (match[2] ?? '').padEnd(12, '0')) : null
}

function priceValue(text: string, currency: string): bigint | null {
  if (!currency) return scaledDecimal(text)
  const amount = receiptAmount(text, currency)
  return amount === null ? null : BigInt(amount)
}

export function itemPriceError(row: EditableLine, currency: string): 'invalid' | 'mismatch' | null {
  const expected = extendedPrice(row, currency)
  const total = priceValue(row.amount, currency)
  const expectedTotal = expected === null ? null : priceValue(expected, currency)
  if (!units(row.quantity) || priceValue(row.unitPrice, currency) === null || expectedTotal === null || total === null) return 'invalid'
  return expectedTotal === total ? null : 'mismatch'
}

export function receiptAmount(text: string, currency: string): number | null {
  if (!currency) return null
  const normalized = text.trim().replace(',', '.').replace(/(\.\d*?)0+$/u, '$1').replace(/\.$/u, '')
  return normalized === '0' ? 0 : parseMinorUnits(normalized, currency)
}

function receiptItemsTotal(draft: ReceiptDraft, currency: string): number | null {
  if (!currency) return null
  let total = 0
  for (const row of draft.lines) {
    const line = receiptAmount(row.amount, currency)
    if (line === null) return null
    total += line
  }
  return total
}

export function itemizedAmount(draft: ReceiptDraft, currency: string): string {
  const total = receiptItemsTotal(draft, currency)
  return total === null ? '' : moneyInput(total, currency)
}

export function receiptDifference(draft: ReceiptDraft, total: string, currency: string): number | null {
  const amount = receiptAmount(total, currency)
  if (!amount) return null
  const items = receiptItemsTotal(draft, currency)
  return items === null ? null : amount - items
}
export function extendedPrice(row: EditableLine, currency: string): string | null {
  const quantity = row.quantity.replace(',', '.')
  const price = row.unitPrice.replace(',', '.')
  if (!/^\d{1,9}(?:\.\d{1,6})?$/u.test(quantity) || !/^\d{1,10}(?:\.\d{1,6})?$/u.test(price)) return null
  const scale = (quantity.split('.')[1]?.length ?? 0) + (price.split('.')[1]?.length ?? 0)
  const product = BigInt(quantity.replace('.', '')) * BigInt(price.replace('.', ''))
  if (!currency) {
    const raw = product.toString().padStart(scale + 1, '0')
    return scale ? raw.slice(0, -scale) + '.' + raw.slice(-scale) : raw
  }
  const denominator = 10n ** BigInt(scale)
  const minor = (product * 10n ** BigInt(currencyDigits(currency)) + denominator / 2n) / denominator
  return minor <= BigInt(MAX_AMOUNT_CENTS) ? moneyInput(Number(minor), currency) : null
}

export function editReceipt(saved: Receipt, currency: string): ReceiptDraft {
  const inputs = (assignments: ReceiptLine['assignments'], method?: WeightedSplitMethod): Assignments => Object.fromEntries(
    Object.entries(assignments).map(([id, value]) => [id, method && typeof value === 'number' ? splitInput(method, value, currency) : value === null ? null : String(value)])
  )
  return {
    uploadId: saved.uploadId, discount: saved.discount, remainder: inputs(saved.remainder, saved.remainderMethod), remainderMethod: saved.remainderMethod, remainderSeats: saved.remainderSeats,
    lines: saved.lines.map(row => ({
      ...editableLine(), name: row.name, quantity: row.quantity, unitPrice: row.unitPrice === null ? '' : moneyInput(row.unitPrice, currency),
      amount: moneyInput(row.amount, currency), assignments: inputs(row.assignments, row.method), method: row.method, mergedSeats: row.mergedSeats
    }))
  }
}
function units(text: string): bigint | null {
  const match = /^(\d{1,9})(?:[.,](\d{1,6}))?$/u.exec(text)
  if (!match) return null
  const value = BigInt(match[1]! + (match[2] ?? '').padEnd(6, '0'))
  return value > 0n ? value : null
}
function gcd(a: bigint, b: bigint): bigint {
  while (b) [a, b] = [b, a % b]
  return a
}
export function receiptDebtMembers(shares: Record<string, number>, payerId: string, authorId: string): { participantIds: string[], includePayerInSplit: boolean } {
  const participantIds = Object.keys(shares).filter(id => id !== payerId)
  if (authorId !== payerId && !participantIds.includes(authorId)) participantIds.push(authorId)
  return { participantIds, includePayerInSplit: Object.hasOwn(shares, payerId) }
}

export function prepareReceipt(draft: ReceiptDraft, totalText: string, currency: string, autofill = false): { receipt: Receipt, shares: Record<string, number> } | null {
  const total = receiptAmount(totalText, currency)
  const gap = receiptDifference(draft, totalText, currency)
  if (!total || gap === null || draft.discount !== Math.max(0, -gap) || draft.lines.length > 300 || (draft.uploadId === null && !draft.lines.length)) return null
  const sums = new Map<string, [bigint, bigint]>()
  function add(id: string, amount: bigint, denominator: bigint) {
    const [a, b] = sums.get(id) ?? [0n, 1n]
    const numerator = a * denominator + amount * b
    const divisor = b * denominator
    const common = gcd(numerator, divisor)
    sums.set(id, [numerator / common, divisor / common])
  }

  function allocate(amount: number, quantity: string, assignments: Assignments, method?: WeightedSplitMethod, seats?: Record<string, number>): ReceiptLine['assignments'] | null {
    if (method) {
      if (!units(quantity)) return null
      const resolved = resolveSplit(method, amount, Object.keys(assignments), assignments, currency, autofill).values
      if (!resolved) return null
      const values = Object.fromEntries(Object.entries(resolved).filter(([, value]) => value > 0 || (method === 'exact' && amount === 0)))
      for (const [id, numerator, denominator] of splitFractions(amount, method, values)) add(id, numerator, denominator)
      return values
    }
    const entries = Object.entries(assignments)
    const allUnits = units(quantity)
    if (!entries.length || !allUnits) return null
    const equal = entries[0]![1] === null
    const denominator = equal ? entries.reduce((n, [id]) => n + BigInt(seats?.[id] ?? 1), 0n) : allUnits
    let used = 0n
    for (const [id, value] of entries) {
      if (equal !== (value === null)) return null
      const weight = value === null ? BigInt(seats?.[id] ?? 1) : units(value)
      if (weight === null) return null
      used += weight
      add(id, BigInt(amount) * weight, denominator)
    }
    return used === denominator ? Object.fromEntries(entries.map(([id, value]) => [id, value?.replace(',', '.') ?? null])) : null
  }
  const lines: ReceiptLine[] = []
  for (const row of draft.lines) {
    const amount = receiptAmount(row.amount, currency)
    const unitPrice = receiptAmount(row.unitPrice, currency)
    if (row.review || amount === null || (row.unitPrice && unitPrice === null)) return null
    const assignments = allocate(amount, row.quantity, row.assignments, row.method, row.mergedSeats)
    if (!assignments) return null
    lines.push({ name: row.name, quantity: row.quantity.replace(',', '.'), amount, unitPrice, assignments, ...(row.method ? { method: row.method } : {}), ...(row.mergedSeats ? { mergedSeats: row.mergedSeats } : {}) })
  }
  const remainder = gap > 0 ? allocate(gap, '1', draft.remainder, draft.remainderMethod, draft.remainderSeats) : {}
  if (remainder === null || (gap > 0 && draft.remainderReview)) return null
  const shares = Object.fromEntries([...sums].map(([id, [a, b]]) => {
    const divisor = b * BigInt(total + draft.discount)
    return [id, Number((a * BigInt(total) + divisor - 1n) / divisor)]
  }))
  return { shares, receipt: { uploadId: draft.uploadId, lines, discount: draft.discount, remainder, ...(gap > 0 && draft.remainderMethod ? { remainderMethod: draft.remainderMethod } : {}), ...(gap > 0 && draft.remainderSeats ? { remainderSeats: draft.remainderSeats } : {}) } }
}
