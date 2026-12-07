import { useEffect, useRef, useState } from 'react'
import { useNavigate, useParams } from 'react-router'
import { apiFetch, ApiError } from '../../lib/api.ts'
import { postEventStream, type ServerEvent } from '../../lib/eventStream.ts'
import { MessageList } from './MessageList.tsx'
import { QuestionForm } from './QuestionForm.tsx'
import type { ChatMessage, Conversation } from './types.ts'

const FAILED = 'Something went wrong while answering. Try again.'

interface Shown {
  conversationId: number | null
  messages: ChatMessage[]
}

export function ChatPage() {
  const params = useParams()
  const routeId = params.id ? Number(params.id) : null
  const navigate = useNavigate()

  const [shown, setShown] = useState<Shown>({
    conversationId: routeId,
    messages: [],
  })
  const [question, setQuestion] = useState('')
  const [pending, setPending] = useState<{
    question: string
    answer: string
  } | null>(null)
  const [error, setError] = useState<string | null>(null)
  const [notice, setNotice] = useState<string | null>(null)
  const controller = useRef<AbortController | null>(null)
  // The conversation the open stream belongs to.
  const streamingIn = useRef<number | null>(null)

  const [seenRoute, setSeenRoute] = useState(routeId)

  // Another conversation (or a new one) was opened: start from an empty page.
  // The route the page moves to after creating its own conversation is not one.
  if (routeId !== seenRoute) {
    setSeenRoute(routeId)
    if (routeId !== shown.conversationId) {
      setShown({ conversationId: routeId, messages: [] })
      setPending(null)
      setError(null)
      setNotice(null)
    }
  }

  // Leaving the page stops the stream; an unfinished answer isn't saved.
  useEffect(() => () => controller.current?.abort(), [])
  useEffect(() => {
    if (routeId !== streamingIn.current) controller.current?.abort()
  }, [routeId])

  const ask = async () => {
    const asked = question.trim()
    const abort = new AbortController()
    controller.current = abort
    setError(null)
    setNotice(null)
    setPending({ question: asked, answer: '' })

    let saved: ChatMessage | null = null
    let failure: string | null = null
    streamingIn.current = shown.conversationId
    try {
      let id = shown.conversationId
      if (id === null) {
        const { data } = await apiFetch<{ data: Conversation }>(
          '/conversations',
          { method: 'POST', body: { question: asked } },
        )
        id = data.id
        streamingIn.current = id
        setShown({ conversationId: id, messages: [] })
        void navigate(`/c/${id}`)
      }

      await postEventStream(
        `/conversations/${id}/messages`,
        { question: asked },
        (event: ServerEvent) => {
          const data = event.data as {
            text?: string
            message?: ChatMessage | string
          }
          if (event.event === 'delta' && typeof data.text === 'string') {
            const text = data.text
            setPending((p) => p && { ...p, answer: p.answer + text })
          } else if (
            event.event === 'done' &&
            typeof data.message === 'object'
          ) {
            saved = data.message
          } else if (event.event === 'error') {
            failure = typeof data.message === 'string' ? data.message : FAILED
          }
        },
        abort.signal,
      )
    } catch (e) {
      if (e instanceof DOMException && e.name === 'AbortError') {
        if (controller.current === abort) {
          setNotice('Stopped. That answer was not saved.')
        }
      } else {
        failure = e instanceof ApiError ? e.message : FAILED
      }
    }

    // A newer question or another conversation has taken over.
    if (controller.current !== abort) return
    controller.current = null
    streamingIn.current = null
    setPending(null)

    const answer = saved as ChatMessage | null
    if (answer) {
      const user: ChatMessage = {
        id: -answer.id,
        role: 'user',
        content: asked,
        not_found: false,
        created_at: answer.created_at,
        citations: [],
      }
      setShown((s) => ({ ...s, messages: [...s.messages, user, answer] }))
      setQuestion('')
    } else if (!abort.signal.aborted) {
      setError(failure ?? FAILED)
    }
  }

  const stop = () => controller.current?.abort()

  return (
    <div className="chat">
      <div className="chat-heading">
        <h1>Chat</h1>
        {(shown.conversationId !== null || shown.messages.length > 0) && (
          <button type="button" onClick={() => void navigate('/')}>
            New conversation
          </button>
        )}
      </div>
      {shown.messages.length === 0 && pending === null && (
        <p className="hint">
          Ask a question about the company documents. Answers cite the passages
          they come from.
        </p>
      )}
      <MessageList messages={shown.messages} pending={pending} />
      {error && <p role="alert">{error}</p>}
      {notice && <p className="hint">{notice}</p>}
      <QuestionForm
        question={question}
        onChange={setQuestion}
        onAsk={() => void ask()}
        onStop={stop}
        streaming={pending !== null}
      />
    </div>
  )
}
