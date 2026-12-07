export interface Citation {
  number: number
  document_id: number | null
  document_name: string
  page: number | null
  content: string
}

export interface ChatMessage {
  id: number
  role: 'user' | 'assistant'
  content: string
  not_found: boolean
  created_at: string
  citations: Citation[]
}

export interface Conversation {
  id: number
  title: string
  last_message_at: string
  created_at: string
}

export interface ConversationWithMessages extends Conversation {
  messages: ChatMessage[]
}

// One page of a Laravel paginated resource collection.
export interface Page<T> {
  data: T[]
  meta: { current_page: number; last_page: number }
}
