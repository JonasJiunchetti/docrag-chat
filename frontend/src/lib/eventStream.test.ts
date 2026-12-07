import { expect, it, vi } from 'vitest'
import { controlledStream, mockApi } from '../../tests/mockApi.ts'
import { ApiError } from './api.ts'
import { EventStreamParser, postEventStream } from './eventStream.ts'

it('parses events whose chunks end anywhere, even mid-line', () => {
  const parser = new EventStreamParser()

  expect(parser.push('event: del')).toEqual([])
  expect(parser.push('ta\ndata: {"text":"Hel')).toEqual([])
  expect(
    parser.push('lo"}\n\nevent: delta\ndata: {"text":" world"}\n'),
  ).toEqual([{ event: 'delta', data: { text: 'Hello' } }])
  expect(
    parser.push('\nevent: done\r\ndata: {"message":{"id":1}}\r\n\r\n'),
  ).toEqual([
    { event: 'delta', data: { text: ' world' } },
    { event: 'done', data: { message: { id: 1 } } },
  ])
})

it('ignores blocks without data and keeps non-JSON data as text', () => {
  const parser = new EventStreamParser()

  expect(parser.push(': keep-alive\n\nevent: note\ndata: plain\n\n')).toEqual([
    { event: 'note', data: 'plain' },
  ])
})

it('posts with the XSRF token and reports each event as it arrives', async () => {
  const sse = controlledStream()
  const fetchMock = mockApi({
    'POST /api/conversations/7/messages': () => ({ stream: sse.stream }),
  })
  const events: unknown[] = []

  const done = postEventStream(
    '/conversations/7/messages',
    { question: 'Hi?' },
    (e) => events.push(e),
  )
  await vi.waitFor(() => expect(fetchMock).toHaveBeenCalledTimes(2))
  sse.push('event: delta\ndata: {"text":"A"}\n\nevent: del')
  await vi.waitFor(() => expect(events).toHaveLength(1))
  sse.push('ta\ndata: {"text":"B"}\n\n')
  sse.close()
  await done

  expect(events).toEqual([
    { event: 'delta', data: { text: 'A' } },
    { event: 'delta', data: { text: 'B' } },
  ])
  const init = fetchMock.mock.calls[1][1] as RequestInit
  expect(init.headers).toMatchObject({ 'X-XSRF-TOKEN': 'test-token' })
  expect(init.body).toBe(JSON.stringify({ question: 'Hi?' }))
})

it('retries once with a fresh token after a 419', async () => {
  const sse = controlledStream()
  let calls = 0
  mockApi({
    'POST /api/conversations/7/messages': () => {
      calls++
      return calls === 1 ? { status: 419 } : { stream: sse.stream }
    },
  })
  sse.event('delta', { text: 'ok' })
  sse.close()
  const events: unknown[] = []

  await postEventStream('/conversations/7/messages', {}, (e) => events.push(e))

  expect(calls).toBe(2)
  expect(events).toHaveLength(1)
})

it('throws the JSON error of a response that is not a stream', async () => {
  mockApi({
    'POST /api/conversations/7/messages': () => ({
      status: 503,
      json: {
        message: 'The assistant is busy right now. Try again in a minute.',
      },
    }),
  })

  const failure = postEventStream('/conversations/7/messages', {}, () => {})

  await expect(failure).rejects.toBeInstanceOf(ApiError)
  await expect(failure).rejects.toMatchObject({
    status: 503,
    message: 'The assistant is busy right now. Try again in a minute.',
  })
})

it('stops reading and throws an AbortError when aborted', async () => {
  const sse = controlledStream()
  mockApi({
    'POST /api/conversations/7/messages': () => ({ stream: sse.stream }),
  })
  const abort = new AbortController()
  const events: unknown[] = []

  const reading = postEventStream(
    '/conversations/7/messages',
    {},
    (e) => events.push(e),
    abort.signal,
  )
  sse.event('delta', { text: 'A' })
  await vi.waitFor(() => expect(events).toHaveLength(1))
  abort.abort()

  await expect(reading).rejects.toMatchObject({ name: 'AbortError' })
})
