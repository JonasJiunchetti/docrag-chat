import { useCallback, useEffect, useState } from 'react'
import { ApiError, apiFetch } from '../../lib/api.ts'
import { formatBytes, statusLabel } from './format.ts'
import type { LibraryDocument } from './types.ts'
import { UploadControl } from './UploadControl.tsx'

export function DocumentsPage() {
  const [documents, setDocuments] = useState<LibraryDocument[] | null>(null)
  const [confirming, setConfirming] = useState<LibraryDocument | null>(null)
  const [failure, setFailure] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      const { data } = await apiFetch<{ data: LibraryDocument[] }>('/documents')
      setDocuments(data)
      setFailure(null)
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 401))
        setFailure('Could not load documents.')
    }
  }, [])

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load()
  }, [load])

  async function remove(document: LibraryDocument) {
    setFailure(null)
    try {
      await apiFetch(`/documents/${document.id}`, { method: 'DELETE' })
      setConfirming(null)
      await load()
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 401))
        setFailure('Could not delete the document. Try again.')
    }
  }

  return (
    <section>
      <h1>Documents</h1>
      <UploadControl onUploaded={() => void load()} />
      {failure && <p role="alert">{failure}</p>}
      {documents && documents.length === 0 && (
        <p>No documents yet. Upload the first one above.</p>
      )}
      {documents && documents.length > 0 && (
        <table>
          <thead>
            <tr>
              <th>Name</th>
              <th>Format</th>
              <th>Size</th>
              <th>Status</th>
              <th>Uploaded by</th>
              <th>Uploaded</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            {documents.map((d) => (
              <tr key={d.id}>
                <td>{d.original_name}</td>
                <td>{d.format.toUpperCase()}</td>
                <td>{formatBytes(d.size_bytes)}</td>
                <td>
                  <span className={`badge badge-${d.status}`}>
                    {statusLabel[d.status]}
                  </span>
                  {d.status === 'failed' && d.failure_reason && (
                    <div className="field-error">{d.failure_reason}</div>
                  )}
                </td>
                <td>{d.uploaded_by.name}</td>
                <td>{new Date(d.uploaded_at).toLocaleString()}</td>
                <td>
                  <button
                    type="button"
                    onClick={() => setConfirming(d)}
                    aria-label={`Delete ${d.original_name}`}
                  >
                    Delete
                  </button>
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {confirming && (
        <div role="alertdialog" aria-label="Confirm deletion">
          <p>
            Delete {confirming.original_name}? The file is removed permanently
            and can no longer be used in answers.
          </p>
          <div className="actions">
            <button type="button" onClick={() => void remove(confirming)}>
              Confirm delete
            </button>
            <button type="button" onClick={() => setConfirming(null)}>
              Cancel
            </button>
          </div>
        </div>
      )}
    </section>
  )
}
