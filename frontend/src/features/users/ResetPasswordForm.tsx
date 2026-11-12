import { useState, type FormEvent } from 'react'
import { ApiError, apiFetch } from '../../lib/api.ts'
import { FieldError } from './FieldError.tsx'
import type { ManagedUser } from './types.ts'

interface Props {
  user: ManagedUser
  onSaved: () => void
  onCancel: () => void
}

export function ResetPasswordForm({ user, onSaved, onCancel }: Props) {
  const [password, setPassword] = useState('')
  const [errors, setErrors] = useState<Record<string, string[]>>({})
  const [failure, setFailure] = useState<string | null>(null)

  async function onSubmit(event: FormEvent) {
    event.preventDefault()
    setErrors({})
    setFailure(null)
    try {
      await apiFetch(`/users/${user.id}/reset-password`, {
        method: 'POST',
        body: { password },
      })
      onSaved()
    } catch (e) {
      if (e instanceof ApiError && e.status === 422) setErrors(e.errors)
      else if (!(e instanceof ApiError && e.status === 401))
        setFailure('Could not reset the password. Try again.')
    }
  }

  return (
    <form onSubmit={onSubmit} className="narrow">
      <h2>Reset password for {user.name}</h2>
      <label>
        New temporary password
        <input
          type="password"
          autoComplete="new-password"
          value={password}
          onChange={(e) => setPassword(e.target.value)}
          required
          aria-invalid={errors.password ? true : undefined}
          aria-describedby={errors.password ? 'password-error' : undefined}
        />
        <FieldError id="password-error" messages={errors.password} />
      </label>
      <p>Their open sessions end immediately.</p>
      {failure && <p role="alert">{failure}</p>}
      <div className="actions">
        <button type="submit">Reset password</button>
        <button type="button" onClick={onCancel}>
          Cancel
        </button>
      </div>
    </form>
  )
}
