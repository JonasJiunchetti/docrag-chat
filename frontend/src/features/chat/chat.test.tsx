import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, useLocation } from 'react-router'
import { expect, it } from 'vitest'
import { bob, controlledStream, mockApi } from '../../../tests/mockApi.ts'
import App from '../../App.tsx'
import { AuthProvider } from '../auth/AuthProvider.tsx'
import type { ChatMessage, Citation, Conversation } from './types.ts'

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

function summary(id: number, title: string): Conversation {
  return {
    id,
    title,
    last_message_at: '2026-12-03T10:00:00Z',
    created_at: '2026-12-03T09:00:00Z',
  }
}

function page(conversations: Conversation[], current = 1, last = 1) {
  return {
    json: {
      data: conversations,
      meta: { current_page: current, last_page: last },
    },
  }
}

const asEmployee = {
  'GET /api/me': () => ({ json: { data: bob } }),
  'GET /api/conversations': () => page([]),
}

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

function history(id: number, title: string, messages: ChatMessage[]) {
  return { json: { data: { ...summary(id, title), messages } } }
}

function question(id: number, content: string): ChatMessage {
  return {
    id,
    role: 'user',
    content,
    not_found: false,
    created_at: '2026-12-03T10:00:00Z',
    citations: [],
  }
}

const savedHistory = [
  question(1, 'How many vacation days?'),
  answer({ id: 2 }),
  question(3, 'And parking?'),
  answer({
    id: 4,
    content: "The documents don't say.",
    not_found: true,
    citations: [],
  }),
]

it('lists past conversations and reopens one with its sources', async () => {
  mockApi({
    ...asEmployee,
    'GET /api/conversations': () =>
      page([summary(8, 'Parking rules'), summary(7, 'Vacation days')]),
    'GET /api/conversations/7': () => history(7, 'Vacation days', savedHistory),
  })
  const user = userEvent.setup()
  renderApp()

  const list = await screen.findByRole('complementary', {
    name: 'Conversations',
  })
  await waitFor(() =>
    expect(
      within(list)
        .getAllByRole('link')
        .map((l) => l.textContent),
    ).toEqual(['Parking rules', 'Vacation days']),
  )
  expect(
    within(list).getByRole('button', { name: 'New conversation' }),
  ).toBeInTheDocument()

  await user.click(within(list).getByRole('link', { name: 'Vacation days' }))

  expect(screen.getByTestId('location')).toHaveTextContent('/c/7')
  expect(await screen.findByText('How many vacation days?')).toBeInTheDocument()
  expect(screen.getByText('And parking?')).toBeInTheDocument()
  expect(screen.getByText('Not found in the documents')).toBeInTheDocument()
  const sources = screen.getByRole('region', { name: 'Sources' })
  expect(within(sources).getByText(/Handbook\.pdf, page 4/)).toBeInTheDocument()
  expect(screen.getByRole('link', { name: 'Source 1' })).toHaveAttribute(
    'href',
    '#source-2-1',
  )
  expect(
    within(list).getByRole('link', { name: 'Vacation days' }),
  ).toHaveAttribute('aria-current', 'page')
})

it('continues a reopened conversation and moves it to the top of the list', async () => {
  let listed = 0
  mockApi({
    ...asEmployee,
    'GET /api/conversations': () => {
      listed++
      return listed === 1
        ? page([summary(8, 'Parking rules'), summary(7, 'Vacation days')])
        : page([summary(7, 'Vacation days'), summary(8, 'Parking rules')])
    },
    'GET /api/conversations/7': () => history(7, 'Vacation days', savedHistory),
    'POST /api/conversations/7/messages': () => {
      const sse = controlledStream()
      sse.event('done', {
        message: answer({ id: 6, content: 'Ask HR for a permit.' }),
      })
      sse.close()
      return { stream: sse.stream }
    },
  })
  const user = userEvent.setup()
  renderApp('/c/7')

  expect(await screen.findByText('And parking?')).toBeInTheDocument()
  await user.type(
    screen.getByLabelText('Your question'),
    'Who gives the permit?{Enter}',
  )

  expect(await screen.findByText('Ask HR for a permit.')).toBeInTheDocument()
  expect(screen.getByText('How many vacation days?')).toBeInTheDocument()
  const list = screen.getByRole('complementary', { name: 'Conversations' })
  await waitFor(() =>
    expect(
      within(list)
        .getAllByRole('link')
        .map((l) => l.textContent),
    ).toEqual(['Vacation days', 'Parking rules']),
  )
  expect(listed).toBe(2)
})

it('deletes the open conversation after confirmation and starts a new one', async () => {
  const deleted: string[] = []
  mockApi({
    ...asEmployee,
    'GET /api/conversations': () =>
      page([summary(8, 'Parking rules'), summary(7, 'Vacation days')]),
    'GET /api/conversations/7': () => history(7, 'Vacation days', savedHistory),
    'DELETE /api/conversations/7': () => {
      deleted.push('7')
      return { status: 204 }
    },
  })
  const user = userEvent.setup()
  renderApp('/c/7')
  expect(await screen.findByText('And parking?')).toBeInTheDocument()
  const list = screen.getByRole('complementary', { name: 'Conversations' })

  await user.click(
    within(list).getByRole('button', { name: 'Delete Vacation days' }),
  )
  const dialog = screen.getByRole('alertdialog', { name: 'Confirm deletion' })
  await user.click(within(dialog).getByRole('button', { name: 'Cancel' }))
  expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
  expect(deleted).toEqual([])

  await user.click(
    within(list).getByRole('button', { name: 'Delete Vacation days' }),
  )
  await user.click(screen.getByRole('button', { name: 'Confirm delete' }))

  await waitFor(() =>
    expect(screen.getByTestId('location')).toHaveTextContent(/^\/$/),
  )
  expect(deleted).toEqual(['7'])
  expect(within(list).queryByText('Vacation days')).toBeNull()
  expect(within(list).getByText('Parking rules')).toBeInTheDocument()
  expect(screen.queryByText('And parking?')).toBeNull()
  expect(screen.getByText(/Ask a question about the company/)).toBeVisible()
  expect(screen.getByLabelText('Your question')).toHaveValue('')
})

it('keeps the open conversation when another one is deleted', async () => {
  mockApi({
    ...asEmployee,
    'GET /api/conversations': () =>
      page([summary(8, 'Parking rules'), summary(7, 'Vacation days')]),
    'GET /api/conversations/7': () => history(7, 'Vacation days', savedHistory),
    'DELETE /api/conversations/8': () => ({ status: 204 }),
  })
  const user = userEvent.setup()
  renderApp('/c/7')
  expect(await screen.findByText('And parking?')).toBeInTheDocument()

  await user.click(
    await screen.findByRole('button', { name: 'Delete Parking rules' }),
  )
  await user.click(screen.getByRole('button', { name: 'Confirm delete' }))

  await waitFor(() => expect(screen.queryByText('Parking rules')).toBeNull())
  expect(screen.getByTestId('location')).toHaveTextContent('/c/7')
  expect(screen.getByText('And parking?')).toBeInTheDocument()
})

it('says when a conversation does not exist', async () => {
  mockApi({
    ...asEmployee,
    'GET /api/conversations/99': () => ({
      status: 404,
      json: { message: 'Not Found' },
    }),
  })
  const user = userEvent.setup()
  renderApp('/c/99')

  expect(
    await screen.findByRole('heading', { name: 'Conversation not found' }),
  ).toBeInTheDocument()
  expect(screen.queryByLabelText('Your question')).toBeNull()

  await user.click(
    screen.getByRole('link', { name: 'Start a new conversation' }),
  )
  expect(screen.getByTestId('location')).toHaveTextContent(/^\/$/)
  expect(await screen.findByLabelText('Your question')).toBeInTheDocument()
})

it('treats a malformed conversation id as not found', async () => {
  mockApi({
    ...asEmployee,
    'GET /api/conversations/0': () => ({
      status: 404,
      json: { message: 'Not Found' },
    }),
  })
  renderApp('/c/abc')

  expect(
    await screen.findByRole('heading', { name: 'Conversation not found' }),
  ).toBeInTheDocument()
})

it('shows older conversations on request', async () => {
  mockApi({
    ...asEmployee,
    'GET /api/conversations': () => page([summary(9, 'Newest')], 1, 2),
    'GET /api/conversations?page=2': () => page([summary(3, 'Oldest')], 2, 2),
  })
  const user = userEvent.setup()
  renderApp()

  await user.click(await screen.findByRole('button', { name: 'Show older' }))

  const list = screen.getByRole('complementary', { name: 'Conversations' })
  await waitFor(() =>
    expect(
      within(list)
        .getAllByRole('link')
        .map((l) => l.textContent),
    ).toEqual(['Newest', 'Oldest']),
  )
  expect(screen.queryByRole('button', { name: 'Show older' })).toBeNull()
})
