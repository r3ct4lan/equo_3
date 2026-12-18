import { currencyDigits, moneyInput, parseMinorUnits } from './money.ts'

export type WeightedSplitMethod = 'percent' | 'parts' | 'exact'
export type ExpenseSplitMethod = 'equal' | WeightedSplitMethod
export interface ExpenseSplit { method: WeightedSplitMethod, values: Record<string, number> }
export type SplitInputs = Record<string, string | null>

export const expenseSplitOptions = [
  { value: 'equal', label: 'Equally' },
  { value: 'percent', label: 'By percentage' },
  { value: 'parts', label: 'By proportion' },
  { value: 'exact', label: 'Exact amounts' }
] as const

export function isWeightedSplit(method: string): method is WeightedSplitMethod {
  return method === 'percent' || method === 'parts' || method === 'exact'
}

export function splitInput(method: WeightedSplitMethod, amount: number, currency: string): string {
  return method === 'exact' ? moneyInput(amount, currency) : String(amount)
}

function parseSplitInput(method: WeightedSplitMethod, input: string, currency: string): number | null {
  if (method === 'exact') {
    const zeroes = currencyDigits(currency)
    if (/^0+(?:[.,]0+)?$/u.test(input.trim()) && (input.trim().split(/[.,]/u)[1]?.length ?? 0) <= zeroes) return 0
    return currency ? parseMinorUnits(input.replace(/^[.,]/u, '0$&'), currency) : null
  }
  const value = /^\d+$/u.test(input.trim()) ? Number(input) : NaN
  return Number.isSafeInteger(value) ? value : null
}

export function resolveSplit(
  method: WeightedSplitMethod, total: number | null, ids: string[], inputs: SplitInputs, currency: string, autofill: boolean
) {
  const values: Record<string, number> = {}
  const missing = ids.filter(id => !inputs[id])
  const target = method === 'percent' ? 100 : total
  let sum = 0n
  let invalid = false
  for (const id of ids) {
    const input = inputs[id] || (method === 'parts' ? '1' : null)
    if (input === null) continue
    const number = parseSplitInput(method, input, currency)
    if (number === null) {
      invalid = true
      continue
    }
    values[id] = number
    sum += BigInt(number)
  }
  let remaining = method === 'parts' || target === null || invalid ? null : BigInt(target) - sum
  let automatic: { id: string, value: string } | null = null
  const lastBlank = missing.length === 1 ? missing[0] : undefined
  if (lastBlank !== undefined && (autofill || inputs[lastBlank] === '') && remaining !== null && remaining >= 0n) {
    const id = lastBlank
    const amount = Number(remaining)
    automatic = { id, value: splitInput(method, amount, currency) }
    values[id] = amount
    remaining = 0n
  }
  const valid = total !== null && ids.length > 0 && Object.keys(values).length === ids.length
    && !invalid && (method === 'parts' ? sum > 0n : remaining === 0n)
  return { values: valid ? values : null, invalid, remaining, automatic }
}

export function splitFractions(total: number, method: WeightedSplitMethod, values: Record<string, number>) {
  const denominator = method === 'parts' ? Object.values(values).reduce((sum, value) => sum + BigInt(value), 0n) : 100n
  return Object.entries(values).map(([id, value]) => [id, method === 'exact' ? BigInt(value) : BigInt(total) * BigInt(value), method === 'exact' ? 1n : denominator] as const)
}

export function splitPreview(total: number, method: WeightedSplitMethod, values: Record<string, number>): Record<string, number> {
  return Object.fromEntries(splitFractions(total, method, values).map(([id, numerator, denominator]) => [id, Number((numerator + denominator - 1n) / denominator)]))
}

export function sameSplit(a: ExpenseSplit, b: ExpenseSplit | undefined): boolean {
  return !!b && a.method === b.method && Object.keys(a.values).length === Object.keys(b.values).length
    && Object.entries(a.values).every(([id, value]) => b.values[id] === value)
}
