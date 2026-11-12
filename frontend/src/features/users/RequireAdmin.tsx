import { Navigate, Outlet } from 'react-router'
import { useAuth } from '../auth/useAuth.ts'

// Convenience only: the API enforces the role. Sits inside RequireAuth.
export function RequireAdmin() {
  const { state } = useAuth()
  if (state.status !== 'authed') return null
  if (state.user.role !== 'admin') return <Navigate to="/" replace />
  return <Outlet />
}
