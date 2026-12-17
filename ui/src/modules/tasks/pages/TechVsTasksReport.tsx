import FinalOutcome from '../components/FinalOutcome'
import { easternDate } from '../../../utils/timezone'
import { taskTypeLabel } from '../../../utils/taskTypeLabels'
import { useEffect, useMemo, useState } from 'react'
import { BsDownload } from 'react-icons/bs'
import {
  getTaskFilterOptions,
  getTechVsTaskDetails,
  getTechVsTasksSummary,
  type TechVsTaskDetailRow,
  type TechVsTasksSummaryRow,
} from '../api/tasksApi'

type SelectOption = {
  id: number | string
  name: string
}

type ReportFilters = {
  candidate_id: string
  expert_id: string
  task_type_id: string
  client_id: string
  status: string
  from_date: string
  to_date: string
  limit: number
  page: number
}

type SortDirection = 'asc' | 'desc'
type SortableKey = keyof Pick<
  TechVsTaskDetailRow,
  | 'task_id'
  | 'candidate_name'
  | 'client_company'
  | 'task_type'
  | 'status'
  | 'task_date'
  | 'est_time'
  | 'duration'
  | 'feedback_status'
  | 'average_score'
  | 'assigned_by'
>

const today = new Date(easternDate()+'T12:00:00Z')
const toDateDefault = today.toISOString().slice(0, 10)
const from = new Date(today)
from.setUTCDate(from.getUTCDate() - 30)
const fromDateDefault = from.toISOString().slice(0, 10)

const rate=(success:number,failed:number)=>success+failed ? Math.round(100*success/(success+failed))+'%' : '—'
const MODAL_PAGE_SIZE = 10

const TechVsTasksReport = () => {
  const [filters, setFilters] = useState<ReportFilters>({ candidate_id: '', expert_id: '', task_type_id: '', client_id: '', status: '', from_date: fromDateDefault, to_date: toDateDefault, limit: 10, page: 1 })
  const [options, setOptions] = useState<{ candidates: SelectOption[]; assignees: SelectOption[]; task_types: SelectOption[]; clients: SelectOption[] }>({ candidates: [], assignees: [], task_types: [], clients: [] })
  const [rows, setRows] = useState<TechVsTasksSummaryRow[]>([])
  const [loading, setLoading] = useState(false)
  const [lastUpdated, setLastUpdated] = useState<Date | null>(null)

  const [selected, setSelected] = useState<TechVsTasksSummaryRow | null>(null)
  const [selectedStatus, setSelectedStatus] = useState<'completed' | 'success' | 'failed' | 'other' | ''>('')
  const [detailRows, setDetailRows] = useState<TechVsTaskDetailRow[]>([])
  const [detailLoading, setDetailLoading] = useState(false)
  const [detailPage, setDetailPage] = useState(1)
  const [sortBy, setSortBy] = useState<SortableKey>('task_id')
  const [sortDirection, setSortDirection] = useState<SortDirection>('desc')

  const [failed, setFailed] = useState(false)
  const [applied,setApplied]=useState(filters)
  const [order,setOrder]=useState({sort:'',direction:'desc'})
  const [detailError,setDetailError]=useState(false)
  const refreshSummary = async (query:ReportFilters, ordering=order) => {
    setFailed(false)
    setLoading(true)
    try {
      setRows(await getTechVsTasksSummary({...query,...ordering}))
      setApplied(query)
      setOrder(ordering)
      setLastUpdated(new Date())
    } catch {
      setRows([])
      setLastUpdated(null)
      setFailed(true)
    } finally {
      setLoading(false)
    }
  }

  const loadSummary = () => refreshSummary({...filters,page:1})
  useEffect(() => {
    void getTaskFilterOptions(true)
      .then(d => setOptions({ ...d, clients: d.companies }))
      .catch(() => {})
    const initial = window.setTimeout(() => void loadSummary(), 0)
    return () => window.clearTimeout(initial)
  }, [])

  const handleOpenTaskDetails = async (expertId: number, expertName: string, status: 'completed' | 'success' | 'failed' | 'other') => {
    setSelected({ expert_id: expertId, technical_expert: expertName } as TechVsTasksSummaryRow)
    setSelectedStatus(status)
    setDetailPage(1)
    setSortBy('task_id')
    setSortDirection('desc')
    setDetailRows([])
    setDetailLoading(true)

    setDetailError(false)
    const payload = {
      ...applied, group_filter:applied.status,
      expert_id: expertId,
      expert_name: expertName,
      status,
      limit: 5000,
    }

    try {
      const response = await getTechVsTaskDetails(payload)
      setDetailRows(Array.isArray(response) ? response : [])
    } catch {
      setDetailError(true)
    } finally {
      setDetailLoading(false)
    }
  }

  const cards = useMemo(() => ({ totalHours: rows.reduce((s,r) => s + (r.completed_seconds == null ? Number(r.total_completed_hours || 0) : r.completed_seconds / 3600), 0),
    timed: rows.reduce((s,r) => s + Number(r.timed_count), 0),
    verified: rows.reduce((s,r) => s + Number(r.verified_count), 0),
    completed: rows.reduce((s, r) => s + Number(r.completed_count || 0), 0), success: rows.reduce((s, r) => s + Number(r.success_count || 0), 0), other: rows.reduce((s,r)=>s+r.other_count,0), failed: rows.reduce((s, r) => s + Number(r.failed_count || 0), 0),  }), [rows])

  const sortedDetailRows = useMemo(() => {
    const data = [...detailRows]
    data.sort((a, b) => {
      const aValue = a[sortBy]
      const bValue = b[sortBy]

      const aNum = Number(aValue)
      const bNum = Number(bValue)
      const isNumeric = !Number.isNaN(aNum) && !Number.isNaN(bNum) && String(aValue ?? '') !== '' && String(bValue ?? '') !== ''

      let base = 0
      if (isNumeric) {
        base = aNum - bNum
      } else {
        base = String(aValue ?? '').localeCompare(String(bValue ?? ''), undefined, { numeric: true, sensitivity: 'base' })
      }

      return sortDirection === 'asc' ? base : -base
    })

    return data
  }, [detailRows, sortBy, sortDirection])

  const totalDetailPages = Math.max(1, Math.ceil(sortedDetailRows.length / MODAL_PAGE_SIZE))
  const pagedDetailRows = useMemo(() => {
    const start = (detailPage - 1) * MODAL_PAGE_SIZE
    return sortedDetailRows.slice(start, start + MODAL_PAGE_SIZE)
  }, [sortedDetailRows, detailPage])

  const onSort = (key: SortableKey) => {
    setDetailPage(1)
    if (sortBy === key) {
      setSortDirection((prev) => (prev === 'asc' ? 'desc' : 'asc'))
      return
    }
    setSortBy(key)
    setSortDirection('asc')
  }

  const renderSortHeader = (label: string, key: SortableKey) => (
    <button type="button" className="btn btn-link p-0 text-decoration-none fw-semibold text-secondary" onClick={() => onSort(key)}>
      {label} {sortBy === key ? (sortDirection === 'asc' ? '▲' : '▼') : ''}
    </button>
  )

  return <div className="page-container">
    <div className="page-container__header"><div><h1 className="page-title mb-1">Tech Vs Tasks Report</h1><p className="page-description mb-0">Other includes cancellations, no-shows and reschedules. Success rate uses only successful and failed outcomes. Completed hours include all completed work.</p></div><div className="d-flex gap-2"><button className="btn btn-success btn-sm" disabled={loading || !rows.length} onClick={() => { const csv = ['Technical Expert,Completed Hrs,Timed,Verified,Completed,Success,Failed,Other,Success %', ...rows.map((r) => `${r.technical_expert},${r.total_completed_hours ?? ''},${r.timed_count ?? ''},${r.verified_count ?? ''},${r.completed_count},${r.success_count},${r.failed_count},${r.other_count},${rate(r.success_count,r.failed_count)}`)].join('\n'); const a = document.createElement('a'); a.href = URL.createObjectURL(new Blob([csv], { type: 'text/csv' })); a.download = 'tech_vs_tasks.csv'; a.click() }}><BsDownload className="me-1"/>Export Excel</button><button className="btn btn-outline-secondary btn-sm" onClick={loadSummary}>Refresh</button></div></div>
    <small className="text-muted">Last updated: {lastUpdated ? lastUpdated.toLocaleString('en-US',{timeZone:'America/New_York',timeZoneName:'short'}) : '--'}</small>
    <div className="card"><h3 className="card-title mb-3">Filters</h3><div className="row g-2 g-md-3">
      <div className="col-12 col-sm-6 col-lg-3"><label className="form-label">Candidate</label><select className="form-select" value={filters.candidate_id} onChange={(e) => setFilters((p) => ({ ...p, candidate_id: e.target.value }))}><option value="">All Candidate</option>{options.candidates.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}</select></div>
      <div className="col-12 col-sm-6 col-lg-3"><label className="form-label">Technical Expert</label><select className="form-select" value={filters.expert_id} onChange={(e) => setFilters((p) => ({ ...p, expert_id: e.target.value }))}><option value="">All Technical Expert</option>{options.assignees.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}</select></div>
      <div className="col-12 col-sm-6 col-lg-3"><label className="form-label">Task Type</label><select className="form-select" value={filters.task_type_id} onChange={(e) => setFilters((p) => ({ ...p, task_type_id: e.target.value }))}><option value="">All Task Type</option>{options.task_types.map((o) => <option key={o.id} value={o.id}>{taskTypeLabel(o.name, o.id)}</option>)}</select></div>
      <div className="col-12 col-sm-6 col-lg-3"><label className="form-label">Client Company</label><select className="form-select" value={filters.client_id} onChange={(e) => setFilters((p) => ({ ...p, client_id: e.target.value }))}><option value="">All Client Company</option>{options.clients.map((o) => <option key={o.id} value={o.id}>{o.name}</option>)}</select></div>
      <div className="col-12 col-sm-6 col-lg-3"><label className="form-label">Status</label><select className="form-select" value={filters.status} onChange={(e) => setFilters((p) => ({ ...p, status: e.target.value }))}><option value="">All Status</option><option value="completed">Completed</option><option value="success">Success</option><option value="failed">Failed</option><option value="other">Other</option></select></div>
      <div className="col-12 col-sm-6 col-lg-3"><label className="form-label">From Date</label><input type="date" className="form-control" value={filters.from_date} onChange={(e) => setFilters((p) => ({ ...p, from_date: e.target.value }))}/></div>
      <div className="col-12 col-sm-6 col-lg-3"><label className="form-label">To Date</label><input type="date" className="form-control" value={filters.to_date} onChange={(e) => setFilters((p) => ({ ...p, to_date: e.target.value }))}/></div>
      <div className="col-12 d-flex gap-2 justify-content-end mt-2"><button className="btn btn-primary btn-sm" onClick={loadSummary}>Apply Filter</button><button className="btn btn-outline-secondary btn-sm" onClick={() => { const defaults={ candidate_id: '', expert_id: '', task_type_id: '', client_id: '', status: '', from_date: fromDateDefault, to_date: toDateDefault, limit: 10, page: 1 }; setFilters(defaults); void refreshSummary(defaults,{sort:"",direction:"desc"}) }}>Reset</button></div>
    </div></div>
    {failed ? <div role="alert" className="alert alert-danger">Unable to load Tech Vs Tasks. <button className="btn btn-link" onClick={loadSummary}>Retry</button></div> : <>
    {cards.completed > 0 && <p className="alert alert-info">{rows.some(r=>r.timed_count == null)
      ? 'Hours may be partial. Update the reports API to see coverage.'
      : <>Hours on this page include {cards.verified} verified and {cards.timed - cards.verified} estimated tasks. {cards.completed - cards.timed} excluded. Estimates require recorded start and end times that match stored whole minutes.</>}</p>}
    <div className="metric-grid">{[{l:'Completed hours on page',v:cards.completed && !rows.some(r=>r.total_completed_hours != null) ? 'No timed tasks' : cards.totalHours.toFixed(2)},{l:'Completed Tasks',v:cards.completed},{l:'Success Tasks',v:cards.success},{l:'Failed Tasks',v:cards.failed},{l:'Other',v:cards.other},{l:'Success Ratio',v:rate(cards.success,cards.failed)}].map((c)=><div key={c.l} className={c.l==='Other'?'card bg-warning-subtle border-warning text-warning-emphasis':'card'}><div className="metric-card__title">{c.l}</div><div className="metric-card__value">{c.v}</div></div>)}</div>
    <div className="table-card"><div className="d-flex justify-content-end align-items-center gap-2 p-2"><small className="text-muted">Rows:</small><select className="form-select form-select-sm" style={{ width: 90 }} value={String(filters.limit)} onChange={(e) => setFilters((p) => ({ ...p, limit: Number(e.target.value), page: 1 }))}><option value="10">10</option><option value="50">50</option><option value="100">100</option><option value="200">200</option></select><button className="btn btn-primary btn-sm" onClick={loadSummary}>Apply</button></div><div className="table-wrapper manager-reports-table__wrapper"><table className="table table-hover table-bordered align-middle manager-reports-table mb-0"><thead><tr>{[['technical_expert','Technical Expert'],['total_completed_hours','Total Completed Hrs'],['completed_count','Completed'],['success_count','Success'],['failed_count','Failed'],['other_count','Other'],['success_ratio','Success %']].map(([sort,label])=>
      <th key={sort}><button type="button" className="manager-sort" disabled={loading} onClick={()=>void refreshSummary({...applied,page:1},{sort,direction:order.sort===sort && order.direction==='asc'?'desc':'asc'})}>{label} {order.sort===sort?(order.direction==='asc'?'↑':'↓'):'↕'}</button></th>) }</tr></thead><tbody>{loading ? <tr><td colSpan={7} className="text-center">Loading...</td></tr> : rows.length===0 ? <tr><td colSpan={7} className="text-center">No records found for selected filters.</td></tr> : rows.map((r) => <tr key={r.expert_id}><td>{r.technical_expert}</td><td className="text-center">{r.total_completed_hours == null ? (r.completed_count ? 'No timed tasks' : '0.00') : r.total_completed_hours.toFixed(2)}
        {r.timed_count != null && r.completed_count > 0 && <small className="d-block text-muted">{r.timed_count}/{r.completed_count} timed · {r.timed_count - Number(r.verified_count)} estimated</small>}</td><td className="text-center"><button type="button" className="badge bg-primary-subtle text-primary border-0" style={{ cursor: 'pointer', transition: 'transform 0.15s ease, opacity 0.15s ease' }} onMouseEnter={(e) => { e.currentTarget.style.opacity = '0.85'; e.currentTarget.style.transform = 'scale(1.05)' }} onMouseLeave={(e) => { e.currentTarget.style.opacity = '1'; e.currentTarget.style.transform = 'scale(1)' }} title="View completed tasks" onClick={() => handleOpenTaskDetails(r.expert_id, r.technical_expert, 'completed')}>{r.completed_count}</button></td><td className="text-center"><button type="button" className="badge bg-success-subtle text-success border-0" style={{ cursor: 'pointer', transition: 'transform 0.15s ease, opacity 0.15s ease' }} onMouseEnter={(e) => { e.currentTarget.style.opacity = '0.85'; e.currentTarget.style.transform = 'scale(1.05)' }} onMouseLeave={(e) => { e.currentTarget.style.opacity = '1'; e.currentTarget.style.transform = 'scale(1)' }} title="View success tasks" onClick={() => handleOpenTaskDetails(r.expert_id, r.technical_expert, 'success')}>{r.success_count}</button></td><td className="text-center"><button type="button" className="badge bg-danger-subtle text-danger border-0" style={{ cursor: 'pointer', transition: 'transform 0.15s ease, opacity 0.15s ease' }} onMouseEnter={(e) => { e.currentTarget.style.opacity = '0.85'; e.currentTarget.style.transform = 'scale(1.05)' }} onMouseLeave={(e) => { e.currentTarget.style.opacity = '1'; e.currentTarget.style.transform = 'scale(1)' }} title="View failed tasks" onClick={() => handleOpenTaskDetails(r.expert_id, r.technical_expert, 'failed')}>{r.failed_count}</button></td>
      <td className="text-center"><button type="button" className="badge bg-warning text-dark border-0" title="View other tasks" onClick={()=>handleOpenTaskDetails(r.expert_id,r.technical_expert,'other')}>{r.other_count}</button></td><td className="text-center fw-semibold">{rate(r.success_count,r.failed_count)}</td></tr>)}</tbody></table></div></div>

    <div className="d-flex gap-3 justify-content-end">
      <button disabled={loading||applied.page<=1} onClick={()=>void refreshSummary({...applied,page:applied.page-1})}>Previous</button>
      Page {applied.page}
      <button disabled={loading||rows.length<applied.limit} onClick={()=>void refreshSummary({...applied,page:applied.page+1})}>Next</button>
    </div>
    </>}
    {selected ? <>
      <div className="modal-backdrop fade show" onClick={() => setSelected(null)} />
      <div className="modal fade show d-block" tabIndex={-1} role="dialog" aria-modal="true">
        <div className="modal-dialog modal-xl modal-dialog-scrollable">
          <div className="modal-content">
            <div className="modal-header"><h5 className="modal-title">{`${selected.technical_expert || 'Technical Expert'} - ${selectedStatus ? `${selectedStatus.charAt(0).toUpperCase()}${selectedStatus.slice(1)}` : 'Task'} Tasks`}</h5><button className="btn-close" onClick={() => setSelected(null)} /></div>
            <div className="modal-body">
              <div className="table-responsive"><table className="table table-hover table-bordered align-middle table-sm"><thead className="table-light"><tr><th>{renderSortHeader('Task ID', 'task_id')}</th><th>{renderSortHeader('Candidate Name', 'candidate_name')}</th><th>{renderSortHeader('Client Company', 'client_company')}</th><th>{renderSortHeader('Task Type', 'task_type')}</th><th>{renderSortHeader('Status', 'status')}</th><th>{renderSortHeader('Task Date', 'task_date')}</th><th>{renderSortHeader('ET Time', 'est_time')}</th><th>{renderSortHeader('Minutes', 'duration')}</th><th>{renderSortHeader('Feedback Status', 'feedback_status')}</th><th>{renderSortHeader('Average Score', 'average_score')}</th><th>{renderSortHeader('Assigned By', 'assigned_by')}</th><th>Final status and comment</th></tr></thead><tbody>{detailLoading ? <tr><td colSpan={12} className="text-center">Loading...</td></tr> : detailError ? <tr><td colSpan={12}>Unable to load details. Close and retry.</td></tr> : pagedDetailRows.length === 0 ? <tr><td colSpan={12} className="text-center">No {selectedStatus || ''} tasks found</td></tr> : pagedDetailRows.map((r) => <tr key={r.task_id}><td>{r.task_id}</td><td>{r.candidate_name}</td><td>{r.client_company}</td><td>{taskTypeLabel(r.task_type)}</td><td>{r.status}</td><td>{r.task_date}</td><td>{r.est_time}</td><td>{r.duration ?? '—'}{r.estimated && ' (estimated)'}</td><td>{r.feedback_status}</td><td>{r.average_score ?? '--'}</td><td>{r.assigned_by}</td>
                <td style={{minWidth:220,whiteSpace:'normal',overflowWrap:'anywhere'}}>
                  {r.outcome && <><strong>{r.outcome==='failed'?'Failed':'Success'} {r.reason}</strong>
                    <div>{r.final_comment}</div><small>{r.author} · {r.actor_role} · {r.reviewed_at}</small></>}
                  {r.status.toLowerCase()==='completed' && <div><FinalOutcome taskId={r.task_id} onSaved={()=>{setSelected(null);void refreshSummary(applied)}}/></div>}
                </td></tr>)}</tbody></table></div>
              {!detailLoading && sortedDetailRows.length > 0 ? <div className="d-flex justify-content-between align-items-center mt-3"><small className="text-muted">Page {detailPage} of {totalDetailPages}</small><div className="d-flex gap-2"><button className="btn btn-outline-secondary btn-sm" disabled={detailPage <= 1} onClick={() => setDetailPage((p) => Math.max(1, p - 1))}>Previous</button><button className="btn btn-outline-secondary btn-sm" disabled={detailPage >= totalDetailPages} onClick={() => setDetailPage((p) => Math.min(totalDetailPages, p + 1))}>Next</button></div></div> : null}
            </div>
          </div>
        </div>
      </div>
    </> : null}
  </div>
}

export default TechVsTasksReport
