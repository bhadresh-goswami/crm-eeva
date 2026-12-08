import { useEffect, useState } from 'react'
import { apiRequest } from '../../../api/client'

type Job = {
  job: string; started_at: string; finished_at: string | null; status: string
  expired_count: number; last_expired_at: string | null
}
type Health = { jobs: Job[]; email: { report_date: string; sent_at: string | null } | null }

const jobs = [
  { key: 'task_alerts', label: 'Task alerts', staleMinutes: 5 },
  { key: 'admin_day_end', label: 'Day-end report', staleMinutes: 45 },
]
const labels: Record<string, string> = {
  running: 'Running', ok: 'Healthy', retrying: 'Retrying delivery', failed: 'Failed',
  push_unconfigured: 'Browser push needs configuration', email_unconfigured: 'Email recipients need configuration',
  email_sent: 'Email sent', waiting: 'Waiting for delivery',
}
const asUtc = (value: string) => new Date(value.replace(' ', 'T') + 'Z')
const eastern = new Intl.DateTimeFormat('en-US', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/New_York' })
const time = (value: string | null) => value ? eastern.format(asUtc(value)) : '—'

export default function DeliveryHealthPanel() {
  const [health, setHealth] = useState<Health | null>(null)
  const [error, setError] = useState('')
  const [revision, setRevision] = useState(0)
  useEffect(() => {
    const controller = new AbortController()
    void apiRequest<{ data: Health }>('/admin/delivery-health', {
      signal: controller.signal, suppressErrorToast: true,
    }).then(({ data }) => { setHealth(data); setError('') }).catch((failure: Error) => {
      if (!controller.signal.aborted) setError(failure.message)
    })
    return () => controller.abort()
  }, [revision])

  return <section className="workspace-panel" aria-labelledby="delivery-health">
    <div className="workspace-panel__heading">
      <h2 id="delivery-health">Delivery health</h2>
      <button className="button" type="button" onClick={() => setRevision(value => value + 1)}>Refresh</button>
    </div>
    {error && <p role="alert">{error}</p>}
    {!health && !error && <p role="status">Loading job status…</p>}
    {health && <>
      <dl className="workspace-metrics">
        {jobs.map(({ key, label, staleMinutes }) => {
          const job = health.jobs.find(item => item.job === key)
          const stale = job && Date.now() - asUtc(job.started_at).getTime() > staleMinutes * 60_000
          return <div key={key}>
            <dt>{label}</dt>
            <dd>{job ? labels[job.status] ?? job.status : 'No run recorded'}</dd>
            {job && <p>Last run (ET) · {time(job.started_at)}{stale ? ' · Check schedule' : ''}</p>}
            {key === 'task_alerts' && job && <p>Expired browser subscriptions · {job.expired_count}
              {job.last_expired_at ? ` · Last at ${time(job.last_expired_at)} ET` : ''}</p>}
          </div>
        })}
        <div><dt>Latest report email</dt><dd>{health.email?.sent_at ? 'Sent' : health.email ? 'Pending' : 'No report recorded'}</dd>
          {health.email && <p>{health.email.report_date}{health.email.sent_at ? ` · ${time(health.email.sent_at)} ET` : ''}</p>}</div>
      </dl>
    </>}
  </section>
}
