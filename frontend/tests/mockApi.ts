import { vi } from 'vitest'

interface MockResponse {
  status?: number
  json?: unknown
  // A server-sent event stream instead of JSON.
  stream?: ReadableStream<Uint8Array>
}

type Handler = (body: unknown) => MockResponse | Promise<MockResponse>

// Routes are keyed like 'POST /api/login'. An unlisted request fails the test.
export function mockApi(routes: Record<string, Handler>) {
  const all: Record<string, Handler> = {
    'GET /api/sanctum/csrf-cookie': () => {
      document.cookie = 'XSRF-TOKEN=test-token'
      return { status: 204 }
    },
    ...routes,
  }

  const fetchMock = vi.fn(async (input: string, init?: RequestInit) => {
    const key = `${init?.method ?? 'GET'} ${input}`
    const handler = all[key]
    if (!handler) throw new Error(`Unhandled request: ${key}`)

    const body =
      typeof init?.body === 'string' ? JSON.parse(init.body) : init?.body
    const { status = 200, json, stream } = await handler(body)
    if (stream)
      return new Response(stream, {
        status,
        headers: { 'Content-Type': 'text/event-stream' },
      })
    return new Response(status === 204 ? null : JSON.stringify(json ?? {}), {
      status,
      headers: { 'Content-Type': 'application/json' },
    })
  })

  vi.stubGlobal('fetch', fetchMock)
  return fetchMock
}

export const ada = {
  id: 1,
  name: 'Ada Admin',
  email: 'ada@example.com',
  role: 'admin',
}

export const bob = {
  id: 2,
  name: 'Bob Employee',
  email: 'bob@example.com',
  role: 'employee',
}

// A stream the test writes to: push() sends raw text, event() one server-sent event.
export function controlledStream() {
  const encoder = new TextEncoder()
  let controller!: ReadableStreamDefaultController<Uint8Array>
  const stream = new ReadableStream<Uint8Array>({
    start(c) {
      controller = c
    },
  })
  return {
    stream,
    push: (text: string) => controller.enqueue(encoder.encode(text)),
    event: (event: string, data: unknown) =>
      controller.enqueue(
        encoder.encode(`event: ${event}\ndata: ${JSON.stringify(data)}\n\n`),
      ),
    close: () => controller.close(),
  }
}
