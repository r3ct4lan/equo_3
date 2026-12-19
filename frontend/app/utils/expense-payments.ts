import type { BriefUser, DebtView } from '../types/finance'

export interface ExpensePayment {
  debtId: string
  currency: string
  user: BriefUser
  connectId: string
  outgoing: boolean
  suggested: number
  available: number
}

export function expensePayments(debt: DebtView, viewerId: string): ExpensePayment[] {
  if (!viewerId || debt.isDeleted || !debt.obligations || !debt.payers) return []
  const open = debt.obligations.filter(row => row.remainingAmount > 0)
  const outgoing = open.some(row => row.debtorId === viewerId)
  const own = new Map<string, number>()
  const balances = new Map<string, number>()
  let total = 0
  for (const row of open) {
    const counterparty = outgoing ? row.creditorId : row.debtorId
    balances.set(counterparty, (balances.get(counterparty) ?? 0) + row.remainingAmount)
    if ((outgoing ? row.debtorId : row.creditorId) === viewerId) {
      own.set(counterparty, row.remainingAmount)
      total += row.remainingAmount
    }
  }
  if (!total) return []
  const people = outgoing ? debt.payers : debt.participants
  const options: ExpensePayment[] = []
  for (const { user, connectId } of people) {
    const available = Math.min(total, balances.get(user.id) ?? 0)
    if (!user.isActive || !connectId || !available || user.id === viewerId) continue
    options.push({
      debtId: debt.id, currency: debt.currency ?? 'EUR', user, connectId, outgoing,
      suggested: own.get(user.id) ?? available, available
    })
  }
  return options.sort((a, b) => Number(own.has(b.user.id)) - Number(own.has(a.user.id)))
}
