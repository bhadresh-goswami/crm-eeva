import { useEffect, useState, type FormEvent } from 'react'
import { apiRequest } from '../../api/client'
import { easternScheduled, reports, type Column, type Options, type Report, type ReportRow } from './adminReportDefinitions'
import exportAdminReport from './exportAdminReport'
import './adminReports.css'

type Result = { rows: ReportRow[]; total: number; pages: number; page: number; amount: string | null }
type Filter = { key: string; label: string; type?: 'date' | 'search'; options?: string }
const formatInr = new Intl.NumberFormat('en-IN', { style: 'currency', currency: 'INR' })
const directoryStatuses = { clients: 'client_statuses', contacts: 'contact_statuses', candidates: 'candidate_statuses' } as const

const reportFilters = (report: Report): Filter[] => {
  const directory = report === 'clients' || report === 'contacts' || report === 'candidates'
  const fields: Filter[] = [
    { key: 'search', label: 'Search', type: 'search' },
    { key: 'from', label: directory ? 'Created from' : 'Scheduled from (ET)', type: 'date' },
    { key: 'to', label: directory ? 'Created through' : 'Scheduled through (ET)', type: 'date' },
    { key: 'client', label: 'Client', options: 'clients' },
  ]
  if (directory) return [...fields, { key: 'directory_status', label: 'Status', options: directoryStatuses[report] }]
  fields.push({ key: 'employee', label: 'Employee', options: 'employees' },
    { key: 'type', label: 'Task type', options: 'types' }, { key: 'status', label: 'Task status', options: 'statuses' })
  if (report === 'workload') fields.push({ key: 'directory_status', label: 'Employee status', options: 'employee_statuses' })
  if (report === 'tasks' || report === 'feedback') fields.push({ key: 'rating', label: 'Overall rating', options: 'ratings' })
  if (report === 'tasks' || report === 'revenue') fields.push({ key: 'payment_status', label: 'Payment status', options: 'payment_statuses' })
  return fields
}

const display = (row: ReportRow, column: Column) => {
  const value = row[column.key]
  if (value === null || value === undefined || value === '') return '—'
  if (column.type === 'scheduled') return easternScheduled(value)
  if (column.type === 'money') return formatInr.format(Number(value))
  return String(value)
}

function ReportWorkspace({ report, options }: { report: Report; options: Options }) {
  const definition = reports[report]
  const fields = reportFilters(report)
  const [draft, setDraft] = useState<Record<string, string>>({})
  const [applied, setApplied] = useState<Record<string, string>>({})
  const [result, setResult] = useState<Result | null>(null)
  const [page, setPage] = useState(1)
  const [revision, setRevision] = useState(0)
  const [error, setError] = useState('')
  const [exportError, setExportError] = useState('')
  const [exporting, setExporting] = useState(false)

  useEffect(() => {
    const controller = new AbortController()
    const query = new URLSearchParams({ report, ...applied, page: String(page) })
    void apiRequest<{ data: Result }>(`/admin/reporting?${query}`, {
      signal: controller.signal, suppressErrorToast: true,
    }).then(({ data }) => setResult(data)).catch((failure: Error) => {
      if (!controller.signal.aborted) setError(failure.message)
    })
    return () => controller.abort()
  }, [report, applied, page, revision])

  const clearResult = () => {
    setResult(null)
    setError('')
    setExportError('')
  }

  const changePage = (next: number) => {
    clearResult()
    setPage(next)
  }

  const apply = (event: FormEvent) => {
    event.preventDefault()
    setApplied(Object.fromEntries(Object.entries(draft).map(([key, value]) => [key, value.trim()]).filter(([, value]) => value)))
    changePage(1)
  }

  const exportRows = async () => {
    const query = new URLSearchParams({ report, ...applied, export: '1' })
    setExporting(true)
    setExportError('')
    try {
      const { data } = await apiRequest<{ data: Result }>(`/admin/reporting?${query}`, { suppressErrorToast: true })
      const filterLabels: [string, string][] = fields.filter(field => applied[field.key]).map(field => {
        const value = applied[field.key]
        return [field.label, options[field.options ?? '']?.find(option => String(option.id) === value)?.name ?? value]
      })
      await exportAdminReport(report, data.rows, filterLabels)
    } catch (failure) {
      setExportError(failure instanceof Error ? failure.message : 'Unable to export the workbook.')
    } finally {
      setExporting(false)
    }
  }

  return <section className="workspace-panel admin-report" aria-labelledby="admin-report-title">
    <div className="workspace-panel__heading">
      <div><h2 id="admin-report-title">{definition.label}</h2><p>{definition.description}</p></div>
      <button className="button button--primary" type="button" disabled={exporting || !result}
        onClick={() => void exportRows()}>{exporting ? 'Building workbook…' : 'Export Excel (.xlsx)'}</button>
    </div>
    <form className="admin-report__filters" onSubmit={apply}>
      {fields.map(field => <label className="workspace-field" key={field.key}>
        {field.label}
        {field.options ? <select value={draft[field.key] ?? ''} onChange={event => setDraft({ ...draft, [field.key]: event.target.value })}>
          <option value="">All</option>
          {options[field.options]?.map(option => <option key={option.id} value={option.id}>{option.name}</option>)}
        </select> : <input type={field.type} value={draft[field.key] ?? ''} maxLength={160}
          onChange={event => setDraft({ ...draft, [field.key]: event.target.value })} />}
      </label>)}
      <div className="workspace-actions admin-report__filter-actions">
        <button className="button button--primary" type="submit">Apply filters</button>
        <button className="button" type="button" onClick={() => { setDraft({}); setApplied({}); changePage(1) }}>Reset</button>
      </div>
    </form>
    {error && <p role="alert">{error} <button className="button" onClick={() => { clearResult(); setRevision(value => value + 1) }}>Retry</button></p>}
    {exportError && <p role="alert">{exportError}</p>}
    {!result && !error && <p role="status">Loading report…</p>}
    {result && <>
      <p role="status"><strong>{result.total.toLocaleString()} records</strong>
        {result.amount !== null && <> · <strong>{formatInr.format(Number(result.amount))}</strong> task revenue</>}</p>
      {result.rows.length ? <div className="admin-report__table" tabIndex={0} role="region" aria-label={`${definition.label} results`}>
        <table className="table">
          <thead><tr>{definition.columns.map(column => <th scope="col" key={column.key}>{column.label}</th>)}</tr></thead>
          <tbody>{result.rows.map(row => <tr key={row.id}>{definition.columns.map(column => {
            const value = display(row, column)
            return <td key={column.key}>{value.length > 160
              ? <details><summary>{value.slice(0, 100)}…</summary><p>{value}</p></details> : value}</td>
          })}</tr>)}</tbody>
        </table>
      </div> : <p>No records match these filters.</p>}
      {result.pages > 1 && <div className="workspace-actions admin-report__pagination">
        <button className="button" disabled={result.page <= 1} onClick={() => changePage(result.page - 1)}>Previous</button>
        <span>Page {result.page} of {result.pages}</span>
        <button className="button" disabled={result.page >= result.pages} onClick={() => changePage(result.page + 1)}>Next</button>
      </div>}
    </>}
  </section>
}

export default function AdminReportsPage() {
  const [report, setReport] = useState<Report>('tasks')
  const [options, setOptions] = useState<Options>({})
  const [optionsError, setOptionsError] = useState('')
  const [optionsRevision, setOptionsRevision] = useState(0)
  useEffect(() => {
    const controller = new AbortController()
    void apiRequest<{ data: Options }>('/admin/reporting/filters', {
      signal: controller.signal, suppressErrorToast: true,
    }).then(({ data }) => setOptions({ ...data, ratings: [
      { id: 'rated', name: 'Rated' }, { id: 'unrated', name: 'Unrated' },
      { id: '3', name: '3 or higher' }, { id: '4', name: '4 or higher' }, { id: '5', name: '5' },
    ] })).catch((failure: Error) => {
      if (!controller.signal.aborted) setOptionsError(failure.message)
    })
    return () => controller.abort()
  }, [optionsRevision])

  return <div className="page-container admin-reports">
    <header><h1>Admin Reports</h1></header>
    <nav className="admin-reports__navigation" aria-label="Report categories">
      {(Object.keys(reports) as Report[]).map(key => <button className="button" aria-pressed={report === key}
        key={key} type="button" onClick={() => setReport(key)}>{reports[key].label}</button>)}
    </nav>
    {optionsError && <p role="alert">{optionsError}
      <button className="button" onClick={() => { setOptionsError(''); setOptionsRevision(value => value + 1) }}>Reload filter options</button></p>}
    <ReportWorkspace key={report} report={report} options={options} />
  </div>
}
