export type DocumentStatus = 'processing' | 'ready' | 'failed'

export interface LibraryDocument {
  id: number
  original_name: string
  format: 'pdf' | 'docx' | 'txt' | 'md'
  size_bytes: number
  status: DocumentStatus
  failure_reason: string | null
  uploaded_by: { id: number; name: string }
  uploaded_at: string
}
