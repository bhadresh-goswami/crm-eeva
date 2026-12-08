import { useEffect, useState } from 'react'
import { NavLink } from 'react-router-dom'
import { apiRequest } from '../../../api/client'

type DayEndReport = {
  date: string; scheduled: number; pending: number; completed: number; cancelled: number
  revenue: string; feedback_pending: number; currency: string; sent_at: string | null; snapshot: boolean; details_available: boolean
}

type Metric = 'scheduled' | 'pending' | 'completed' | 'cancelled' | 'revenue' | 'feedback_pending'
type Row = { id: number; title: string; status: string; total_amount: string; scheduled_at: string; completed_at: string | null; expert: string | null }
type Details = { rows: Row[] | null; page: number; pages: number; total: number }
const easternDate = new Intl.DateTimeFormat('en-US', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/New_York' })
const money = (value: string, currency: string) => new Intl.NumberFormat('en-IN', { style: 'currency', currency }).format(Number(value))

export default function AdminDayEndPanel() {
  const [date, setDate] = useState('')
  const [report, setReport] = useState<DayEndReport | null>(null)
  const [error, setError] = useState('')
  const [retry, setRetry] = useState(0)
  const [metric, setMetric] = useState<Metric | null>(null)
  const [page, setPage] = useState(1)
  const [details, setDetails] = useState<Details | null>(null)
  const [detailError, setDetailError] = useState('')
  const reportDate = report?.date

  useEffect(() => {
    if (!metric || !reportDate) return
    const controller = new AbortController()
    setDetails(null)
    setDetailError('')
    const params = new URLSearchParams({ date: reportDate, metric, page: String(page) })
    void apiRequest<{ data: Details }>(`/admin/day-end?${params}`, {
      signal: controller.signal, suppressErrorToast: true,
    }).then(({ data }) => setDetails(data)).catch((failure: Error) => {
      if (!controller.signal.aborted) setDetailError(failure.message)
    })
    return () => controller.abort()
  }, [metric, reportDate, page])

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

  const metrics: [Metric, string, string | number][] = report ? [
    ['scheduled', 'Scheduled', report.scheduled], ['pending', 'Pending', report.pending], ['completed', 'Completed', report.completed],
    ['cancelled', 'Cancelled', report.cancelled], ['revenue', 'Task revenue', money(report.revenue, report.currency)],
    ['feedback_pending', 'Feedback pending', report.feedback_pending],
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
      <input type="date" value={date || report?.date || ''} onChange={(event) => { setDate(event.target.value); setMetric(null); setPage(1) }} />
    </label>
    {error && <div role="alert">{error} <button className="button" type="button" onClick={() => setRetry((value) => value + 1)}>Retry</button></div>}
    {!report && !error && <p role="status">Loading day-end report…</p>}
    {report && <>
      <dl className="workspace-metrics">
        {metrics.map(([key, label, value]) => <div key={key}>
          <dt>{label}</dt><dd>{report.details_available
            ? <button className="button" type="button" aria-label={`View ${label.toLowerCase()} details`} aria-expanded={metric === key}
                onClick={() => { setMetric(metric === key ? null : key); setPage(1) }}>{value}</button>
            : value}</dd>
        </div>)}
      </dl>
      <p>{report.sent_at ? 'Email sent' : report.snapshot ? 'Snapshot saved · Email pending' : 'Live figures'} · Revenue is the recorded value of completed tasks.</p>
      {!report.details_available && <p>This snapshot was saved before task details were recorded.</p>}
      {metric && <section aria-labelledby="day-end-details">
        <h3 id="day-end-details">{metrics.find(([key]) => key === metric)?.[1]} details</h3>
        {detailError && <p role="alert">{detailError}</p>}
        {!detailError && !details && <p role="status">Loading tasks…</p>}
        {details?.rows?.length === 0 && <p>No tasks in this category.</p>}
        {details?.rows && details.rows.length > 0 && <>
          <div className="table-responsive"><table className="table">
            <thead><tr><th>Task</th><th>Status</th><th>Expert</th><th>Scheduled (ET)</th>
              {metric === 'revenue' && <th>Amount</th>}{metric === 'feedback_pending' && <th>Waiting since (ET)</th>}</tr></thead>
            <tbody>{details.rows.map(row => <tr key={row.id}>
              <th scope="row">#{row.id} {row.title}</th><td>{row.status || '—'}</td><td>{row.expert || 'Unassigned'}</td>
              <td>{easternDate.format(new Date(row.scheduled_at))}</td>
              {metric === 'revenue' && <td>{money(row.total_amount, report.currency)}</td>}
              {metric === 'feedback_pending' && <td>{row.completed_at ? easternDate.format(new Date(row.completed_at)) : 'No end recorded'}</td>}
            </tr>)}</tbody>
          </table></div>
          <div className="workspace-actions">
            <button className="button" type="button" disabled={details.page <= 1} onClick={() => setPage(details.page - 1)}>Previous</button>
            <span>Page {details.page} of {details.pages} · {details.total} tasks</span>
            <button className="button" type="button" disabled={details.page >= details.pages} onClick={() => setPage(details.page + 1)}>Next</button>
          </div>
        </>}
      </section>}
    </>}
  </section>
}
