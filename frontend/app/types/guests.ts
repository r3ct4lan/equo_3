export interface Guest {
  id: string
  name: string
  connectId: string
  invitationExpiresAt: string | null
  pending: { claimId: string, candidateName: string, expiresAt: string } | null
}

export interface GuestInvitation {
  token: string
  expiresAt: string
}

export interface GuestClaim {
  claimId: string
  verificationCode: string
  expiresAt: string
}
