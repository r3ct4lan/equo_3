import { formatDateTime } from '~/utils/locale'

export function useGuestExpiry(deadline: () => string | null, expire: () => void) {
  const { locale } = useLocale()
  const expires = computed(() => {
    const value = deadline()
    return value ? formatDateTime(new Date(value), locale.value) + ' UTC' : ''
  })
  watch(deadline, (value, _, cleanup) => {
    if (!value) return
    const timer = setTimeout(expire, Math.max(Date.parse(value) - Date.now(), 0))
    cleanup(() => clearTimeout(timer))
  })
  return expires
}
