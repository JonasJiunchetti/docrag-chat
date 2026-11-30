import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, expect, it, vi } from 'vitest'
import { ada, bob, mockApi } from '../../../tests/mockApi.ts'
import App from '../../App.tsx'
import { POLL_INTERVAL_MS } from './DocumentsPage.tsx'
import { AuthProvider } from '../auth/AuthProvider.tsx'
import type { LibraryDocument } from './types.ts'

function renderApp(path: string) {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <AuthProvider>
        <App />
      </AuthProvider>
    </MemoryRouter>,
  )
}

const asAdmin = { 'GET /api/me': () => ({ json: { data: ada } }) }
const asEmployee = { 'GET /api/me': () => ({ json: { data: bob } }) }

function doc(overrides: Partial<LibraryDocument> = {}): LibraryDocument {
  return {
    id: 1,
    original_name: 'Handbook.pdf',
    format: 'pdf',
    size_bytes: 2048,
    status: 'processing',
    failure_reason: null,
    uploaded_by: { id: ada.id, name: ada.name },
    uploaded_at: '2026-11-13T10:00:00Z',
    ...overrides,
  }
}

const aFile = () => new File(['hello'], 'notes.txt', { type: 'text/plain' })

it('shows the Documents link and page with each status to an admin', async () => {
  mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({
      json: {
        data: [
          doc({ id: 3, original_name: 'New.md', format: 'md' }),
          doc({ id: 2, original_name: 'Ok.docx', status: 'ready' }),
          doc({
            id: 1,
            original_name: 'Scan.pdf',
            status: 'failed',
            failure_reason: 'No text could be read from this file.',
            size_bytes: 3 * 1024 * 1024,
          }),
        ],
      },
    }),
  })
  renderApp('/documents')

  expect(
    await screen.findByRole('heading', { name: 'Documents' }),
  ).toBeInTheDocument()
  expect(screen.getByRole('link', { name: 'Documents' })).toBeInTheDocument()

  const rows = await screen.findAllByRole('row')
  expect(within(rows[1]).getByText('New.md')).toBeInTheDocument()
  expect(within(rows[1]).getByText('MD')).toBeInTheDocument()
  expect(within(rows[1]).getByText('Processing')).toBeInTheDocument()
  expect(within(rows[1]).getByText('Ada Admin')).toBeInTheDocument()
  expect(within(rows[2]).getByText('Ready')).toBeInTheDocument()
  expect(within(rows[3]).getByText('Failed')).toBeInTheDocument()
  expect(
    within(rows[3]).getByText('No text could be read from this file.'),
  ).toBeInTheDocument()
  expect(within(rows[3]).getByText('3.0 MB')).toBeInTheDocument()
})

it('hides the Documents link from an employee and redirects the URL', async () => {
  mockApi(asEmployee)
  renderApp('/documents')

  expect(
    await screen.findByRole('heading', { name: 'docrag-chat' }),
  ).toBeInTheDocument()
  expect(
    screen.queryByRole('link', { name: 'Documents' }),
  ).not.toBeInTheDocument()
  expect(
    screen.queryByRole('heading', { name: 'Documents' }),
  ).not.toBeInTheDocument()
})

it('uploads the chosen file as multipart and refreshes the list', async () => {
  const user = userEvent.setup()
  let listed: LibraryDocument[] = []
  let sent: unknown
  mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({ json: { data: listed } }),
    'POST /api/documents': (body) => {
      sent = body
      listed = [doc({ original_name: 'notes.txt', format: 'txt' })]
      return { status: 201, json: { data: listed[0] } }
    },
  })
  renderApp('/documents')

  expect(await screen.findByText(/No documents yet/)).toBeInTheDocument()
  await user.upload(screen.getByLabelText(/^Document/), aFile())
  await user.click(screen.getByRole('button', { name: 'Upload' }))

  expect(await screen.findByText('notes.txt')).toBeInTheDocument()
  expect(sent).toBeInstanceOf(FormData)
  expect((sent as FormData).get('file')).toBeInstanceOf(File)
})

it('shows a rejected upload beside the control and leaves the list unchanged', async () => {
  const user = userEvent.setup()
  const message = 'This file is already in the library: Handbook.pdf'
  mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({ json: { data: [doc()] } }),
    'POST /api/documents': () => ({
      status: 422,
      json: { message, errors: { file: [message] } },
    }),
  })
  renderApp('/documents')

  await screen.findByText('Handbook.pdf')
  await user.upload(screen.getByLabelText(/^Document/), aFile())
  await user.click(screen.getByRole('button', { name: 'Upload' }))

  expect(await screen.findByText(message)).toBeInTheDocument()
  expect(screen.getByLabelText(/^Document/)).toHaveAccessibleDescription(
    message,
  )
  expect(screen.getAllByRole('row')).toHaveLength(2)
})

it('shows a busy state and cannot submit twice while uploading', async () => {
  const user = userEvent.setup()
  let posts = 0
  let finish: () => void = () => undefined
  mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({ json: { data: [] } }),
    'POST /api/documents': () => {
      posts++
      return new Promise((resolve) => {
        finish = () => resolve({ status: 201, json: { data: doc() } })
      })
    },
  })
  renderApp('/documents')

  await user.upload(await screen.findByLabelText(/^Document/), aFile())
  await user.click(screen.getByRole('button', { name: 'Upload' }))

  const busy = await screen.findByRole('button', { name: 'Uploading…' })
  expect(busy).toBeDisabled()
  await user.click(busy)
  expect(posts).toBe(1)

  finish()
  expect(
    await screen.findByRole('button', { name: 'Upload' }),
  ).toBeInTheDocument()
})

it('deletes a document only after confirmation', async () => {
  const user = userEvent.setup()
  let listed = [doc()]
  let deletes = 0
  mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({ json: { data: listed } }),
    'DELETE /api/documents/1': () => {
      deletes++
      listed = []
      return { status: 204 }
    },
  })
  renderApp('/documents')

  await user.click(
    await screen.findByRole('button', { name: 'Delete Handbook.pdf' }),
  )
  const dialog = screen.getByRole('alertdialog', { name: 'Confirm deletion' })
  await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))

  expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
  expect(screen.getByText('Handbook.pdf')).toBeInTheDocument()
  expect(deletes).toBe(0)

  await user.click(screen.getByRole('button', { name: 'Delete Handbook.pdf' }))
  await user.click(screen.getByRole('button', { name: 'Confirm delete' }))

  await waitFor(() =>
    expect(screen.queryByText('Handbook.pdf')).not.toBeInTheDocument(),
  )
  expect(deletes).toBe(1)
})

afterEach(() => vi.useRealTimers())

it('refreshes the list while a document is processing and stops once none is', async () => {
  // Only the interval is faked, so findBy/waitFor keep working on real timers.
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
  let calls = 0
  const fetchMock = mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({
      json: {
        data: [doc({ status: ++calls < 2 ? 'processing' : 'ready' })],
      },
    }),
  })
  const listCalls = () =>
    fetchMock.mock.calls.filter(([url]) => url === '/api/documents').length
  renderApp('/documents')

  expect(await screen.findByText('Processing')).toBeInTheDocument()
  expect(listCalls()).toBe(1)

  await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS)
  expect(await screen.findByText('Ready')).toBeInTheDocument()
  expect(listCalls()).toBe(2)

  await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 3)
  expect(listCalls()).toBe(2)
})

it('stops polling when leaving the page', async () => {
  vi.useFakeTimers({ toFake: ['setInterval', 'clearInterval'] })
  const fetchMock = mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({ json: { data: [doc()] } }),
  })
  const view = renderApp('/documents')
  await screen.findByText('Processing')
  view.unmount()
  const before = fetchMock.mock.calls.length

  await vi.advanceTimersByTimeAsync(POLL_INTERVAL_MS * 3)
  expect(fetchMock.mock.calls.length).toBe(before)
})

it('tells the admin that document text goes to Gemini', async () => {
  mockApi({
    ...asAdmin,
    'GET /api/documents': () => ({ json: { data: [] } }),
  })
  renderApp('/documents')

  expect(await screen.findByText(/sent to Google Gemini/)).toBeInTheDocument()
})
