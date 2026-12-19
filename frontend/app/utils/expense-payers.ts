import type { BriefUser, Contribution, CreateDebtBody } from '../types/finance'
import { parseMinorUnits } from './money.ts'

export interface PayerDraft { user: BriefUser, input: string }

export function resolveContributions(total: number | null, rows: PayerDraft[], currency: string) {
  const invalid = new Set<string>()
  const ids = new Set<string>()
  const amounts = new Map<string, number>()
  let remaining = BigInt(total ?? 0)
  let blanks = 0
  for (const { user, input } of rows) {
    const id = user.id.toLowerCase()
    if (!id || ids.has(id)) invalid.add(user.id)
    ids.add(id)
    if (!input) {
      blanks++
      continue
    }
    const amount = parseMinorUnits(input.replace(/^[.,]/u, '0$&'), currency)
    if (amount === null) invalid.add(user.id)
    else {
      amounts.set(user.id, amount)
      remaining -= BigInt(amount)
    }
  }
  if (total !== null && !invalid.size && remaining >= 0n && blanks) {
    // Floor each step. Leftover minor units go to the last blank rows.
    for (const { user, input } of rows) {
      if (input) continue
      const amount = remaining / BigInt(blanks--)
      if (!amount) invalid.add(user.id)
      amounts.set(user.id, Number(amount))
      remaining -= amount
    }
  }
  const payers = rows.length && total !== null && !invalid.size && !remaining
    ? rows.map(({ user }) => ({ userId: user.id, amount: amounts.get(user.id)! }))
    : null
  return { invalid, amounts, remaining: total === null || invalid.size ? null : remaining, payers }
}

export function contributionCommand(
  values: { title: string, description: string }, total: number | null, payers: Contribution[] | null,
  participants: string[], authorId: string, assignments?: Record<string, number>, receipt = false
): CreateDebtBody | null {
  if (!values.title.trim() || !total || !payers?.length || !participants.length) return null
  const members = new Set(payers.map(row => row.userId))
  const ids = new Set(participants)
  if (receipt && !members.has(authorId)) ids.add(authorId)
  for (const id of ids) {
    if (!assignments || assignments[id] || id === authorId) members.add(id)
  }
  if (!members.has(authorId) || members.size < 2) return null
  return {
    title: values.title.trim(), description: values.description || null, totalAmount: total,
    payers, participantIds: [...ids].sort()
  }
}
