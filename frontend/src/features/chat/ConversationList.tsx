import { useState } from 'react'
import { Link, useNavigate } from 'react-router'
import { ApiError } from '../../lib/api.ts'
import type { Conversation } from './types.ts'

interface Props {
  conversations: Conversation[]
  activeId: number | null
  hasMore: boolean
  failure: string | null
  onLoadMore: () => void
  onDelete: (conversation: Conversation) => Promise<void>
}

export function ConversationList({
  conversations,
  activeId,
  hasMore,
  failure,
  onLoadMore,
  onDelete,
}: Props) {
  const navigate = useNavigate()
  const [confirming, setConfirming] = useState<Conversation | null>(null)
  const [deleteFailure, setDeleteFailure] = useState<string | null>(null)

  async function remove(conversation: Conversation) {
    setDeleteFailure(null)
    try {
      await onDelete(conversation)
      setConfirming(null)
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 401))
        setDeleteFailure('Could not delete the conversation. Try again.')
    }
  }

  return (
    <aside className="conversations" aria-label="Conversations">
      <button type="button" onClick={() => void navigate('/')}>
        New conversation
      </button>
      {failure && <p role="alert">{failure}</p>}
      {conversations.length === 0 && !failure && (
        <p className="hint">Your conversations will appear here.</p>
      )}
      <ul>
        {conversations.map((c) => (
          <li key={c.id}>
            <Link
              to={`/c/${c.id}`}
              aria-current={c.id === activeId ? 'page' : undefined}
            >
              {c.title}
            </Link>
            <button
              type="button"
              className="delete"
              aria-label={`Delete ${c.title}`}
              title="Delete"
              onClick={() => {
                setDeleteFailure(null)
                setConfirming(c)
              }}
            >
              ×
            </button>
          </li>
        ))}
      </ul>
      {hasMore && (
        <button type="button" onClick={onLoadMore}>
          Show older
        </button>
      )}
      {confirming && (
        <div role="alertdialog" aria-label="Confirm deletion">
          <p>
            Delete “{confirming.title}”? It is removed permanently and can’t be
            restored.
          </p>
          {deleteFailure && <p role="alert">{deleteFailure}</p>}
          <button type="button" onClick={() => void remove(confirming)}>
            Confirm delete
          </button>
          <button type="button" onClick={() => setConfirming(null)}>
            Cancel
          </button>
        </div>
      )}
    </aside>
  )
}
