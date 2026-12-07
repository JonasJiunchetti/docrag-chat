import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router'
import { expect, it } from 'vitest'
import { bob, controlledStream, mockApi } from '../../../tests/mockApi.ts'
import App from '../../App.tsx'
import { AuthProvider } from '../auth/AuthProvider.tsx'
import type { ChatMessage, Citation } from './types.ts'

function Location() {
  return <p data-testid="location">{useLocation().pathname}</p>
}

function renderApp(path = '/') {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <AuthProvider>
        <App />
        <Location />
      </AuthProvider>
    </MemoryRouter>,
  )
}

const asEmployee = { 'GET /api/me': () => ({ json: { data: bob } }) }

const conversation = {
  'POST /api/conversations': () => ({
    status: 201,
    json: {
      data: {
        id: 7,
        title: 'How many vacation days?',
        last_message_at: '2026-12-03T10:00:00Z',
        created_at: '2026-12-03T10:00:00Z',
      },
    },
  }),
}

function citation(overrides: Partial<Citation> = {}): Citation {
  return {
    number: 1,
    document_id: 3,
    document_name: 'Handbook.pdf',
    page: 4,
    content: 'Employees get 25 vacation days a year.',
    ...overrides,
  }
}

function answer(overrides: Partial<ChatMessage> = {}): ChatMessage {
  return {
    id: 12,
    role: 'assistant',
    content: 'You get 25 days a year [1].',
    not_found: false,
    created_at: '2026-12-03T10:00:05Z',
    citations: [citation()],
    ...overrides,
  }
}

async function askQuestion(text = 'How many vacation days?') {
  const user = userEvent.setup()
  renderApp()
  await user.type(await screen.findByLabelText('Your question'), text)
  await user.click(screen.getByRole('button', { name: 'Ask' }))
  return user
}

it('streams the answer in, links its citations and opens the cited passage', async () => {
  const sse = controlledStream()
  const fetchMock = mockApi({
    ...asEmployee,
    ...conversation,
    'POST /api/conversations/7/messages': () => ({ stream: sse.stream }),
  })

  const user = await askQuestion()

  expect(
    await screen.findByText('Searching the documents…'),
  ).toBeInTheDocument()
  expect(screen.getByLabelText('Your question')).toBeDisabled()
  await waitFor(() =>
    expect(screen.getByTestId('location')).toHaveTextContent('/c/7'),
  )

  sse.event('delta', { text: 'You get ' })
  expect(await screen.findByText('You get')).toBeInTheDocument()
  sse.event('delta', { text: '25 days a year [1].' })
  expect(await screen.findByText(/25 days a year/)).toBeInTheDocument()

  sse.event('done', { message: answer() })
  sse.close()

  const cite = await screen.findByRole('link', { name: 'Source 1' })
  expect(cite).toHaveAttribute('href', '#source-12-1')
  const sources = screen.getByRole('region', { name: 'Sources' })
  expect(within(sources).getByText(/Handbook\.pdf, page 4/)).toBeInTheDocument()
  const passage = within(sources).getByText(
    'Employees get 25 vacation days a year.',
  )
  expect(passage.closest('details')).not.toHaveAttribute('open')

  await user.click(cite)
  expect(passage.closest('details')).toHaveAttribute('open')

  const question = screen.getByLabelText('Your question')
  expect(question).toBeEnabled()
  expect(question).toHaveValue('')
  const sent = fetchMock.mock.calls.find(
    ([url]) => url === '/api/conversations/7/messages',
  )
  expect(sent?.[1]?.body).toBe(
    JSON.stringify({ question: 'How many vacation days?' }),
  )
})

it('marks answers that the documents do not cover', async () => {
  const sse = controlledStream()
  mockApi({
    ...asEmployee,
    ...conversation,
    'POST /api/conversations/7/messages': () => ({ stream: sse.stream }),
  })
  sse.event('done', {
    message: answer({
      content: "The documents don't say.",
      not_found: true,
      citations: [],
    }),
  })
  sse.close()

  await askQuestion()

  expect(
    await screen.findByText('Not found in the documents'),
  ).toBeInTheDocument()
  expect(screen.queryByRole('region', { name: 'Sources' })).toBeNull()
})

it('says when a cited document was removed', async () => {
  const sse = controlledStream()
  mockApi({
    ...asEmployee,
    ...conversation,
    'POST /api/conversations/7/messages': () => ({ stream: sse.stream }),
  })
  sse.event('done', {
    message: answer({
      citations: [citation({ document_id: null, page: null })],
    }),
  })
  sse.close()

  await askQuestion()

  const sources = await screen.findByRole('region', { name: 'Sources' })
  expect(within(sources).getByText(/\(document removed\)/)).toBeInTheDocument()
  expect(within(sources).queryByText(/page/)).toBeNull()
})

it('shows an error that arrives mid-stream and keeps the question', async () => {
  const sse = controlledStream()
  mockApi({
    ...asEmployee,
    ...conversation,
    'POST /api/conversations/7/messages': () => ({ stream: sse.stream }),
  })
  sse.event('delta', { text: 'Partial' })
  sse.event('error', {
    message: 'The assistant is busy right now. Try again in a minute.',
  })
  sse.close()

  await askQuestion()

  expect(await screen.findByRole('alert')).toHaveTextContent(
    'The assistant is busy right now. Try again in a minute.',
  )
  const question = screen.getByLabelText('Your question')
  expect(question).toBeEnabled()
  expect(question).toHaveValue('How many vacation days?')
  expect(screen.queryByText('Partial')).toBeNull()
})

it('shows the error of a refused question and keeps it', async () => {
  mockApi({
    ...asEmployee,
    ...conversation,
    'POST /api/conversations/7/messages': () => ({
      status: 429,
      json: { message: "You're asking too fast. Wait a moment and try again." },
    }),
  })

  await askQuestion()

  expect(await screen.findByRole('alert')).toHaveTextContent(
    "You're asking too fast. Wait a moment and try again.",
  )
  expect(screen.getByLabelText('Your question')).toHaveValue(
    'How many vacation days?',
  )
})

it('stops a streaming answer without saving it', async () => {
  const sse = controlledStream()
  mockApi({
    ...asEmployee,
    ...conversation,
    'POST /api/conversations/7/messages': () => ({ stream: sse.stream }),
  })
  sse.event('delta', { text: 'Half an answer' })

  const user = await askQuestion()
  expect(await screen.findByText('Half an answer')).toBeInTheDocument()

  await user.click(screen.getByRole('button', { name: 'Stop' }))

  expect(
    await screen.findByText('Stopped. That answer was not saved.'),
  ).toBeInTheDocument()
  expect(screen.queryByText('Half an answer')).toBeNull()
  expect(screen.queryByRole('alert')).toBeNull()
  const question = screen.getByLabelText('Your question')
  expect(question).toBeEnabled()
  expect(question).toHaveValue('How many vacation days?')
})

it('sends a follow-up to the same conversation', async () => {
  let asked = 0
  const created: string[] = []
  mockApi({
    ...asEmployee,
    'POST /api/conversations': (body) => {
      created.push((body as { question: string }).question)
      return conversation['POST /api/conversations']()
    },
    'POST /api/conversations/7/messages': () => {
      asked++
      const sse = controlledStream()
      sse.event('done', {
        message: answer({ id: 10 + asked * 2, content: `Answer ${asked}` }),
      })
      sse.close()
      return { stream: sse.stream }
    },
  })

  const user = await askQuestion('First?')
  expect(await screen.findByText('Answer 1')).toBeInTheDocument()
  await user.type(screen.getByLabelText('Your question'), 'Second?{Enter}')

  expect(await screen.findByText('Answer 2')).toBeInTheDocument()
  expect(screen.getByText('First?')).toBeInTheDocument()
  expect(created).toEqual(['First?'])
  expect(asked).toBe(2)
})
