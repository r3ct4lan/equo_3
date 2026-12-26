import { rememberGuestInvitation } from '~/utils/guest-invitations'
import { guestToken } from '~/utils/telegram-launch'

export default defineNuxtRouteMiddleware((to) => {
  if (import.meta.server || !to.hash || to.hash === '#main-content') return
  // Strip the fragment before scroll handling can log it as a missing anchor.
  rememberGuestInvitation(guestToken(to.hash.slice(1)))
  return { path: '/guest', replace: true, force: true }
})
