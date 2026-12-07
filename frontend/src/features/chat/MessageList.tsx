import { useState } from 'react'
import { AnswerText } from './AnswerText.tsx'
import { SourceList } from './SourceList.tsx'
import type { ChatMessage } from './types.ts'

interface Props {
  messages: ChatMessage[]
  // The question being answered and the answer so far, while a stream is open.
  pending: { question: string; answer: string } | null
}

export function MessageList({ messages, pending }: Props) {
  return (
    <ol className="messages" aria-label="Conversation">
      {messages.map((message) =>
        message.role === 'user' ? (
          <Question key={message.id} text={message.content} />
        ) : (
          <Answer key={message.id} message={message} />
        ),
      )}
      {pending && (
        <>
          <Question text={pending.question} />
          <li className="message assistant" aria-busy="true">
            {pending.answer === '' ? (
              <p className="hint">Searching the documents…</p>
            ) : (
              <AnswerText text={pending.answer} />
            )}
          </li>
        </>
      )}
    </ol>
  )
}

function Question({ text }: { text: string }) {
  return (
    <li className="message user">
      <p>{text}</p>
    </li>
  )
}

function Answer({ message }: { message: ChatMessage }) {
  const [open, setOpen] = useState<number | null>(null)
  const sourceId = (number: number) => `source-${message.id}-${number}`

  return (
    <li className="message assistant">
      {message.not_found && (
        <p className="badge badge-processing">Not found in the documents</p>
      )}
      <AnswerText text={message.content} sourceId={sourceId} onCite={setOpen} />
      <SourceList
        citations={message.citations}
        sourceId={sourceId}
        open={open}
        onToggle={(number, isOpen) =>
          setOpen(isOpen ? number : open === number ? null : open)
        }
      />
    </li>
  )
}
