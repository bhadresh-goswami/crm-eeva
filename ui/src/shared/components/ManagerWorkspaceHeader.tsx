import { type ReactNode } from 'react'
import { FaBell, FaUserCircle } from 'react-icons/fa'

type ManagerWorkspaceHeaderProps = {
  title: string
  subtitle?: string
  actions?: ReactNode
  notificationCount?: number
  onNotificationsClick?: () => void
  eyebrow?: string
  roleLabel?: string
  compact?: boolean
}

const formatToday = () => new Date().toLocaleDateString(undefined, { timeZone: 'America/New_York', weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })

const ManagerWorkspaceHeader = ({
  title,
  subtitle,
  actions,
  notificationCount = 0,
  onNotificationsClick,
  eyebrow = 'Manager Workspace',
  roleLabel = 'Manager',
  compact = false,
}: ManagerWorkspaceHeaderProps) => (
  <section className={`manager-hero section${compact ? ' manager-hero--compact' : ''}`}>
    <div>
      <p className="manager-hero__eyebrow">{eyebrow}</p>
      <h3 className="manager-hero__title">{title}</h3>
      {subtitle ? <p className="manager-hero__subtitle">{subtitle}</p> : null}
      <p className="manager-hero__meta">{formatToday()}</p>
    </div>
    {!compact ? <div className="manager-hero__actions">
      {actions}
      {onNotificationsClick && <button className="header__icon-btn" type="button" aria-label="Notifications" onClick={onNotificationsClick}>
        <FaBell />
        {notificationCount > 0 ? <span className="crm-status-badge crm-status-badge--pending notification-badge--blink">{notificationCount}</span> : null}
      </button>}
      <span className="manager-avatar"><FaUserCircle /> {roleLabel}</span>
    </div> : null}
  </section>
)

export default ManagerWorkspaceHeader
