import { useEffect, useState } from 'react'
import { NavLink } from 'react-router-dom'
import { apiRequest } from '../../../api/client'

type DayEndReport = {
  date: string; scheduled: number; pending: number; completed: number; cancelled: number
  revenue: string; feedback_pending: number; currency: string; sent_at: string | null; snapshot: boolean
}

export default function AdminDayEndPanel() {
  const [date, setDate] = useState('')
  const [report, setReport] = useState<DayEndReport | null>(null)
  const [error, setError] = useState('')
  const [retry, setRetry] = useState(0)

  useEffect(() => {
    const controller = new AbortController()
    setReport(null)
    setError('')
    void apiRequest<{ data: DayEndReport }>(`/admin/day-end${date ? `?date=${encodeURIComponent(date)}` : ''}`, {
      signal: controller.signal, suppressErrorToast: true,
    }).then(({ data }) => setReport(data)).catch((failure: Error) => {
      if (!controller.signal.aborted) setError(failure.message)
    })
    return () => controller.abort()
  }, [date, retry])

  const metrics = report ? [
    ['Scheduled', report.scheduled], ['Pending', report.pending], ['Completed', report.completed],
    ['Cancelled', report.cancelled], ['Task revenue', new Intl.NumberFormat('en-IN', { style: 'currency', currency: report.currency }).format(Number(report.revenue))],
    ['Feedback pending', report.feedback_pending],
  ] : []

  return <section className="workspace-panel" aria-labelledby="admin-day-end-title">
    <div className="workspace-panel__heading">
      <div><h2 id="admin-day-end-title">Day-end report</h2><p>Eastern Time · Tasks scheduled on the selected day</p></div>
      <div className="workspace-actions">
        <NavLink to="/users">Manage users</NavLink>
        <NavLink to="/admin/task-types">Manage task types and feedback</NavLink>
      </div>
    </div>
    <label className="workspace-field">
      Report date (ET)
      <input type="date" value={date || report?.date || ''} onChange={(event) => setDate(event.target.value)} />
    </label>
    {error && <div role="alert">{error} <button className="button" type="button" onClick={() => setRetry((value) => value + 1)}>Retry</button></div>}
    {!report && !error && <p role="status">Loading day-end report…</p>}
    {report && <>
      <dl className="workspace-metrics">
        {metrics.map(([label, value]) => <div key={label}><dt>{label}</dt><dd>{value}</dd></div>)}
      </dl>
      <p>{report.sent_at ? 'Email sent' : report.snapshot ? 'Snapshot saved · Email pending' : 'Live figures'} · Revenue is the recorded value of completed tasks.</p>
    </>}
  </section>
}
