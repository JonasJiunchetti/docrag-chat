import { useCallback, useEffect, useState } from 'react'
import { ApiError, apiFetch } from '../../lib/api.ts'
import { useAuth } from '../auth/useAuth.ts'
import { ResetPasswordForm } from './ResetPasswordForm.tsx'
import type { ManagedUser } from './types.ts'
import { UserForm } from './UserForm.tsx'

type Panel =
  | null
  | { kind: 'create' }
  | { kind: 'edit'; user: ManagedUser }
  | { kind: 'reset'; user: ManagedUser }
  | { kind: 'deactivate'; user: ManagedUser }

export function UsersPage() {
  const { state } = useAuth()
  const selfId = state.status === 'authed' ? state.user.id : null
  const [users, setUsers] = useState<ManagedUser[] | null>(null)
  const [panel, setPanel] = useState<Panel>(null)
  const [failure, setFailure] = useState<string | null>(null)

  const load = useCallback(async () => {
    try {
      const { data } = await apiFetch<{ data: ManagedUser[] }>('/users')
      setUsers(data)
      setFailure(null)
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 401))
        setFailure('Could not load users.')
    }
  }, [])

  useEffect(() => {
    // eslint-disable-next-line react-hooks/set-state-in-effect
    void load()
  }, [load])

  async function afterSave() {
    setPanel(null)
    await load()
  }

  async function setActive(user: ManagedUser, active: boolean) {
    setFailure(null)
    try {
      await apiFetch(
        `/users/${user.id}/${active ? 'reactivate' : 'deactivate'}`,
        {
          method: 'POST',
        },
      )
      setPanel(null)
      await load()
    } catch (e) {
      if (!(e instanceof ApiError && e.status === 401))
        setFailure('Could not update the user. Try again.')
    }
  }

  return (
    <section>
      <h1>Users</h1>
      {failure && <p role="alert">{failure}</p>}
      {users && (
        <table>
          <thead>
            <tr>
              <th>Name</th>
              <th>Email</th>
              <th>Role</th>
              <th>Status</th>
              <th>Actions</th>
            </tr>
          </thead>
          <tbody>
            {users.map((u) => (
              <tr key={u.id}>
                <td>{u.name}</td>
                <td>{u.email}</td>
                <td>{u.role}</td>
                <td>{u.deactivated_at ? 'Deactivated' : 'Active'}</td>
                <td className="actions">
                  <button
                    type="button"
                    onClick={() => setPanel({ kind: 'edit', user: u })}
                    aria-label={`Edit ${u.name}`}
                  >
                    Edit
                  </button>
                  <button
                    type="button"
                    onClick={() => setPanel({ kind: 'reset', user: u })}
                    aria-label={`Reset password for ${u.name}`}
                  >
                    Reset password
                  </button>
                  {u.deactivated_at ? (
                    <button
                      type="button"
                      onClick={() => void setActive(u, true)}
                      aria-label={`Reactivate ${u.name}`}
                    >
                      Reactivate
                    </button>
                  ) : (
                    u.id !== selfId && (
                      <button
                        type="button"
                        onClick={() =>
                          setPanel({ kind: 'deactivate', user: u })
                        }
                        aria-label={`Deactivate ${u.name}`}
                      >
                        Deactivate
                      </button>
                    )
                  )}
                </td>
              </tr>
            ))}
          </tbody>
        </table>
      )}

      {panel === null && (
        <button type="button" onClick={() => setPanel({ kind: 'create' })}>
          New user
        </button>
      )}
      {panel?.kind === 'create' && (
        <UserForm
          onSaved={() => void afterSave()}
          onCancel={() => setPanel(null)}
        />
      )}
      {panel?.kind === 'edit' && (
        <UserForm
          key={panel.user.id}
          user={panel.user}
          roleLocked={panel.user.id === selfId}
          onSaved={() => void afterSave()}
          onCancel={() => setPanel(null)}
        />
      )}
      {panel?.kind === 'reset' && (
        <ResetPasswordForm
          key={panel.user.id}
          user={panel.user}
          onSaved={() => void afterSave()}
          onCancel={() => setPanel(null)}
        />
      )}
      {panel?.kind === 'deactivate' && (
        <div role="alertdialog" aria-label="Confirm deactivation">
          <p>
            Deactivate {panel.user.name}? They will be signed out and unable to
            log in until reactivated.
          </p>
          <div className="actions">
            <button
              type="button"
              onClick={() => void setActive(panel.user, false)}
            >
              Confirm deactivate
            </button>
            <button type="button" onClick={() => setPanel(null)}>
              Cancel
            </button>
          </div>
        </div>
      )}
    </section>
  )
}
