import type { Citation } from './types.ts'

interface Props {
  citations: Citation[]
  sourceId: (number: number) => string
  open: number | null
  onToggle: (number: number, open: boolean) => void
}

export function SourceList({ citations, sourceId, open, onToggle }: Props) {
  if (citations.length === 0) return null

  return (
    <section className="sources" aria-label="Sources">
      <h3>Sources</h3>
      <ol>
        {citations.map((citation) => (
          <li key={citation.number}>
            <details
              id={sourceId(citation.number)}
              open={open === citation.number}
              onToggle={(e) => onToggle(citation.number, e.currentTarget.open)}
            >
              <summary>
                <span className="source-number">{citation.number}</span>{' '}
                {citation.document_name}
                {citation.page !== null && `, page ${citation.page}`}
                {citation.document_id === null && (
                  <span className="hint"> (document removed)</span>
                )}
              </summary>
              <blockquote>{citation.content}</blockquote>
            </details>
          </li>
        ))}
      </ol>
    </section>
  )
}
