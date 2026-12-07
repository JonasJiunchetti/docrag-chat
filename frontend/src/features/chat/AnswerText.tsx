import Markdown, { type Components } from 'react-markdown'

interface Props {
  text: string
  // Turns [n] markers into links to source n of this answer; leave out while streaming.
  sourceId?: (number: number) => string
  onCite?: (number: number) => void
}

const MARKER = /\[(\d+)\](?!\()/g

// Markdown with raw HTML left as text (react-markdown never renders it).
export function AnswerText({ text, sourceId, onCite }: Props) {
  const markdown = sourceId
    ? text.replace(
        MARKER,
        (_, n: string) => `[\\[${n}\\]](#${sourceId(Number(n))})`,
      )
    : text

  const components: Components = {
    a: ({ href, children }) => {
      const cited = href?.match(/-(\d+)$/)
      if (sourceId && href?.startsWith('#') && cited) {
        const number = Number(cited[1])
        return (
          <a
            href={href}
            className="cite"
            aria-label={`Source ${number}`}
            onClick={() => onCite?.(number)}
          >
            {children}
          </a>
        )
      }
      return (
        <a href={href} target="_blank" rel="noreferrer">
          {children}
        </a>
      )
    },
  }

  return (
    <div className="answer">
      <Markdown components={components}>{markdown}</Markdown>
    </div>
  )
}
