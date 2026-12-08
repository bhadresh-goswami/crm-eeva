import { useEffect, useState, type FormEvent } from 'react'
import { apiRequest } from '../../api/client'

type TaskType = { id: number; name: string; status: 'active' | 'inactive'; template_key: string }
type Lookup = { id: number; name: string }
type Catalog = { types: TaskType[]; templates: Record<string, string>; roles: Lookup[]; statuses: Lookup[] }
const blank: TaskType = { id: 0, name: '', status: 'active', template_key: '' }

export default function AdminTaskTypesPage() {
  const [catalog, setCatalog] = useState<Catalog | null>(null)
  const [entry, setEntry] = useState<TaskType>(blank)
  const [error, setError] = useState('')
  const [status, setStatus] = useState('')
  const [busy, setBusy] = useState(false)
  const [revision, setRevision] = useState(0)
  useEffect(() => {
    const controller = new AbortController()
    void apiRequest<{ data: Catalog }>('/admin/task-catalog', {
      signal: controller.signal, suppressErrorToast: true,
    }).then(({ data }) => setCatalog(data)).catch((failure: Error) => {
      if (!controller.signal.aborted) setError(failure.message)
    })
    return () => controller.abort()
  }, [revision])

  const save = async (event: FormEvent) => {
    event.preventDefault()
    setBusy(true)
    setError('')
    setStatus('')
    try {
      await apiRequest('/admin/task-catalog', { method: 'POST', body: JSON.stringify(entry), suppressErrorToast: true })
      setEntry(blank)
      setStatus('Task type saved.')
      setRevision((value) => value + 1)
    } catch (failure) {
      setError(failure instanceof Error ? failure.message : 'Unable to save the task type.')
    } finally {
      setBusy(false)
    }
  }

  return <div className="page-container">
    <section className="workspace-panel" aria-labelledby="catalog-title">
      <div className="workspace-panel__heading"><h1 id="catalog-title">Task types and feedback</h1></div>
      {error && <p role="alert">{error}</p>}
      {status && <p role="status">{status}</p>}
      {!catalog && (error
        ? <button className="button" onClick={() => { setError(''); setRevision((value) => value + 1) }}>Retry</button>
        : <p role="status">Loading task types…</p>)}
      {catalog && <>
        <form className="workspace-form" onSubmit={(event) => void save(event)} id="task-type-form">
          <h2>{entry.id ? `Edit task type #${entry.id}` : 'Create a task type'}</h2>
          <label className="workspace-field">Name<input value={entry.name} required maxLength={100} onChange={(event) => setEntry({ ...entry, name: event.target.value })} /></label>
          <label className="workspace-field">Status<select value={entry.status} onChange={(event) => setEntry({ ...entry, status: event.target.value as TaskType['status'] })}><option value="active">Active</option><option value="inactive">Inactive</option></select></label>
          <label className="workspace-field">Feedback template<select value={entry.template_key} onChange={(event) => setEntry({ ...entry, template_key: event.target.value })}><option value="">Use task type default</option>{Object.entries(catalog.templates).map(([key, label]) => <option key={key} value={key}>{label}</option>)}</select></label>
          <div className="workspace-actions">
            <button className="button" disabled={busy} type="submit">Save task type</button>
            {entry.id > 0 && <button className="button" disabled={busy} type="button" onClick={() => { setEntry(blank); setError('') }}>Cancel edit</button>}
          </div>
        </form>
        <ul className="workspace-catalog">
          {catalog.types.map((type) => <li key={type.id}>
            <strong>{type.name}</strong><span>{type.status}</span><span>{catalog.templates[type.template_key] ?? 'No feedback template'}</span>
            <button type="button" className="button" disabled={busy} aria-label={`Edit ${type.name}`} onClick={() => {
              setEntry(type); setError(''); setStatus('')
              const form = document.getElementById('task-type-form')
              form?.scrollIntoView({ block: 'nearest' })
              form?.querySelector('input')?.focus({ preventScroll: true })
            }}>Edit</button>
          </li>)}
        </ul>
      </>}
    </section>
    {catalog && <section className="workspace-panel" aria-labelledby="lookups-title">
      <h2 id="lookups-title">System lookups</h2>
      <div className="workspace-actions">
        <details><summary>User roles</summary><ul>{catalog.roles.map((item) => <li key={item.id}>{item.name}</li>)}</ul></details>
        <details><summary>Task statuses</summary><ul>{catalog.statuses.map((item) => <li key={item.id}>{item.name}</li>)}</ul></details>
      </div>
    </section>}
  </div>
}
