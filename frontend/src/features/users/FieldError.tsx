export function FieldError({
  id,
  messages,
}: {
  id: string
  messages?: string[]
}) {
  if (!messages) return null
  return (
    <span id={id} className="field-error">
      {messages[0]}
    </span>
  )
}
