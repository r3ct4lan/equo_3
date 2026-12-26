import type { BriefUser } from '~/types/finance'
import { translate, translateError } from '~/utils/translations'

export function useTranslation() {
  const { locale } = useLocale()
  const t = (text: string) => translate(locale.value, text)
  function personLabel(person: Pick<BriefUser, 'name' | 'isGuest'>): string {
    return person.isGuest ? person.name + ' · ' + t('No account') : person.name
  }
  return { t, personLabel, tError: (text: string) => translateError(locale.value, text) }
}
