import { Navigate, Outlet, useLocation } from 'react-router-dom'
import { useAuth, type UserRole } from '../context/AuthContext'
import { getRoleDashboardPath } from './roleDashboard'

type ProtectedRouteProps = {
  allowedRoles?: UserRole[]
}

const ProtectedRoute = ({ allowedRoles }: ProtectedRouteProps) => {
  const { isAuthenticated, user } = useAuth()

  const { pathname, search } = useLocation()
  if (!isAuthenticated || !user) {
    const task = new URLSearchParams(search).get('task')
    const loginPath = pathname === '/tasks' && task && /^[1-9]\d*$/.test(task) ? `/login?task=${task}` : '/login'
    return <Navigate replace to={loginPath} />
  }

  if (allowedRoles && !allowedRoles.includes(user.role)) {
    return <Navigate replace to={getRoleDashboardPath(user.role)} />
  }

  return <Outlet />
}

export default ProtectedRoute
