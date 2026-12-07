import { apiRequest, errorFrom } from './api.ts'

export interface ServerEvent {
  event: string
  data: unknown
}

// Splits a server-sent event stream into events. Chunks can end anywhere, even mid-line.
export class EventStreamParser {
  private buffer = ''

  push(chunk: string): ServerEvent[] {
    this.buffer += chunk.replace(/\r\n?/g, '\n')
    const events: ServerEvent[] = []
    let end = this.buffer.indexOf('\n\n')
    while (end !== -1) {
      const block = this.buffer.slice(0, end)
      this.buffer = this.buffer.slice(end + 2)
      const event = parseBlock(block)
      if (event) events.push(event)
      end = this.buffer.indexOf('\n\n')
    }
    return events
  }
}

function parseBlock(block: string): ServerEvent | null {
  let event = 'message'
  const data: string[] = []
  for (const line of block.split('\n')) {
    if (line.startsWith('event:')) event = line.slice(6).trim()
    else if (line.startsWith('data:'))
      data.push(line.slice(5).replace(/^ /, ''))
  }
  if (data.length === 0) return null

  const text = data.join('\n')
  try {
    return { event, data: JSON.parse(text) as unknown }
  } catch {
    return { event, data: text }
  }
}

// POSTs to the API and calls onEvent for each server-sent event until the stream ends.
// A response that is not a stream (422, 429, 503…) throws its ApiError before any event.
// Aborting the signal stops reading and throws an AbortError.
export async function postEventStream(
  path: string,
  body: unknown,
  onEvent: (event: ServerEvent) => void,
  signal?: AbortSignal,
): Promise<void> {
  const response = await apiRequest(path, { method: 'POST', body, signal })
  if (!response.ok) throw await errorFrom(response)
  if (!response.body) throw new Error('The response has no body.')

  const reader = response.body.getReader()
  const stop = () => void reader.cancel().catch(() => undefined)
  signal?.addEventListener('abort', stop)

  const decoder = new TextDecoder()
  const parser = new EventStreamParser()
  try {
    for (;;) {
      const { done, value } = await reader.read()
      if (signal?.aborted) break
      if (done) break
      for (const event of parser.push(decoder.decode(value, { stream: true })))
        onEvent(event)
    }
  } finally {
    signal?.removeEventListener('abort', stop)
  }

  if (signal?.aborted)
    throw new DOMException('The stream was stopped.', 'AbortError')
}
