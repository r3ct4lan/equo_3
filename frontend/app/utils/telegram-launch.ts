export function readTelegramInitData(hash: string): string | null {
  const values = new URLSearchParams(hash.slice(1)).getAll('tgWebAppData')
  if (values.length === 0) return null
  return values.length === 1 ? values[0]! : ''
}

export function telegramLaunchId(initData?: string): string | null {
  if (initData === undefined) return null
  const fields = new URLSearchParams(initData)
  const timestamp = fields.get('auth_date') ?? ''
  if (!/^[0-9]{1,12}$/u.test(timestamp)) return null
  const query = fields.get('query_id') ?? ''
  return /^[A-Za-z0-9_-]{1,128}$/u.test(query) ? timestamp + ':' + query : timestamp
}

const GUEST_PREFIX = 'guest_'
const GUEST_TOKEN = /^[A-Za-z0-9_-]{1,16}\.[A-Za-z0-9_-]{43}$/u
const INVITATION_PREFIX = 'invite_'
const INVITATION_TOKEN = /^[0-9a-f-]{36}\.[A-Za-z0-9_-]{43}$/u

export function telegramInvitationUrl(token: string, botUsername: string): string | null {
  return INVITATION_TOKEN.test(token) ? launchUrl(INVITATION_PREFIX, token, botUsername) : null
}

function encodeToken(token: string): string {
  return btoa(token).replaceAll('+', '-').replaceAll('/', '_').replace(/=+$/u, '')
}

function launchUrl(prefix: string, token: string, botUsername: string): string | null {
  if (!/^[a-zA-Z0-9_]{5,32}$/u.test(botUsername)) return null
  const startParam = prefix + encodeToken(token)
  return `https://t.me/${botUsername}?startapp=${startParam}`
}

export function guestToken(value: string): string | null {
  return GUEST_TOKEN.test(value) ? value : null
}

export function telegramGuestUrl(token: string, botUsername: string): string | null {
  return guestToken(token) ? launchUrl(GUEST_PREFIX, token, botUsername) : null
}

export function isTelegramGuest(startParam: string): boolean {
  return startParam.startsWith(GUEST_PREFIX)
}

export function readTelegramGuest(startParam: string): string | null {
  if (!isTelegramGuest(startParam)) return null
  const encoded = startParam.slice(GUEST_PREFIX.length)
  if (!/^[A-Za-z0-9_-]{60,80}$/u.test(encoded)) return null
  try {
    const token = atob(encoded.replaceAll('-', '+').replaceAll('_', '/'))
    return encodeToken(token) === encoded ? guestToken(token) : null
  }
  catch {
    return null
  }
}

export function isTelegramInvitation(startParam: string): boolean {
  return startParam.startsWith(INVITATION_PREFIX)
}

export function readTelegramInvitation(startParam: string): string | null {
  if (!isTelegramInvitation(startParam)) return null
  const encoded = startParam.slice(INVITATION_PREFIX.length)
  if (!/^[A-Za-z0-9_-]{107}$/u.test(encoded)) return null

  try {
    const token = atob(encoded.replaceAll('-', '+').replaceAll('_', '/'))
    return INVITATION_TOKEN.test(token) ? token : null
  }
  catch {
    return null
  }
}
