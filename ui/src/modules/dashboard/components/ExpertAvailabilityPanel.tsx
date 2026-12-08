import { useEffect, useState } from 'react'
import { apiRequest } from '../../../api/client'

type Availability = {
  id: number; name: string; running_id: number | null; running_title: string | null
  next_start: string | null; minutes_since_end: number | null
}

const easternDate = new Intl.DateTimeFormat('en-US', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'America/New_York' })

export default function ExpertAvailabilityPanel() {
  const [rows, setRows] = useState<Availability[] | null>(null)
  const [error, setError] = useState('')
  useEffect(() => {
    const controller = new AbortController()
    let busy = false
    const load = async () => {
      if (busy) return
      busy = true
      try {
        const { data } = await apiRequest<{ data: Availability[] }>('/manager/expert-availability', {
          signal: controller.signal, suppressErrorToast: true,
        })
        setRows(data)
        setError('')
      } catch (failure) {
        if (!controller.signal.aborted) setError(failure instanceof Error ? failure.message : 'Unable to refresh availability.')
      } finally { busy = false }
    }
    void load()
    const timer = window.setInterval(() => void load(), 30_000)
    return () => { controller.abort(); window.clearInterval(timer) }
  }, [])

  return <section className="workspace-panel" aria-labelledby="manager-availability">
    <h2 id="manager-availability">Expert availability</h2>
    {error && <p role="status">{rows ? 'Showing the last available data. ' : ''}{error}</p>}
    {!rows && !error && <p role="status">Loading availability…</p>}
    {rows?.length === 0 && <p>No active experts.</p>}
    {rows && rows.length > 0 && <div className="table-responsive">
      <table className="table"><thead><tr><th>Expert</th><th>Current task</th><th>Next scheduled task (ET)</th><th>Time since last task ended</th></tr></thead>
      <tbody>{rows.map(row => <tr key={row.id}>
        <th scope="row">{row.name}</th>
        <td>{row.running_id ? `#${row.running_id} ${row.running_title ?? ''}` : 'No active task'}</td>
        <td>{row.next_start ? easternDate.format(new Date(row.next_start)) : 'None scheduled'}</td>
        <td>{row.minutes_since_end === null ? 'No end recorded' : `${Math.floor(row.minutes_since_end / 60)}h ${row.minutes_since_end % 60}m`}</td>
      </tr>)}</tbody></table>
    </div>}
  </section>
}
