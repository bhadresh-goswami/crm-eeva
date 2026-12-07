import { useEffect, useMemo, useState } from 'react'
import { NavLink } from 'react-router-dom'
import { apiRequest } from '../../../api/client'
import { parseISTDateTime } from '../../../utils/timezone'
import StatusBadge from '../../../components/dashboard/StatusBadge'
import type { DashboardTask } from '../api/dashboardApi'
import './managerDashboardPanels.css'

export const easternDate = (date: Date) => new Intl.DateTimeFormat('sv-SE', {
  timeZone: 'America/New_York', year: 'numeric', month: '2-digit', day: '2-digit',
}).format(date)

export const taskSchedule = (task: DashboardTask) => {
  const date = task.dueDate?.slice(0, 10)
  const start = parseISTDateTime(date, task.startTime)
  const rawEnd = parseISTDateTime(date, task.endTime)
  const end = start && rawEnd && rawEnd < start
    ? new Date(rawEnd.getTime() + 86_400_000)
    : rawEnd
  return { start, end }
}

const taskState = (task: DashboardTask) => task.status.trim().toLowerCase().replaceAll(' ', '_')
const activeTask = (task: DashboardTask) => ['active', 'in_progress'].includes(taskState(task))
const closedTask = (task: DashboardTask) => ['cancelled', 'completed', 'success', 'rejected', 'no_show', 'rescheduled'].includes(taskState(task))
const endLabel = (date: Date | null) => date ? new Intl.DateTimeFormat('en-US', {
  timeZone: 'America/New_York', month: 'short', day: 'numeric',
  hour: 'numeric', minute: '2-digit', timeZoneName: 'short',
}).format(date) : '—'

type ExpertSession = { id: string | number; name: string; session_status: 'signed_in' | 'break' | 'offline' | 'unknown' }

export const ManagerLiveWorkload = ({ tasks, loading, error, onOpen, onRefresh }: {
  tasks: DashboardTask[]
  loading: boolean
  error: string | null
  onOpen: (task: DashboardTask) => void
  onRefresh: () => void
}) => {
  const [sessions, setSessions] = useState<ExpertSession[] | null>(null)
  const [sessionError, setSessionError] = useState('')
  const [now, setNow] = useState(() => new Date())

  useEffect(() => {
    const controller = new AbortController()
    const load = async () => {
      setNow(new Date())
      try {
        const response = await apiRequest<{ data: ExpertSession[] }>('/dashboard/manager-expert-sessions', {
          signal: controller.signal, suppressErrorToast: true,
        })
        if (!controller.signal.aborted) {
          setSessions(response.data)
          setSessionError('')
        }
      } catch (failure) {
        if (!controller.signal.aborted) {
          setSessions(null)
          setSessionError(failure instanceof Error ? failure.message : 'Unable to load team availability.')
        }
      }
    }
    void load()
    const timer = window.setInterval(load, 30_000)
    return () => { controller.abort(); window.clearInterval(timer) }
  }, [])

  const today = easternDate(now)
  const planned = tasks.map(task => ({ task, ...taskSchedule(task) }))
  const currentTasks = planned.filter(({ task, start, end }) => !closedTask(task) &&
    (activeTask(task) || Boolean(start && easternDate(start) === today) || Boolean(end && end < now)))
    .sort((a, b) => Number(activeTask(b.task)) - Number(activeTask(a.task)) ||
      (a.end?.getTime() ?? Infinity) - (b.end?.getTime() ?? Infinity))
  const experts = (sessions ?? []).map(expert => {
    const assigned = planned.filter(({ task }) => task.expertId === String(expert.id))
    const current = assigned.find(({ task }) => activeTask(task))
    const booked = assigned.some(({ task, start, end }) => !closedTask(task) && start && end && start <= now && end > now)
    const count = assigned.filter(({ task, start }) => taskState(task) !== 'cancelled' && start && easternDate(start) === today).length
    const state = current ? 'On Task' : expert.session_status === 'break' ? 'On Break'
      : expert.session_status === 'offline' ? 'Offline' : expert.session_status === 'signed_in' ? (booked ? 'Scheduled' : 'Available')
      : 'Status Unknown'
    return { expert, current, count, state }
  }).sort((a, b) => Number(b.state === 'Available') - Number(a.state === 'Available') || a.expert.name.localeCompare(b.expert.name))
  const indicators = [
    ['On Task', new Set(planned.filter(({ task }) => activeTask(task) && task.expertId).map(({ task }) => task.expertId)).size],
    ['Available', sessions ? experts.filter(({ state }) => state === 'Available').length : '—'],
    ['Scheduled Today', currentTasks.filter(({ task, start }) => Boolean(task.expertId && !activeTask(task) && start && start >= now && easternDate(start) === today)).length],
    ['Overdue', currentTasks.filter(({ end }) => end && end < now).length],
  ]

  return <>
    <div className="manager-dashboard-metrics">
      {indicators.map(([label, value]) => <article className="card manager-dashboard-metric" key={label}><span>{label}</span><strong>{loading || error ? '—' : value}</strong></article>)}
    </div>
    <div className="manager-dashboard-columns">
      <section className="card manager-dashboard-panel">
        <header className="manager-dashboard-panel-heading"><h2>Current Tasks</h2><button type="button" className="button" onClick={onRefresh} disabled={loading}>Refresh</button></header>
        {error ? <p role="alert">{error}</p> : loading ? <p role="status">Loading current tasks…</p> : currentTasks.length === 0 ? <p>No current or overdue tasks.</p> : (
          <div className="task-table-scroll manager-dashboard-scroll"><table className="manager-task-table">
            <thead><tr><th>Task</th><th>Expert</th><th>Scheduled End (ET)</th><th>Status</th></tr></thead>
            <tbody>{currentTasks.map(({ task, end }) => <tr key={task.id}>
              <td><button className="manager-dashboard-task-link" type="button" onClick={() => onOpen(task)}>{task.title}</button></td>
              <td>{task.assignedToName || 'Unassigned'}</td><td>{endLabel(end)}</td>
              <td><StatusBadge status={task.status} />{end && end < now && <small className="d-block">Overdue</small>}</td>
            </tr>)}</tbody>
          </table></div>
        )}
      </section>
      <section className="card manager-dashboard-panel">
        <header className="manager-dashboard-panel-heading"><h2>Team Availability</h2><NavLink className="button" to="/manager/reports/team-workload">Workload Report</NavLink></header>
        <p>Availability uses the last recorded sign-in and current assignments. Workload is today’s assigned task count.</p>
        {sessionError || error ? <p role="alert">{sessionError || 'Availability requires current task data.'}</p> : loading || !sessions ? <p role="status">Loading team availability…</p> : experts.length === 0 ? <p>No active experts found.</p> : (
          <div className="task-table-scroll manager-dashboard-scroll"><table className="manager-task-table">
            <thead><tr><th>Expert</th><th>Current Activity</th><th>Today’s Tasks</th></tr></thead>
            <tbody>{experts.map(({ expert, current, count, state }) => <tr key={expert.id}>
              <td>{expert.name}</td><td><strong>{state}</strong>{current && <small className="d-block">{current.task.title}</small>}</td><td>{count}</td>
            </tr>)}</tbody>
          </table></div>
        )}
      </section>
    </div>
  </>
}

type RevenueRow = { id: number; created_at_epoch: number | string; currency: string; client_name: string; client_id: number; billed: number | string; collected: number | string }

const formatMoney = (value: number, currency: string) => /^[A-Z]{3}$/.test(currency)
  ? new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(value)
  : `${currency} ${value.toLocaleString('en-IN', { minimumFractionDigits: 2 })}`

const RevenueCurrency = ({ currency, invoices }: { currency: string; invoices: RevenueRow[] }) => {
  const { totals, clients, trend } = useMemo(() => {
    const totals = { billed: 0, collected: 0 }
    const clients = new Map<number, { name: string; billed: number; collected: number }>()
    const periods = new Map<string, { billed: number; collected: number }>()
    invoices.forEach(invoice => {
      const billed = Number(invoice.billed)
      const collected = Number(invoice.collected)
      totals.billed += billed
      totals.collected += collected
      const client = clients.get(invoice.client_id) ?? { name: invoice.client_name, billed: 0, collected: 0 }
      clients.set(invoice.client_id, { name: client.name, billed: client.billed + billed, collected: client.collected + collected })
      const date = easternDate(new Date(Number(invoice.created_at_epoch) * 1000))
      const key = date.slice(0, 7)
      const period = periods.get(key) ?? { billed: 0, collected: 0 }
      periods.set(key, { billed: period.billed + billed, collected: period.collected + collected })
    })
    return { totals, clients: Array.from(clients.values()).sort((a, b) => b.billed - a.billed), trend: Array.from(periods).sort(([a], [b]) => a.localeCompare(b)) }
  }, [invoices])
  const scale = Math.max(1, ...trend.map(([, row]) => row.billed))
  return <>
    <div className="manager-dashboard-metrics">
      {[['Billed', totals.billed], ['Collected', totals.collected], ['Outstanding', totals.billed - totals.collected]].map(([label, total]) => (
        <article key={label} className="card manager-dashboard-metric"><span>{label}</span><strong>{formatMoney(Number(total), currency)}</strong></article>
      ))}
    </div>
    <div className="manager-dashboard-columns">
      <section className="card manager-dashboard-panel">
        <h2>Revenue by Invoice Month</h2>
        {trend.map(([month, row]) => <div className="manager-revenue-period" key={month}>
          <strong>{month}</strong>
          <label>Billed: {formatMoney(row.billed, currency)} <meter min={0} max={scale} value={Math.max(0, row.billed)} /></label>
          <label>Collected: {formatMoney(row.collected, currency)} <meter min={0} max={scale} value={row.collected} /></label>
        </div>)}
      </section>
      <section className="card manager-dashboard-panel">
        <h2>Client Breakdown</h2>
        <div className="task-table-scroll manager-dashboard-scroll"><table className="manager-task-table">
          <thead><tr><th>Client</th><th>Billed</th><th>Collected</th><th>Outstanding</th></tr></thead>
          <tbody>{clients.map((client, index) => <tr key={index}><td>{client.name}</td><td>{formatMoney(client.billed, currency)}</td>
            <td>{formatMoney(client.collected, currency)}</td><td>{formatMoney(client.billed - client.collected, currency)}</td></tr>)}</tbody>
        </table></div>
      </section>
    </div>
  </>
}

export const ManagerRevenue = () => {
  const today = easternDate(new Date())
  const [from, setFrom] = useState(`${today.slice(0, 7)}-01`)
  const [to, setTo] = useState(today)
  const [range, setRange] = useState(() => ({ from, to }))
  const [invoices, setInvoices] = useState<RevenueRow[]>([])
  const [currency, setCurrency] = useState('')
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const currencies = [...new Set(invoices.map(invoice => invoice.currency.toUpperCase()))].sort()
  const selectedCurrency = currencies.includes(currency) ? currency : currencies[0]

  useEffect(() => {
    const controller = new AbortController()
    setLoading(true)
    setError('')
    void apiRequest<{ data: RevenueRow[] }>(`/dashboard/manager-revenue?${new URLSearchParams(range)}`, {
      signal: controller.signal, suppressErrorToast: true,
    }).then(response => {
      if (!controller.signal.aborted) setInvoices(response.data)
    }).catch(failure => {
      if (!controller.signal.aborted) setError(failure instanceof Error ? failure.message : 'Unable to load revenue.')
    }).finally(() => {
      if (!controller.signal.aborted) setLoading(false)
    })
    return () => controller.abort()
  }, [range])

  return <>
    <section className="card manager-dashboard-panel">
      <form className="manager-dashboard-filters" onSubmit={event => { event.preventDefault(); setRange({ from, to }) }}>
        <label>Invoice date from (ET)<input type="date" className="form-control" value={from} required onChange={event => setFrom(event.target.value)} /></label>
        <label>Invoice date to (ET)<input type="date" className="form-control" value={to} min={from} required onChange={event => setTo(event.target.value)} /></label>
        <button className="button" type="submit" disabled={loading}>Apply</button>
        {currencies.length > 1 && <label>Currency<select className="form-select" value={selectedCurrency} onChange={event => setCurrency(event.target.value)}>{currencies.map(code => <option key={code}>{code}</option>)}</select></label>}
      </form>
      <p>Totals cover invoices created in this period. Collections reflect recorded payments or amounts marked paid. Currencies are shown separately.</p>
    </section>
    {loading ? <p role="status">Loading revenue…</p> : error ? <p role="alert" className="dashboard-notice">{error}</p> : !selectedCurrency ? <p>No invoices in this date range.</p> : (
      <RevenueCurrency currency={selectedCurrency} invoices={invoices.filter(invoice => invoice.currency.toUpperCase() === selectedCurrency)} />
    )}
  </>
}

export const ManagerFeedbackDue = ({ onOpen }: { onOpen: (taskId: number) => void }) => {
  const [page, setPage] = useState(1)
  const [state, setState] = useState<{ rows: Record<string, unknown>[]; count: number; pages: number }>({ rows: [], count: 0, pages: 1 })
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [refresh, setRefresh] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    setLoading(true)
    setError('')
    void apiRequest<{ data?: Record<string, unknown>[]; total_records?: number; total_pages?: number }>(
      `/manager/reports/feedback-pending?page=${page}&limit=10`,
      { signal: controller.signal, suppressErrorToast: true },
    ).then(result => {
      if (!controller.signal.aborted) setState({ rows: result.data ?? [], count: result.total_records ?? 0, pages: Math.max(1, result.total_pages ?? 1) })
    }).catch(failure => {
      if (!controller.signal.aborted) setError(failure instanceof Error ? failure.message : 'Unable to load pending feedback.')
    }).finally(() => {
      if (!controller.signal.aborted) setLoading(false)
    })
    return () => controller.abort()
  }, [page, refresh])

  useEffect(() => {
    if (!loading && !error && page > state.pages) setPage(state.pages)
  }, [error, loading, page, state.pages])

  return <section className="card manager-dashboard-panel">
    <header className="manager-dashboard-panel-heading">
      <h2>Feedback Due{!loading && !error && ` (${state.count})`}</h2>
      <button type="button" className="button" onClick={() => setRefresh(value => value + 1)} disabled={loading}>Refresh</button>
    </header>
    {loading ? <p role="status">Loading pending feedback…</p> : error ? <p role="alert">{error}</p> : state.rows.length === 0 ? <p>No tasks are awaiting feedback.</p> : <>
      <div className="task-table-scroll"><table className="manager-task-table">
        <thead><tr><th>Task</th><th>Candidate</th><th>Expert</th></tr></thead>
        <tbody>{state.rows.map(row => <tr key={String(row.task_id)}>
          <td><button type="button" className="manager-dashboard-task-link" onClick={() => onOpen(Number(row.task_id))}>#{String(row.task_id)}</button></td>
          <td>{String(row.candidate_name ?? '—')}</td><td>{String(row.technical_expert ?? 'Unassigned')}</td>
        </tr>)}</tbody>
      </table></div>
      <div className="task-pagination"><span>Page {page} of {state.pages}</span><div>
        <button type="button" disabled={page <= 1} onClick={() => setPage(value => value - 1)}>Previous</button>
        <button type="button" disabled={page >= state.pages} onClick={() => setPage(value => value + 1)}>Next</button>
      </div></div>
    </>}
  </section>
}
