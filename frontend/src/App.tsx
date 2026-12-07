import { Navigate, Route, Routes } from 'react-router'
import { AppShell } from './features/auth/AppShell.tsx'
import { ChangePasswordPage } from './features/auth/ChangePasswordPage.tsx'
import { ChatPage } from './features/chat/ChatPage.tsx'
import { DocumentsPage } from './features/documents/DocumentsPage.tsx'
import { LoginPage } from './features/auth/LoginPage.tsx'
import { RequireAuth } from './features/auth/RequireAuth.tsx'
import { RequireAdmin } from './features/users/RequireAdmin.tsx'
import { UsersPage } from './features/users/UsersPage.tsx'

function App() {
  return (
    <Routes>
      <Route path="/login" element={<LoginPage />} />
      <Route element={<RequireAuth />}>
        <Route element={<AppShell />}>
          <Route index element={<ChatPage />} />
          <Route path="c/:id" element={<ChatPage />} />
          <Route path="password" element={<ChangePasswordPage />} />
          <Route element={<RequireAdmin />}>
            <Route path="users" element={<UsersPage />} />
            <Route path="documents" element={<DocumentsPage />} />
          </Route>
        </Route>
      </Route>
      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}

export default App
