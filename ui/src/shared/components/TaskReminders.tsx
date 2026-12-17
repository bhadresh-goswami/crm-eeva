import { TaskCompletion } from '../../modules/tasks/hooks/taskCompletion'
import { useContext, useEffect, useState } from 'react'
import { useNavigate } from 'react-router-dom'
import { useAuth } from '../../context/AuthContext'
import { getTaskReport, type TaskRecord } from '../../modules/tasks/api/tasksApi'
import type { ExpertTaskItem } from '../../modules/tasks/api/expertTasksApi'
import { reminderStage, reminderTiming } from '../../utils/taskTiming'

function desktop(body: string, tag: string, open: () => void) {
  const alert = new Notification('CRM task reminder', { body, tag })
  alert.onclick = () => {
    window.focus()
    open()
    alert.close()
  }
}

export function TestButton() {
  const [message, setMessage] = useState('')
  async function test() {
    if (!window.isSecureContext || !('Notification' in window)) {
      setMessage('Desktop alerts need a supported browser and HTTPS or localhost.')
      return
    }
    try {
      const permission = await Notification.requestPermission()
      if (permission !== 'granted') {
        setMessage('Allow notifications in browser site settings and try again.')
        return
      }
      desktop('Test only • A running task has reached its scheduled end.', 'crm-test', () => {})
      setMessage('Test sent. If hidden, check system notification settings and Do Not Disturb.')
    } catch {
      setMessage('Desktop alerts are unavailable. In-app reminders still work.')
    }
  }
  return <div className="d-flex align-items-center flex-wrap gap-2">
    <button className="btn btn-sm btn-outline-secondary" type="button" onClick={test}>Test desktop notification</button>
    <small role="status">{message}</small>
  </div>
}

type Reminder = { id: number; end: number; started?: number; start: string; name?: string }

function fromReport(task: TaskRecord): Reminder[] {
  const end = Number(task.end_epoch)*1000
  if (task.task_end_time) return []
  return [{ id: task.id, end, started: task.started_epoch, start: task.task_start_time ?? '', name: task.assigned_to_name }]
}

function Alerts({ tasks, team }: { tasks: Reminder[]; team: boolean }) {
  const { user } = useAuth()
  const { request } = useContext(TaskCompletion)
  const navigate = useNavigate()
  const [snooze, setSnooze] = useState<Record<string, number>>({})
  const now = Date.now()
  const alerts = tasks.flatMap(task => {
    const info = reminderTiming(task.end,task.started,now)
    if (!info) return []
    const {late,timing} = info
    const stage = reminderStage(user?.role ?? '', late)
    const key = ['crm-reminder', user?.id, task.id, task.start, task.end].join(':')
    if (stage === null || snooze[key] > now) return []
    const body = `TAS-${task.id}${task.name ? ' · ' + task.name : ''} ${timing}. ${team ? 'Check with the expert.' : 'Complete it when finished.'}`
    return [{ id: task.id, key, body, tag: key + ':' + stage + ':' + (snooze[key] ?? 0) }]
  })
  const unknown = tasks.filter(task=>!reminderTiming(task.end,task.started,now))
  const route = team ? '/reports/tasks' : '/tasks'
  useEffect(() => {
    if (!('Notification' in window) || Notification.permission !== 'granted') return
    for (const alert of alerts) {
      try {
        if (localStorage.getItem(alert.key) === alert.tag) continue
        desktop(alert.body, alert.tag, () => navigate(route))
        localStorage.setItem(alert.key, alert.tag)
      } catch {
        // The in-app alert remains available if storage or desktop access is blocked.
      }
    }
  }, [alerts, navigate, route])
  return <>
    {unknown.length>0 && <div className="alert alert-info" role="status">
      {unknown.map(task=>'TAS-'+task.id).join(', ')} · In progress. Schedule timing needs verification. No overdue estimate.
    </div>}
    {alerts.map(({ id, key, body }) => <div key={key} className="alert alert-warning mt-2 d-flex gap-2 align-items-center flex-wrap" role="alert">
      <strong>{body}</strong>
      <button className="btn btn-primary btn-sm" onClick={() => { if (!team) request(id); navigate(route) }}>{team ? 'Review tasks' : 'Complete task'}</button>
      <button className="btn btn-outline-dark btn-sm" onClick={() => setSnooze(prev => ({ ...prev, [key]: Date.now() + 300000 }))}>Remind in 5 min</button>
    </div>)}
  </>
}

export function ExpertReminders({ task }: { task: ExpertTaskItem | null }) {
  const end = Number(task?.end_epoch)*1000
  const tasks = task && !task.task_end_time ? [{ id: task.task_id, end, started: task.started_epoch, start: task.task_start_time }] : []
  return <Alerts tasks={tasks} team={false} />
}

export function TeamReminders() {
  const { user } = useAuth()
  const [tasks, setTasks] = useState<Reminder[]>([])
  useEffect(() => {
    if (!user || user.role === 'admin') return
    let stopped = false
    let timer: number
    async function refresh() {
      try {
        const rows = await getTaskReport({ status: 'in_progress' })
        const scoped = rows.filter(row => user?.role === 'manager' || row.assigned_by_id === user?.id)
        if (!stopped) setTasks(scoped.flatMap(fromReport))
      } catch {
        // Retry on the next poll.
      } finally {
        if (!stopped) timer = window.setTimeout(refresh, 30000)
      }
    }
    void refresh()
    return () => { stopped = true; window.clearTimeout(timer) }
  }, [user])
  return <Alerts tasks={tasks} team />
}
