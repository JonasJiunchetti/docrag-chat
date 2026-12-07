import type { FormEvent, KeyboardEvent } from 'react'

export const MAX_QUESTION_CHARS = 2000

interface Props {
  question: string
  onChange: (question: string) => void
  onAsk: () => void
  onStop: () => void
  streaming: boolean
}

export function QuestionForm({
  question,
  onChange,
  onAsk,
  onStop,
  streaming,
}: Props) {
  const submit = (e: FormEvent) => {
    e.preventDefault()
    if (!streaming && question.trim() !== '') onAsk()
  }

  // Enter sends; Shift+Enter starts a new line.
  const onKeyDown = (e: KeyboardEvent<HTMLTextAreaElement>) => {
    if (e.key === 'Enter' && !e.shiftKey && !e.nativeEvent.isComposing) {
      e.preventDefault()
      if (!streaming && question.trim() !== '') onAsk()
    }
  }

  return (
    <form className="question-form" onSubmit={submit}>
      <label>
        Your question
        <textarea
          value={question}
          onChange={(e) => onChange(e.target.value)}
          onKeyDown={onKeyDown}
          disabled={streaming}
          maxLength={MAX_QUESTION_CHARS}
          rows={3}
        />
      </label>
      <div className="actions">
        {streaming ? (
          <button type="button" onClick={onStop}>
            Stop
          </button>
        ) : (
          <button type="submit" disabled={question.trim() === ''}>
            Ask
          </button>
        )}
      </div>
    </form>
  )
}
