import { expect, test } from '@playwright/test'
import { admin, employee } from '../support/accounts'
import { Api, REFUND_POLICY, logIn } from '../support/app'

const question = 'What is the refund window?'
// What the fake answer generator streams for a passage: its first sentence, cited as [1].
const answer = 'According to the documents, The refund window is 30 days.'

test.beforeAll(async ({ playwright }) => {
  const api = await Api.logIn(playwright, admin)
  await api.ensureRefundPolicyReady()
  await api.dispose()
})

test('J3 cited answer: streams, cites the source, shows in the sidebar and survives a reload', async ({
  page,
}) => {
  await logIn(page, employee)

  await page.getByLabel('Your question').fill(question)
  const stream = page.waitForResponse(
    (response) =>
      response.request().method() === 'POST' &&
      /\/api\/conversations\/\d+\/messages$/.test(response.url()),
  )
  await page.getByRole('button', { name: 'Ask' }).click()

  // The answer comes through nginx as server-sent events: several `delta` events with the text, then `done`.
  // The UI ends up the same whether or not the deltas were any good (`done` carries the whole answer), so the
  // stream itself is checked here.
  const response = await stream
  expect(response.headers()['content-type']).toContain('text/event-stream')
  const body = await response.text()
  const deltas = body.match(/^event: delta\ndata: \{"text":".+"\}$/gm) ?? []
  expect(deltas.length, 'delta events carrying text').toBeGreaterThan(1)
  expect(body).toMatch(/^event: done$/m)

  const thread = page.getByRole('list', { name: 'Conversation' })
  await expect(thread.getByText(answer)).toBeVisible()
  const sources = page.getByRole('region', { name: 'Sources' })
  await expect(thread.getByRole('link', { name: 'Source 1' })).toBeVisible()
  await expect(sources.getByText(REFUND_POLICY)).toBeVisible()
  await expect(page).toHaveURL(/\/c\/\d+$/)

  const sidebar = page.getByRole('complementary', { name: 'Conversations' })
  await expect(
    sidebar.getByRole('link', { name: question }).first(),
  ).toBeVisible()

  // The saved conversation comes back whole after a reload.
  await page.reload()
  await expect(thread.getByText(answer)).toBeVisible()
  await expect(sources.getByText(REFUND_POLICY)).toBeVisible()

  // And reopens from the sidebar.
  await page.getByRole('link', { name: 'docrag-chat' }).click()
  await sidebar.getByRole('link', { name: question }).first().click()
  await expect(thread.getByText(answer)).toBeVisible()
  await expect(sources.getByText(REFUND_POLICY)).toBeVisible()
})
