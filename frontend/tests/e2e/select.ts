import type { Locator } from '@playwright/test'
import { expect } from './fixtures'

export async function selectOption(input: Locator, value: string): Promise<void> {
  await input.focus()
  if (await input.inputValue()) await input.fill('')
  await input.locator('..').locator('..').locator(`[data-value="${value}"]`).click()
}

export async function setPerson(picker: Locator, value: string, selected: boolean): Promise<void> {
  const input = picker.getByRole('combobox')
  if (await picker.getAttribute('data-selected-list') === 'true') {
    const row = picker.locator(`[data-participant-id="${value}"]`)
    if (!selected) {
      await row.getByRole('button').click()
      await expect(row).toHaveCount(0)
    }
    else if (!await row.count()) {
      await input.focus()
      if (await input.inputValue()) await input.fill('')
      await picker.locator(`[data-value="${value}"]`).click()
      await expect(row).toBeVisible()
    }
    return
  }
  await input.focus()
  if (await input.inputValue()) await input.fill('')
  const option = picker.locator(`[data-value="${value}"]`)
  await option.waitFor({ state: 'visible' })
  const isSelected = await option.locator('..').locator('..').getAttribute('aria-selected') === 'true'
  if (isSelected !== selected) await option.click()
  await input.press('Escape')
  await expect(input).toHaveAttribute('aria-expanded', 'false')
}
