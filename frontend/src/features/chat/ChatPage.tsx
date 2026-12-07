import { useEffect, useRef, useState } from 'react'
import { Link, useNavigate, useParams } from 'react-router'
import { apiFetch, ApiError } from '../../lib/api.ts'
import { postEventStream, type ServerEvent } from '../../lib/eventStream.ts'
import { ConversationList } from './ConversationList.tsx'
import { MessageList } from './MessageList.tsx'
import { QuestionForm } from './QuestionForm.tsx'
import { useConversations } from './useConversations.ts'
import type {
  ChatMessage,
  Conversation,
  ConversationWithMessages,
} from './types.ts'

const FAILED = 'Something went wrong while answering. Try again.'

interface Shown {
  conversationId: number | null
  messages: ChatMessage[]
}

// The conversation id in the route; anything that isn't one becomes 0, which never exists.
function conversationIdFrom(param: string | undefined): number | null {
  if (param === undefined) return null
  return /^[1-9]\d{0,15}$/.test(param) ? Number(param) : 0
}

export function ChatPage() {
  const params = useParams()
  const routeId = conversationIdFrom(params.id)
  const navigate = useNavigate()
  const list = useConversations()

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
  // The saved conversation being fetched, and whether it turned out not to exist.
  const [opening, setOpening] = useState<number | null>(routeId)
  const [missing, setMissing] = useState(false)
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
      setOpening(routeId)
      setMissing(false)
      setPending(null)
      setError(null)
      setNotice(null)
    }
  }

  // Reopen a saved conversation with its whole history.
  useEffect(() => {
    if (opening === null) return
    const abort = new AbortController()
    apiFetch<{ data: ConversationWithMessages }>(`/conversations/${opening}`, {
      signal: abort.signal,
    })
      .then(({ data }) => {
        if (abort.signal.aborted) return
        setShown({ conversationId: data.id, messages: data.messages })
        setOpening(null)
      })
      .catch((e: unknown) => {
        if (abort.signal.aborted) return
        if (e instanceof ApiError && e.status === 404) setMissing(true)
        else if (!(e instanceof ApiError && e.status === 401))
          setError('Could not load this conversation.')
        setOpening(null)
      })
    return () => abort.abort()
  }, [opening])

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
      // The conversation now has the latest activity: it moves to the top.
      void list.refresh()
    } else if (!abort.signal.aborted) {
      setError(failure ?? FAILED)
    }
  }

  const stop = () => controller.current?.abort()

  const remove = async (conversation: Conversation) => {
    await list.remove(conversation)
    if (conversation.id === shown.conversationId) void navigate('/')
  }

  const sidebar = (
    <ConversationList
      conversations={list.conversations}
      activeId={shown.conversationId}
      hasMore={list.hasMore}
      failure={list.failure}
      onLoadMore={() => void list.loadMore()}
      onDelete={remove}
    />
  )

  if (missing) {
    return (
      <div className="chat-layout">
        {sidebar}
        <div className="chat">
          <h1>Conversation not found</h1>
          <p>
            It may have been deleted.{' '}
            <Link to="/">Start a new conversation</Link>
          </p>
        </div>
      </div>
    )
  }

  return (
    <div className="chat-layout">
      {sidebar}
      <div className="chat">
        <h1>Chat</h1>
        {opening !== null && <p className="hint">Loading the conversation…</p>}
        {opening === null &&
          shown.messages.length === 0 &&
          pending === null && (
            <p className="hint">
              Ask a question about the company documents. Answers cite the
              passages they come from.
            </p>
          )}
        <MessageList messages={shown.messages} pending={pending} />
        {error && <p role="alert">{error}</p>}
        {notice && <p className="hint">{notice}</p>}
        {opening === null && (
          <QuestionForm
            question={question}
            onChange={setQuestion}
            onAsk={() => void ask()}
            onStop={stop}
            streaming={pending !== null}
          />
        )}
      </div>
    </div>
  )
}
