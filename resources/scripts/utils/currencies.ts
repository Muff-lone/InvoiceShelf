import type { Currency } from '@/scripts/types/domain/currency'

const PRIORITY_CURRENCIES = ['CZK', 'EUR'] as const

/**
 * Returns currencies with CZK first and EUR second, keeping the remaining
 * currencies in their original order.
 */
export function sortCurrenciesCzechFirst(currencies: Currency[]): Currency[] {
  const priorityMap = new Map<string, number>(
    PRIORITY_CURRENCIES.map((code, index) => [code, index]),
  )

  return [...currencies].sort((a, b) => {
    const rankA = priorityMap.get(a.code) ?? PRIORITY_CURRENCIES.length
    const rankB = priorityMap.get(b.code) ?? PRIORITY_CURRENCIES.length

    return rankA - rankB
  })
}
