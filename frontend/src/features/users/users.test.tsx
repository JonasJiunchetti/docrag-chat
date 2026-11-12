import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { expect, it } from 'vitest'
import { ada, bob, mockApi } from '../../../tests/mockApi.ts'
import App from '../../App.tsx'
import { AuthProvider } from '../auth/AuthProvider.tsx'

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
const row = (u: object, deactivated_at: string | null = null) => ({
  ...u,
  deactivated_at,
})

it('shows the Users link and page to an admin', async () => {
  mockApi({
    ...asAdmin,
    'GET /api/users': () => ({
      json: { data: [row(ada), row(bob, '2026-10-01T00:00:00Z')] },
    }),
  })
  renderApp('/users')

  expect(
    await screen.findByRole('heading', { name: 'Users' }),
  ).toBeInTheDocument()
  expect(screen.getByRole('link', { name: 'Users' })).toBeInTheDocument()
  expect(await screen.findByText('bob@example.com')).toBeInTheDocument()
  expect(screen.getByText('Deactivated')).toBeInTheDocument()
  // An admin cannot deactivate themselves.
  expect(
    screen.queryByRole('button', { name: 'Deactivate Ada Admin' }),
  ).not.toBeInTheDocument()
})

it('hides the Users link from an employee and redirects the URL', async () => {
  mockApi(asEmployee)
  renderApp('/users')

  expect(
    await screen.findByRole('heading', { name: 'docrag-chat' }),
  ).toBeInTheDocument()
  expect(screen.queryByRole('link', { name: 'Users' })).not.toBeInTheDocument()
  expect(
    screen.queryByRole('heading', { name: 'Users' }),
  ).not.toBeInTheDocument()
})

it('shows a server validation error beside the email field', async () => {
  const user = userEvent.setup()
  mockApi({
    ...asAdmin,
    'GET /api/users': () => ({ json: { data: [row(ada)] } }),
    'POST /api/users': () => ({
      status: 422,
      json: {
        message: 'The email has already been taken.',
        errors: { email: ['The email has already been taken.'] },
      },
    }),
  })
  renderApp('/users')

  await user.click(await screen.findByRole('button', { name: 'New user' }))
  await user.type(screen.getByLabelText('Name'), 'Dup')
  await user.type(screen.getByLabelText('Email'), 'ada@example.com')
  await user.type(
    screen.getByLabelText('Temporary password'),
    'long-enough-pass',
  )
  await user.click(screen.getByRole('button', { name: 'Create user' }))

  const email = screen.getByLabelText(/^Email/)
  expect(
    await screen.findByText('The email has already been taken.'),
  ).toBeInTheDocument()
  expect(email).toHaveAccessibleDescription('The email has already been taken.')
})

it('creates a user and refreshes the list', async () => {
  const user = userEvent.setup()
  let users = [row(ada)]
  mockApi({
    ...asAdmin,
    'GET /api/users': () => ({ json: { data: users } }),
    'POST /api/users': (body) => {
      expect(body).toEqual({
        name: 'Bob Employee',
        email: 'bob@example.com',
        role: 'employee',
        password: 'long-enough-pass',
      })
      users = [...users, row(bob)]
      return { status: 201, json: { data: row(bob) } }
    },
  })
  renderApp('/users')

  await user.click(await screen.findByRole('button', { name: 'New user' }))
  await user.type(screen.getByLabelText('Name'), 'Bob Employee')
  await user.type(screen.getByLabelText('Email'), 'bob@example.com')
  await user.type(
    screen.getByLabelText('Temporary password'),
    'long-enough-pass',
  )
  await user.click(screen.getByRole('button', { name: 'Create user' }))

  expect(await screen.findByText('bob@example.com')).toBeInTheDocument()
  expect(screen.queryByLabelText('Temporary password')).not.toBeInTheDocument()
})

it('asks for confirmation before deactivating', async () => {
  const user = userEvent.setup()
  let calls = 0
  mockApi({
    ...asAdmin,
    'GET /api/users': () => ({
      json: {
        data: [row(ada), row(bob, calls ? '2026-10-20T00:00:00Z' : null)],
      },
    }),
    'POST /api/users/2/deactivate': () => {
      calls++
      return { json: { data: row(bob, '2026-10-20T00:00:00Z') } }
    },
  })
  renderApp('/users')

  await user.click(
    await screen.findByRole('button', { name: 'Deactivate Bob Employee' }),
  )
  expect(calls).toBe(0)
  const dialog = screen.getByRole('alertdialog')
  await user.click(
    within(dialog).getByRole('button', { name: 'Confirm deactivate' }),
  )

  await waitFor(() => expect(calls).toBe(1))
  expect(await screen.findByText('Deactivated')).toBeInTheDocument()
  expect(
    screen.getByRole('button', { name: 'Reactivate Bob Employee' }),
  ).toBeInTheDocument()
})

it('cancelling the confirmation leaves the user active', async () => {
  const user = userEvent.setup()
  mockApi({
    ...asAdmin,
    'GET /api/users': () => ({ json: { data: [row(ada), row(bob)] } }),
  })
  renderApp('/users')

  await user.click(
    await screen.findByRole('button', { name: 'Deactivate Bob Employee' }),
  )
  await user.click(screen.getByRole('button', { name: 'Cancel' }))

  expect(screen.queryByRole('alertdialog')).not.toBeInTheDocument()
})

it('resets a password and shows its validation error', async () => {
  const user = userEvent.setup()
  let attempt = 0
  mockApi({
    ...asAdmin,
    'GET /api/users': () => ({ json: { data: [row(ada), row(bob)] } }),
    'POST /api/users/2/reset-password': () =>
      ++attempt === 1
        ? {
            status: 422,
            json: {
              message: 'short',
              errors: {
                password: ['The password must be at least 12 characters.'],
              },
            },
          }
        : { status: 204 },
  })
  renderApp('/users')

  await user.click(
    await screen.findByRole('button', {
      name: 'Reset password for Bob Employee',
    }),
  )
  await user.type(screen.getByLabelText(/^New temporary password/), 'short')
  await user.click(screen.getByRole('button', { name: 'Reset password' }))
  expect(
    await screen.findByText('The password must be at least 12 characters.'),
  ).toBeInTheDocument()

  await user.type(
    screen.getByLabelText(/^New temporary password/),
    '-now-long-enough',
  )
  await user.click(screen.getByRole('button', { name: 'Reset password' }))
  await waitFor(() =>
    expect(
      screen.queryByLabelText('New temporary password'),
    ).not.toBeInTheDocument(),
  )
})
