export interface ManagedUser {
  id: number
  name: string
  email: string
  role: 'admin' | 'employee'
  deactivated_at: string | null
}
