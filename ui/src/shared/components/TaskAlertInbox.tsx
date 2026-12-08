import { useEffect, useRef, useState } from 'react'
import { NavLink } from 'react-router-dom'
import { apiRequest } from '../../api/client'

type TaskAlert = { id: number; task_id: number; title: string; body: string; task_title: string; delivered_at: string | null }
type Feed = { data: TaskAlert[]; push_public_key: string | null; available?: boolean; message?: string }

const post = (data: object) => apiRequest('/task-alerts', {
  method: 'POST', body: JSON.stringify(data), suppressErrorToast: true,
})

const desktopSupported = () => window.isSecureContext && 'Notification' in window && 'serviceWorker' in navigator

const enablePush = async (publicKey: string | null) => {
  const registration = await navigator.serviceWorker.register('/task-alerts-worker.js')
  if (!publicKey || !registration.pushManager) return false
  const existing = await registration.pushManager.getSubscription()
  const base64 = publicKey.replace(/-/g, '+').replace(/_/g, '/')
  const applicationServerKey = Uint8Array.from(atob(base64), (character) => character.charCodeAt(0)).buffer
  const subscription = existing ?? await registration.pushManager.subscribe({ userVisibleOnly: true, applicationServerKey })
  await post({ action: 'subscribe', ...subscription.toJSON() })
  return true
}

export const removeTaskAlertSubscription = async () => {
  if (!desktopSupported()) return
  const registration = await navigator.serviceWorker.getRegistration('/')
  if (!registration?.pushManager) return
  const subscription = await registration.pushManager.getSubscription()
  if (subscription) {
    await Promise.allSettled([post({ action: 'unsubscribe', endpoint: subscription.endpoint }), subscription.unsubscribe()])
  }
}

export default function TaskAlertInbox({ userId }: { userId: string }) {
  const [alerts, setAlerts] = useState<TaskAlert[]>([])
  const [open, setOpen] = useState(false)
  const [message, setMessage] = useState('')
  const [enableBusy, setEnableBusy] = useState(false)
  const [unavailable, setUnavailable] = useState<string | null>(null)
  const [feedFailed, setFeedFailed] = useState(false)
  const publicKey = useRef<string | null>(null)
  const pushEnabled = useRef(false)
  const dialog = useRef<HTMLDialogElement>(null)

  useEffect(() => {
    let active = true
    let busy = false
    let checkedPush = false
    const controller = new AbortController()
    const refresh = async () => {
      if (busy) return
      busy = true
      try {
        const result = await apiRequest<Feed>('/task-alerts', { suppressErrorToast: true, signal: controller.signal })
        if (!active) return
        setAlerts(result.data)
        setFeedFailed(false)
        publicKey.current = result.push_public_key
        setUnavailable(result.available === false ? result.message ?? 'Task alerts are awaiting server setup.' : null)
        if (result.available === false) return
        if (!desktopSupported() || Notification.permission !== 'granted') return
        const registration = await navigator.serviceWorker.getRegistration('/')
        if (!registration?.active || !active) return
        if (!checkedPush && publicKey.current && registration.pushManager) {
          checkedPush = true
          const subscription = await registration.pushManager.getSubscription().catch(() => null)
          if (subscription && active) {
            pushEnabled.current = await post({ action: 'subscribe', ...subscription.toJSON() }).then(() => true, () => false)
          }
        }
        if (pushEnabled.current) return
        for (const alert of [...result.data].reverse()) {
          if (alert.delivered_at || !active) continue
          const show = async () => {
            if (!active) return
            const key = `crm_task_alert_${userId}_${alert.id}`
            if (!localStorage.getItem(key)) {
              await registration.showNotification(alert.title, {
                body: alert.body, data: { taskId: alert.task_id }, requireInteraction: true, tag: `crm-task-alert-${alert.id}`,
              })
              localStorage.setItem(key, 'shown')
            }
            await post({ action: 'delivered', id: alert.id })
          }
          if (navigator.locks) await navigator.locks.request(`crm-task-alert-${alert.id}`, { ifAvailable: true }, (lock) => lock ? show() : undefined)
          else await show()
        }
      } catch {
        if (active) setFeedFailed(true)
      } finally {
        busy = false
      }
    }
    void refresh()
    const timer = window.setInterval(() => void refresh(), 15000)
    window.addEventListener('online', refresh)
    document.addEventListener('visibilitychange', refresh)
    return () => {
      active = false
      controller.abort()
      window.clearInterval(timer)
      window.removeEventListener('online', refresh)
      document.removeEventListener('visibilitychange', refresh)
    }
  }, [userId])

  useEffect(() => {
    const modal = dialog.current
    if (open && !modal?.open) modal?.showModal()
    if (!open && modal?.open) modal.close()
  }, [open])

  const enable = async () => {
    if (!desktopSupported()) { setMessage('This browser requires a secure connection and notification support.'); return }
    setEnableBusy(true)
    try {
      const permission = await Notification.requestPermission()
      if (permission !== 'granted') { setMessage('Allow notifications in your browser site settings to receive desktop alerts.'); return }
      await navigator.serviceWorker.register('/task-alerts-worker.js')
      await navigator.serviceWorker.ready
      pushEnabled.current = await enablePush(publicKey.current)
      setMessage(pushEnabled.current ? 'Desktop alerts enabled on this browser.' : 'Desktop alerts enabled while the app is open.')
    } catch {
      setMessage('Background push could not connect. Keep the app open for alerts and try enabling again.')
    } finally {
      setEnableBusy(false)
    }
  }

  const sendTest = async () => {
    try {
      if (!desktopSupported() || Notification.permission !== 'granted') {
        setMessage('Enable desktop alerts before sending a test.')
        return
      }
      const registration = await navigator.serviceWorker.getRegistration('/')
      if (!registration?.active) {
        setMessage('Enable desktop alerts on this browser first.')
        return
      }
      await registration.showNotification('CRM test alert', {
        body: 'This browser can display your task notifications.', tag: 'crm-task-test', requireInteraction: true,
      })
      setMessage('Test notification requested on this device.')
    } catch {
      setMessage('The browser could not display the test notification.')
    }
  }

  const markRead = async (id: number) => {
    try {
      await post({ action: 'read', id })
      setAlerts((items) => items.filter((item) => item.id !== id))
    } catch {
      setMessage('Could not mark this alert read. Try again.')
    }
  }

  return <>
    <button className="button" type="button" onClick={() => setOpen(true)} aria-haspopup="dialog">
      Task alerts{alerts.length > 0 ? ` (${alerts.length})` : ''}
    </button>
    <dialog ref={dialog} className="workspace-dialog task-alert-dialog" aria-labelledby="task-alert-heading" onClose={() => setOpen(false)}>
      <div className="workspace-dialog__header">
        <h2 id="task-alert-heading">Task alerts</h2>
        <button className="button" type="button" onClick={() => setOpen(false)}>Close</button>
      </div>
      <button className="button" type="button" disabled={enableBusy || feedFailed || Boolean(unavailable)} onClick={() => void enable()}>Enable desktop alerts</button>
      <button className="button" type="button" disabled={Boolean(unavailable)} onClick={() => void sendTest()}>Send test alert</button>
      {message && <p role="status">{message}</p>}
      {unavailable ? <p role="status">{unavailable}</p> : feedFailed ? <p role="status">The alert inbox is reconnecting.</p> : alerts.length === 0 && <p>No unread task alerts.</p>}
      <ul className="task-alert-list">
        {alerts.map((alert) => <li key={alert.id}>
          <strong>{alert.title}</strong>
          <p>{alert.body} {alert.task_title && <span>{alert.task_title}</span>}</p>
          <div className="workspace-actions">
            <NavLink onClick={() => setOpen(false)} to={`/tasks?task=${alert.task_id}`}>Open task</NavLink>
            <button className="button" type="button" onClick={() => void markRead(alert.id)}>Mark read</button>
          </div>
        </li>)}
      </ul>
    </dialog>
  </>
}
