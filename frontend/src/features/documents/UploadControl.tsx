import { type FormEvent, useRef, useState } from 'react'
import { ApiError, apiFetch } from '../../lib/api.ts'
import { FieldError } from '../users/FieldError.tsx'

const ACCEPT = '.pdf,.docx,.txt,.md'

export function UploadControl({ onUploaded }: { onUploaded: () => void }) {
  const input = useRef<HTMLInputElement>(null)
  const [file, setFile] = useState<File | null>(null)
  const [busy, setBusy] = useState(false)
  const [error, setError] = useState<string[] | undefined>()

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (!file || busy) return
    setBusy(true)
    setError(undefined)
    const form = new FormData()
    form.append('file', file)
    try {
      await apiFetch('/documents', { method: 'POST', body: form })
      setFile(null)
      if (input.current) input.current.value = ''
      onUploaded()
    } catch (e) {
      if (e instanceof ApiError && e.status === 401) return
      if (e instanceof ApiError && e.status === 422 && e.errors.file)
        setError(e.errors.file)
      else if (e instanceof ApiError && e.status === 413)
        setError(['The file must not be larger than 20 MB.'])
      else setError(['The upload failed. Try again.'])
    } finally {
      setBusy(false)
    }
  }

  return (
    <form className="narrow" onSubmit={(e) => void submit(e)}>
      <label>
        Document (PDF, DOCX, TXT or Markdown, up to 20 MB)
        <input
          ref={input}
          type="file"
          name="file"
          accept={ACCEPT}
          disabled={busy}
          aria-invalid={error ? true : undefined}
          aria-describedby={error ? 'upload-error' : undefined}
          onChange={(e) => {
            setFile(e.target.files?.[0] ?? null)
            setError(undefined)
          }}
        />
      </label>
      <FieldError id="upload-error" messages={error} />
      <button type="submit" disabled={!file || busy} aria-busy={busy}>
        {busy ? 'Uploading…' : 'Upload'}
      </button>
    </form>
  )
}
