import { useCallback, useEffect, useState } from 'react'
import { ApiError, apiFetch } from '../../lib/api.ts'
import type { Conversation, Page } from './types.ts'

const LOAD_FAILED = 'Could not load your conversations.'

function nextPageOf(page: Page<Conversation>): number | null {
  return page.meta.current_page < page.meta.last_page
    ? page.meta.current_page + 1
    : null
}

// The user's conversations, most recent activity first, one page at a time.
export function useConversations() {
  const [conversations, setConversations] = useState<Conversation[]>([])
  const [nextPage, setNextPage] = useState<number | null>(null)
  const [failure, setFailure] = useState<string | null>(null)

  // Reload the first page, e.g. after an answer moved a conversation to the top.
  const refresh = useCallback(async () => {
    try {
      const page = await apiFetch<Page<Conversation>>('/conversations')
      setConversations(page.data)
      setNextPage(nextPageOf(page))
      setFailure(null)
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 401)) setFailure(LOAD_FAILED)
    }
  }, [])

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void refresh()
  }, [refresh])

  const loadMore = async () => {
    if (nextPage === null) return
    try {
      const page = await apiFetch<Page<Conversation>>(
        `/conversations?page=${nextPage}`,
      )
      setConversations((shown) => [
        ...shown,
        ...page.data.filter((c) => !shown.some((s) => s.id === c.id)),
      ])
      setNextPage(nextPageOf(page))
      setFailure(null)
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 401)) setFailure(LOAD_FAILED)
    }
  }

  // Throws when the server refuses, so the caller can keep its confirmation open.
  const remove = async (conversation: Conversation) => {
    await apiFetch(`/conversations/${conversation.id}`, { method: 'DELETE' })
    setConversations((shown) => shown.filter((c) => c.id !== conversation.id))
  }

  return {
    conversations,
    hasMore: nextPage !== null,
    failure,
    refresh,
    loadMore,
    remove,
  }
}
