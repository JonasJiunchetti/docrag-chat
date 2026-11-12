import { useState, type FormEvent } from 'react'
import { ApiError, apiFetch } from '../../lib/api.ts'
import { FieldError } from './FieldError.tsx'
import type { ManagedUser } from './types.ts'

interface Props {
  // Present when editing; absent when creating.
  user?: ManagedUser
  // The signed-in admin cannot change their own role.
  roleLocked?: boolean
  onSaved: () => void
  onCancel: () => void
}

export function UserForm({ user, roleLocked, onSaved, onCancel }: Props) {
  const [values, setValues] = useState({
    name: user?.name ?? '',
    email: user?.email ?? '',
    role: user?.role ?? 'employee',
    password: '',
  })
  const [errors, setErrors] = useState<Record<string, string[]>>({})
  const [failure, setFailure] = useState<string | null>(null)

  async function onSubmit(event: FormEvent) {
    event.preventDefault()
    setErrors({})
    setFailure(null)
    try {
      if (user) {
        const { name, email, role } = values
        await apiFetch(`/users/${user.id}`, {
          method: 'PATCH',
          body: { name, email, role },
        })
      } else {
        await apiFetch('/users', { method: 'POST', body: values })
      }
      onSaved()
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) setErrors(e.errors)
      else if (!(e instanceof ApiError && e.status === 401))
        setFailure('Could not save the user. Try again.')
    }
  }

  const describe = (name: string) => ({
    'aria-invalid': errors[name] ? true : undefined,
    'aria-describedby': errors[name] ? `${name}-error` : undefined,
  })

  return (
    <form onSubmit={onSubmit} className="narrow">
      <h2>{user ? `Edit ${user.name}` : 'New user'}</h2>
      <label>
        Name
        <input
          value={values.name}
          onChange={(e) => setValues({ ...values, name: e.target.value })}
          required
          {...describe('name')}
        />
        <FieldError id="name-error" messages={errors.name} />
      </label>
      <label>
        Email
        <input
          type="email"
          value={values.email}
          onChange={(e) => setValues({ ...values, email: e.target.value })}
          required
          {...describe('email')}
        />
        <FieldError id="email-error" messages={errors.email} />
      </label>
      <label>
        Role
        <select
          value={values.role}
          disabled={roleLocked}
          onChange={(e) =>
            setValues({
              ...values,
              role: e.target.value as ManagedUser['role'],
            })
          }
          {...describe('role')}
        >
          <option value="employee">Employee</option>
          <option value="admin">Admin</option>
        </select>
        <FieldError id="role-error" messages={errors.role} />
      </label>
      {!user && (
        <label>
          Temporary password
          <input
            type="password"
            autoComplete="new-password"
            value={values.password}
            onChange={(e) => setValues({ ...values, password: e.target.value })}
            required
            {...describe('password')}
          />
          <FieldError id="password-error" messages={errors.password} />
        </label>
      )}
      {failure && <p role="alert">{failure}</p>}
      <div className="actions">
        <button type="submit">{user ? 'Save' : 'Create user'}</button>
        <button type="button" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  )
}
