import { expect, test } from '@playwright/test'
import path from 'node:path'
import { admin } from '../support/accounts'
import { Api, REFUND_POLICY, logIn } from '../support/app'

const fixture = path.join(__dirname, '..', 'fixtures', REFUND_POLICY)

test.beforeAll(async ({ playwright }) => {
  const api = await Api.logIn(playwright, admin)
  await api.emptyLibrary()
  await api.dispose()
})

test('J2 upload: the document reaches ready, a second upload is refused as a duplicate', async ({
  page,
}) => {
  await logIn(page, admin)
  await page.getByRole('link', { name: 'Documents' }).click()
  await expect(
    page.getByRole('heading', { name: 'Documents', exact: true }),
  ).toBeVisible()

  const upload = async () => {
    await page.getByLabel(/^Document \(PDF/).setInputFiles(fixture)
    await page.getByRole('button', { name: 'Upload' }).click()
  }

  // Ready means the queue worker ran the job with the fake embedder.
  await upload()
  const row = page.getByRole('row', { name: new RegExp(REFUND_POLICY) })
  await expect(row.getByText('Ready', { exact: true })).toBeVisible({
    timeout: 60_000,
  })

  await upload()
  await expect(
    page.getByText(`This file is already in the library: ${REFUND_POLICY}`),
  ).toBeVisible()
  await expect(page.getByRole('row', { name: new RegExp(REFUND_POLICY) })).toHaveCount(1)
})
