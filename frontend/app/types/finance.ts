import type { ExpenseSplit } from '../utils/expense-split'
import type { Receipt } from './receipt'

export interface BriefUser { id: string, name: string, isActive: boolean, isGuest?: true }
export interface ExpensePayer { user: BriefUser, amount: number, connectId: string | null }
export interface ExpenseObligation {
  debtorId: string
  creditorId: string
  amount: number
  remainingAmount: number
  transferId: string | null
  connectId: string | null
}
export interface Contribution { userId: string, amount: number }
export interface Pagination { nextCursor: string | null, hasMore: boolean }
export interface Page<T> { items: T[], pagination: Pagination }
interface CurrencyView {
  currency?: string
  viewerCurrency?: string
  equivalentAmount?: number | null
  rateCurrency?: string | null
  manualRate?: string | null
}
export interface DebtSummary extends CurrencyView {
  id: string
  title: string
  totalAmount: number
  payer: BriefUser
  payers?: ExpensePayer[]
  participantCount: number
  shareAmount: number | null
  canEdit: boolean
  isDeleted: boolean
  version: number
  createdAt: string
}
export interface DebtView extends DebtSummary {
  obligations?: ExpenseObligation[]
  split?: ExpenseSplit
  receipt?: Receipt & { photos: number[] }
  description: string | null
  createdBy: BriefUser
  includePayerInSplit: boolean
  participants: { debtParticipantId: string, user: BriefUser, remainingAmount?: number | null, equivalentAmount?: number | null, isPayer: boolean, isAuthor: boolean, shareAmount: number, transferId: string | null, connectId: string | null }[]
  canDelete: boolean
}
interface DebtBody extends Record<string, unknown> {
  currency?: string
  manualRate?: string | null
  split?: ExpenseSplit | { method: 'equal' }
  title: string
  description: string | null
  totalAmount: number
  participantIds: string[]
}
type WithContributions = { payers: Contribution[], payerId?: never, includePayerInSplit?: never }
type WithSinglePayer = { includePayerInSplit: boolean, payers?: never }
export type CreateDebtBody = DebtBody & (WithContributions | (WithSinglePayer & { payerId: string }))
export type UpdateDebtBody = DebtBody & (WithContributions | WithSinglePayer)
export interface TransferView extends CurrencyView {
  creditedAmount?: number
  remainingAmount?: number | null
  excessAmount?: number | null
  shareCurrency?: string | null
  availableBeforePayment?: number | null
  shareRemainingAmount?: number | null
  settlementRate?: string | null
  id: string
  connectId: string
  sender: BriefUser
  receiver: BriefUser
  amount: number
  type: 'DEBT_SHARE' | 'MANUAL'
  createdBy: BriefUser | null
  debtReference: { id: string, isAccessible: boolean, title?: string, isDeleted?: boolean } | null
  relatedTransferId: string | null
  relatedDebtId?: string | null
  isDeleted: boolean
  canEdit: boolean
  canDelete: boolean
  version: number
  createdAt: string
}

export interface CreateManualTransferBody {
  currency?: string
  manualRate?: string | null
  senderId: string
  receiverId: string
  amount: number
  relatedTransferId?: string | null
  relatedDebtId?: string | null
}
