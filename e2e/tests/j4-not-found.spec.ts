import { expect, test } from '@playwright/test'
import { admin, employee } from '../support/accounts'
import { Api, logIn } from '../support/app'

test.beforeAll(async ({ playwright }) => {
  const api = await Api.logIn(playwright, admin)
  await api.ensureRefundPolicyReady()
  await api.dispose()
})

test('J4 not found: a question the library cannot answer says so and cites nothing', async ({
  page,
}) => {
  await logIn(page, employee)

  // Shares no word with the library, so no passage is similar enough.
  await page.getByLabel('Your question').fill('Where do penguins live?')
  await page.getByRole('button', { name: 'Ask' }).click()

  await expect(page.getByText('Not found in the documents')).toBeVisible()
  await expect(
    page.getByRole('list', { name: 'Conversation' }).getByText(
      "The documents don't contain the answer to that question.",
    ),
  ).toBeVisible()
  await expect(page.getByRole('region', { name: 'Sources' })).toHaveCount(0)
})
