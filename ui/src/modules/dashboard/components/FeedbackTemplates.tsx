import { useState } from 'react'
import { apiRequest } from '../../../api/client'

type Catalog = {
  types: { id: number; name: string; template_key: string | null }[]
  templates: Record<string, string>
}

export default function FeedbackTemplates() {
  const [catalog, setCatalog] = useState<Catalog>()
  const [draft, setDraft] = useState<Record<number, string>>({})
  const [busy, setBusy] = useState(false)
  const [message, setMessage] = useState('')

  async function request(id?: number) {
    setBusy(true)
    setMessage('')
    try {
      const response = await apiRequest<{ data: Catalog }>('/admin/feedback-templates', id ? {
        method: 'POST', body: JSON.stringify({ task_type_id: id, template_key: draft[id] }),
      } : {})
      setCatalog(response.data)
      if (id) setMessage(`Saved template for task type #${id}.`)
    } catch (error) {
      setMessage(error instanceof Error ? error.message : 'Unable to load feedback templates.')
    } finally {
      setBusy(false)
    }
  }

  return <details className="card p-3 my-3" onToggle={event => {
    if (event.currentTarget.open && !catalog && !busy) void request()
  }}>
    <summary className="fw-bold">Feedback templates</summary>
    <p className="mt-2">Changes apply to pending and future feedback. Submitted evaluations retain their original template.</p>
    <div role="status">{busy ? 'Loading…' : message}</div>
    {catalog?.types.map(type => <div className="row align-items-center g-2 mb-2" key={type.id}>
      <label className="col-md-6" htmlFor={`template-${type.id}`}>#{type.id} · {type.name}</label>
      <div className="col-md-4"><select className="form-select" id={`template-${type.id}`} disabled={busy}
        value={draft[type.id] ?? type.template_key ?? ''}
        onChange={event => setDraft({ ...draft, [type.id]: event.target.value })}>
        <option value="">No feedback required</option>
        {Object.entries(catalog.templates).map(([key, name]) => <option key={key} value={key}>{name}</option>)}
      </select></div>
      <div className="col-md-2"><button className="btn btn-primary" disabled={busy || draft[type.id] === undefined || draft[type.id] === (type.template_key ?? '')}
        onClick={() => void request(type.id)}>Save</button></div>
    </div>)}
  </details>
}
