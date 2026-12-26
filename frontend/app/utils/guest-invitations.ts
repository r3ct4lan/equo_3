// Client only. Keep the capability out of Nuxt payload, URL parameters and storage.
let continuation: string | null = null

export function rememberGuestInvitation(token: string | null): void {
  continuation = token
}

export function takeGuestInvitation(): string | null {
  const token = continuation
  continuation = null
  return token
}
