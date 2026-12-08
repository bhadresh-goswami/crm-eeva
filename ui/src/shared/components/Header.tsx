import { useState } from 'react'
import { Navigate, useLocation } from 'react-router-dom'
import { changePassword } from '../../modules/auth/api/passwordApi'
import { useAuth } from '../../context/AuthContext'
import { useAlert } from '../alerts/useAlert'
import TaskAlertInbox, { removeTaskAlertSubscription } from './TaskAlertInbox'
import ChangePasswordModal from './ChangePasswordModal'

const sessionStatusLabel: Record<'logged_in' | 'break' | 'logged_out', string> = {
  logged_in: 'Logged In',
  break: 'On Break',
  logged_out: 'Logged Out',
}

type HeaderProps = {
  onMenuToggle: () => void
}

const Header = ({ onMenuToggle }: HeaderProps) => {
  const { user, sessionStatus, logout } = useAuth()
  const location = useLocation()
  const { showToast, showConfirm } = useAlert()
  const [isSubmitting, setIsSubmitting] = useState(false)
  const [redirectToLogin, setRedirectToLogin] = useState(false)
  const [isPasswordModalOpen, setIsPasswordModalOpen] = useState(false)
  const [passwordSubmitError, setPasswordSubmitError] = useState<string | null>(null)
  const [isPasswordSubmitting, setIsPasswordSubmitting] = useState(false)

  if (!user) return null

  const isTechnicalExpert = ['expert', 'technical expert'].includes(String(user.role).trim().toLowerCase()) && location.pathname === '/expert/dashboard'

  const handleLogout = async () => {
    showConfirm({
      title: 'Confirm Logout',
      message: 'Are you sure you want to logout?',
      confirmText: 'Logout',
      cancelText: 'Cancel',
      onConfirm: async () => {
        setIsSubmitting(true)
        try {
          await Promise.race([removeTaskAlertSubscription().catch(() => undefined), new Promise((resolve) => window.setTimeout(resolve, 1000))])
          await logout()
        } catch {
          // Intentionally ignored: local logout should still succeed.
        } finally {
          showToast({ type: 'success', message: 'Logged out successfully.' })
          setRedirectToLogin(true)
          setIsSubmitting(false)
        }
      },
    })
  }

  const handleChangePassword = async ({
    currentPassword,
    newPassword,
    confirmPassword,
  }: {
    currentPassword: string
    newPassword: string
    confirmPassword: string
  }) => {
    try {
      setIsPasswordSubmitting(true)
      setPasswordSubmitError(null)
      await changePassword({
        current_password: currentPassword,
        new_password: newPassword,
        confirm_password: confirmPassword,
      })
      setIsPasswordModalOpen(false)
      showToast({ type: 'success', message: 'Password changed successfully.' })
    } catch (submitError) {
      setPasswordSubmitError(submitError instanceof Error ? submitError.message : 'Unable to change password.')
    } finally {
      setIsPasswordSubmitting(false)
    }
  }

  if (redirectToLogin) return <Navigate replace to="/login" />

  return (
    <>
      <header className={`header${isTechnicalExpert ? ' header--expert-compact' : ''}`}>
        <div className="header__identity">
          <button type="button" className="header__menu" onClick={onMenuToggle} aria-label="Open menu" aria-haspopup="dialog" aria-controls="mobile-menu">☰</button>
          <div>
            <h1 className="header__title">Welcome, {user.name}</h1>
            <p className="header__meta">{user.role} • {sessionStatusLabel[sessionStatus]}</p>
          </div>
        </div>

        <div className="header__actions" aria-label="Session controls">
          {!['admin', 'manager', 'coordinator'].includes(user.role) && <TaskAlertInbox key={user.id} userId={user.id} />}
          <button className="button" onClick={() => setIsPasswordModalOpen(true)} disabled={isSubmitting}>Change Password</button>
          <button className="button button--danger" onClick={handleLogout} disabled={isSubmitting}>Logout</button>
        </div>
      </header>

      <ChangePasswordModal
        isOpen={isPasswordModalOpen}
        isSubmitting={isPasswordSubmitting}
        error={passwordSubmitError}
        onClose={() => {
          setIsPasswordModalOpen(false)
          setPasswordSubmitError(null)
        }}
        onSubmit={handleChangePassword}
      />
    </>
  )
}

export default Header
