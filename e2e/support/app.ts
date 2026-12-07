import {
  expect,
  type APIRequestContext,
  type Page,
  type PlaywrightWorkerArgs,
} from '@playwright/test'
import { readFileSync } from 'node:fs'
import path from 'node:path'
import type { admin } from './accounts'

type Account = typeof admin

// nginx inside the compose network (docker-compose.e2e.yml).
export const baseURL = 'http://web'

export const REFUND_POLICY = 'refund-policy.txt'
const refundPolicyPath = path.join(__dirname, '..', 'fixtures', REFUND_POLICY)

/** Logs in through the login form and waits for the chat page. */
export async function logIn(page: Page, account: Account): Promise<void> {
  await page.goto('/login')
  await page.getByLabel('Email').fill(account.email)
  await page.getByLabel('Password').fill(account.password)
  await page.getByRole('button', { name: 'Log in' }).click()
  await expect(
    page.getByRole('heading', { name: 'Chat', exact: true }),
  ).toBeVisible()
}

interface ApiDocument {
  id: number
  original_name: string
  status: 'processing' | 'ready' | 'failed'
}

/**
 * A logged-in API client for setting up data in `beforeAll`, with the Sanctum SPA cookie dance the browser does.
 * Tests still drive the UI for what they check; this only prepares the library.
 */
export class Api {
  private constructor(private readonly context: APIRequestContext) {}

  static async logIn(
    playwright: PlaywrightWorkerArgs['playwright'],
    account: Account,
  ): Promise<Api> {
    const context = await playwright.request.newContext({
      baseURL,
      // Sanctum treats a request as the SPA's only if it names a stateful domain.
      extraHTTPHeaders: { Origin: baseURL, Referer: `${baseURL}/` },
    })
    await context.get('/api/sanctum/csrf-cookie')
    const api = new Api(context)
    const login = await api.send('post', '/api/login', {
      data: { email: account.email, password: account.password },
    })
    expect(login.ok()).toBe(true)
    return api
  }

  async dispose(): Promise<void> {
    await this.context.dispose()
  }

  /** Puts refund-policy.txt in the library (a duplicate is fine) and waits until it is ready. */
  async ensureRefundPolicyReady(): Promise<void> {
    const upload = await this.send('post', '/api/documents', {
      multipart: {
        file: {
          name: REFUND_POLICY,
          mimeType: 'text/plain',
          buffer: readFileSync(refundPolicyPath),
        },
      },
    })
    // 201 when new, 422 when an earlier test already added the same content.
    expect([201, 422]).toContain(upload.status())

    await expect
      .poll(async () => (await this.documents()).find(isRefundPolicy)?.status, {
        message: 'refund-policy.txt should reach ready',
        timeout: 60_000,
      })
      .toBe('ready')
  }

  async emptyLibrary(): Promise<void> {
    for (const document of await this.documents()) {
      const response = await this.send('delete', `/api/documents/${document.id}`)
      expect(response.status()).toBe(204)
    }
    expect(await this.documents()).toEqual([])
  }

  private async documents(): Promise<ApiDocument[]> {
    const response = await this.context.get('/api/documents')
    expect(response.ok()).toBe(true)
    const body = (await response.json()) as { data: ApiDocument[] }
    return body.data
  }

  private async send(
    method: 'post' | 'delete',
    url: string,
    options: Parameters<APIRequestContext['post']>[1] = {},
  ) {
    const state = await this.context.storageState()
    const token = state.cookies.find((c) => c.name === 'XSRF-TOKEN')?.value
    return this.context[method](url, {
      ...options,
      headers: {
        ...options.headers,
        'X-XSRF-TOKEN': decodeURIComponent(token ?? ''),
      },
    })
  }
}

function isRefundPolicy(document: ApiDocument): boolean {
  return document.original_name === REFUND_POLICY
}
