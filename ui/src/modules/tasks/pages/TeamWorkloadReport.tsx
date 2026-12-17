import { apiRequest } from '../../../api/client'
import { useEffect, useMemo, useState } from 'react'
import { BsArrowDownUp, BsDownload } from 'react-icons/bs'
import PageContainer from '../../../shared/components/PageContainer'
import ManagerWorkspaceHeader from '../../../shared/components/ManagerWorkspaceHeader'
import { useAuth } from '../../../context/AuthContext'


import { easternDate } from '../../../utils/timezone'
import { defaultWorkloadRange, parseDateOnly, readWorkload, type WorkloadCounts } from './workloadResponse'

type WorkloadHealth = {
  label: 'Well Utilized' | 'Moderately Utilized' | 'Under Utilized'
  className: string
}

type WorkloadRow = WorkloadCounts & {
  expectedCapacityMinutes: number
  workloadPercentage: number
  workloadHealth: WorkloadHealth
}

type SortKey = keyof WorkloadCounts | 'workloadPercentage'

type SortState = {
  key: SortKey
  direction: 'asc' | 'desc'
}

const pageSizes = [10, 25, 50, 100]
const minutesPerWorkingDay = 480
const minimumMonthlyWorkingDays = 20
const csvEscape = (value: string | number) => `"${String(value).replaceAll('"', '""')}"`

const getWorkloadHealth = (percentage: number): WorkloadHealth => {
  if (percentage >= 80) return { label: 'Well Utilized', className: 'bg-success-subtle text-success' }
  if (percentage >= 60) return { label: 'Moderately Utilized', className: 'bg-warning-subtle text-warning' }
  return { label: 'Under Utilized', className: 'bg-danger-subtle text-danger' }
}

const getWorkloadPercentage = (workMinutes: number, expectedCapacityMinutes: number) => {
  if (expectedCapacityMinutes <= 0) return 0
  return Math.round((workMinutes / expectedCapacityMinutes) * 10000) / 100
}

const getWorkingDaysInclusive = (start: Date, end: Date) => {
  const current = new Date(start)
  current.setHours(0, 0, 0, 0)
  const last = new Date(end)
  last.setHours(0, 0, 0, 0)
  let workingDays = 0

  while (current <= last) {
    const day = current.getDay()
    if (day !== 0 && day !== 6) workingDays += 1
    current.setDate(current.getDate() + 1)
  }

  return workingDays
}

const isFullMonthRange = (start: Date, end: Date) => (
  start.getFullYear() === end.getFullYear() &&
  start.getMonth() === end.getMonth() &&
  start.getDate() === 1 &&
  end.getDate() === new Date(end.getFullYear(), end.getMonth() + 1, 0).getDate()
)

const getExpectedCapacityMinutes = (fromDate: string, toDate: string) => {
  const start = parseDateOnly(fromDate)
  const end = parseDateOnly(toDate)

  if (start && end && start <= end) {
    const workingDays = getWorkingDaysInclusive(start, end)
    const capacityDays = isFullMonthRange(start, end) ? Math.max(minimumMonthlyWorkingDays, workingDays) : workingDays
    return capacityDays * minutesPerWorkingDay
  }

  return minimumMonthlyWorkingDays * minutesPerWorkingDay
}

const TeamWorkloadReport = () => {
  const { user } = useAuth()
  const [workloadCounts,setRows]=useState<WorkloadCounts[]>([])
  const [includeOpen,setIncludeOpen]=useState(true)
  const [request,setRequest]=useState(()=>defaultWorkloadRange(easternDate()))
  const [applied,setApplied]=useState({from:request.from,to:request.to})
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)
  const [search, setSearch] = useState('')
  const [coordinator, setCoordinator] = useState('all')
  const [fromDate, setFromDate] = useState(request.from)
  const [toDate, setToDate] = useState(request.to)
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(10)
  const [sort, setSort] = useState<SortState>({ key: 'coordinatorName', direction: 'asc' })

  useEffect(() => {
    const controller=new AbortController()
    setLoading(true)
    setError(null)
    setRows([])
    setPage(1)
    // Skip the discarded mount when React runs its development cleanup.
    queueMicrotask(()=>{
      if (controller.signal.aborted) return
      const query = new URLSearchParams({from:request.from,to:request.to,include_open:request.includeOpen?'1':'0'})
      apiRequest<unknown>('/manager/reports/team-workload?'+query,
        {signal:controller.signal,suppressErrorToast:true,cache:'no-store'})
        .then(payload=>{
          if (controller.signal.aborted) return
          const result=readWorkload(payload,request)
          if (!result) {
            setError('The workload API returned an invalid report. Check the API deployment and retry.')
            return
          }
          setApplied({from:result.from,to:result.to})
          setFromDate(result.from)
          setToDate(result.to)
          setRows(result.rows)
        }).catch(()=>{
          if (!controller.signal.aborted) setError('Unable to load team workload. Check the dates and try Apply again.')
        }).finally(()=>{if (!controller.signal.aborted) setLoading(false)})
    })
    return ()=>controller.abort()
  },[request])

  useEffect(()=>setPage(1),[search,coordinator,pageSize])
  const expectedCapacityMinutes=getExpectedCapacityMinutes(applied.from,applied.to)
  const coordinatorOptions=workloadCounts.slice().sort((a,b)=>a.coordinatorName.localeCompare(b.coordinatorName))
  const visibleRows = useMemo<WorkloadRow[]>(() => {
    const normalizedSearch = search.trim().toLowerCase()
    const filteredRows = workloadCounts.filter(row => (coordinator==='all' || String(row.ownerId)===coordinator) &&
      row.coordinatorName.toLowerCase().includes(normalizedSearch))

    return filteredRows.map((row) => {
      const workloadPercentage = getWorkloadPercentage(row.totalWorkMinutes, expectedCapacityMinutes)
      return {
        ...row,
        expectedCapacityMinutes,
        workloadPercentage,
        workloadHealth: getWorkloadHealth(workloadPercentage),
      }
    })
  }, [expectedCapacityMinutes, workloadCounts, search, coordinator])

  const sortedRows = useMemo(() => [...visibleRows].sort((a, b) => {
    const aValue = a[sort.key]
    const bValue = b[sort.key]
    const direction = sort.direction === 'asc' ? 1 : -1
    if (typeof aValue === 'number' && typeof bValue === 'number') return (aValue - bValue) * direction
    return String(aValue).localeCompare(String(bValue)) * direction
  }), [sort, visibleRows])

  const totalPages = Math.max(1, Math.ceil(sortedRows.length / pageSize))
  const pagedRows = sortedRows.slice((page - 1) * pageSize, page * pageSize)

  const handleSort = (key: SortKey) => {
    setSort((current) => ({
      key,
      direction: current.key === key && current.direction === 'asc' ? 'desc' : 'asc',
    }))
  }

  const exportRows = (extension: 'csv' | 'xls') => {
    const headers = ['Assignee', 'Assigned Tasks', 'Pending Tasks', 'In Progress Tasks', 'Completed Tasks', 'Overdue Tasks', 'Total Active Tasks', 'Worked Hours', 'Timed Tasks', 'Estimated Tasks', 'Planned Minutes', 'Expected Capacity Minutes', 'Workload Percentage']
    const body = sortedRows.map((row) => [
      row.coordinatorName,
      row.assignedTasks,
      row.pendingTasks,
      row.inProgressTasks,
      row.completedTasks,
      row.overdueTasks,
      row.totalActiveTasks,
      row.timedTasks ? (Number(row.workedSeconds)/3600).toFixed(2) : '',
      row.timedTasks ?? '', (row.timedTasks??0)-(row.verifiedTasks??0),
      row.totalWorkMinutes,
      row.expectedCapacityMinutes,
      `${row.workloadPercentage}%`,
    ])
    const csv = [headers, ...body].map((line) => line.map(csvEscape).join(',')).join('\n')
    const blob = new Blob([csv], { type: 'text/csv;charset=utf-8;' })
    const link = document.createElement('a')
    link.href = URL.createObjectURL(blob)
    link.download = `team-workload-report.${extension}`
    link.click()
    URL.revokeObjectURL(link.href)
  }

  return (
    <PageContainer title={user?.role === 'manager' ? undefined : "Team Workload Report"} description={user?.role === 'manager' ? undefined : "Coordinator workload distribution and performance."}>
      {user?.role === 'manager' ? <ManagerWorkspaceHeader title="Team Workload" subtitle="Review assignments, overdue work and planned capacity." /> : null}
      <div className="filter-card mb-3">
        <div className="row g-3 align-items-end">
          <div className="col-12 col-md-3">
            <label className="form-label">Search assignee</label>
            <input className="form-control" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search assignee" />
          </div>
          <div className="col-12 col-md-3">
            <label className="form-label">Assignee</label>
            <select className="form-select" value={coordinator} onChange={(event) => setCoordinator(event.target.value)}>
              <option value="all">All assignees</option>
              {coordinatorOptions.map(row => <option key={row.ownerId} value={row.ownerId}>{row.coordinatorName}</option>)}
            </select>
          </div>
          <div className="col-6 col-md-2">
            <label className="form-label">From</label>
            <input className="form-control" type="date" value={fromDate} onChange={(event) => setFromDate(event.target.value)} />
          </div>
          <div className="col-6 col-md-2">
            <label className="form-label">To</label>
            <input className="form-control" type="date" value={toDate} onChange={(event) => setToDate(event.target.value)} />
          </div>
          <div className="col-12 col-md-2 d-flex gap-2">
            <button className="btn btn-outline-secondary w-100" type="button" onClick={() => { setSearch(''); setCoordinator('all'); setIncludeOpen(true); const range=defaultWorkloadRange(easternDate()); setFromDate(range.from); setToDate(range.to); setRequest(range) }}>Reset</button>
            <button className="btn btn-primary w-100" type="button" disabled={loading || !fromDate || !toDate || fromDate>toDate} onClick={()=>setRequest({from:fromDate,to:toDate,includeOpen})}>Apply</button>
          </div>
        </div>
      </div>

      <label className="mb-2"><input type="checkbox" checked={includeOpen} onChange={e=>setIncludeOpen(e.target.checked)}/> Include open tasks outside the selected dates</label>
      {error ? <p role="alert" className="dashboard-notice">{error}</p> : !loading && <p>Eastern dates · {applied.from} to {applied.to}{request.includeOpen?' · All open tasks included':''}. Planned minutes cover the selected dates and include estimates from legacy schedules. Assigned and in-progress counts show current status only. Overdue tasks count once.</p>}

      <div className="table-card" hidden={!!error}>
        <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 p-2">
          <div className="d-flex align-items-center gap-2">
            <small className="text-muted">Rows:</small>
            <select className="form-select form-select-sm" style={{ width: 90 }} value={String(pageSize)} onChange={(event) => setPageSize(Number(event.target.value))}>
              {pageSizes.map((size) => <option key={size} value={size}>{size}</option>)}
            </select>
          </div>
          <div className="d-flex gap-2">
            <button className="btn btn-success btn-sm" type="button" disabled={loading || !sortedRows.length} onClick={() => exportRows('csv')}><BsDownload className="me-1" />Export CSV</button>
            <button className="btn btn-success btn-sm" type="button" disabled={loading || !sortedRows.length} onClick={() => exportRows('xls')}><BsDownload className="me-1" />Export Excel</button>
          </div>
        </div>
        <div className="table-wrapper manager-reports-table__wrapper">
          <table className="table table-hover table-bordered align-middle manager-reports-table mb-0">
            <thead>
              <tr>
                {[
                  ['coordinatorName', 'Assignee'],
                  ['assignedTasks', 'Assigned Tasks'],
                  ['pendingTasks', 'Pending Tasks'],
                  ['inProgressTasks', 'In Progress Tasks'],
                  ['completedTasks', 'Completed Tasks'],
                  ['overdueTasks', 'Overdue Tasks'],
                  ['totalActiveTasks', 'Total Active Tasks'],
                  ['workedSeconds','Worked Hours'],
                  ['totalWorkMinutes', 'Planned Minutes'],
                  ['workloadPercentage', 'Workload Percentage'],
                ].map(([key, label]) => (
                  <th key={key}>
                    <button type="button" className="manager-sort" onClick={() => handleSort(key as SortKey)}><span>{label}</span><BsArrowDownUp size={12} /></button>
                  </th>
                ))}
              </tr>
            </thead>
            <tbody>
              {loading ? (
                <tr><td colSpan={10} className="text-center">Loading...</td></tr>
              ) : pagedRows.length === 0 ? (
                <tr><td colSpan={10} className="text-center">No workload data found.</td></tr>
              ) : pagedRows.map((row) => (
                <tr key={row.ownerId}>
                  <td>{row.coordinatorName}</td>
                  <td>{row.assignedTasks}</td>
                  <td>{row.pendingTasks}</td>
                  <td>{row.inProgressTasks}</td>
                  <td>{row.completedTasks}</td>
                  <td>{row.overdueTasks}</td>
                  <td>{row.totalActiveTasks}</td>
                  <td>{row.timedTasks ? (Number(row.workedSeconds)/3600).toFixed(2) : '—'}
                    <small className="d-block">{row.timedTasks??0}/{row.completedTasks} timed · {(row.timedTasks??0)-(row.verifiedTasks??0)} estimated</small>
                  </td>
                  <td>{row.totalWorkMinutes}</td>
                  <td>
                    <span className="d-inline-flex align-items-center gap-2">
                      <span title={`Planned: ${row.totalWorkMinutes} min | Expected: ${row.expectedCapacityMinutes} min`}>{row.workloadPercentage}%</span>
                      <span className={`badge ${row.workloadHealth.className}`} title={`Planned: ${row.totalWorkMinutes} min | Expected: ${row.expectedCapacityMinutes} min`}>{row.workloadHealth.label}</span>
                    </span>
                  </td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
        <div className="d-flex flex-wrap justify-content-between align-items-center gap-2 p-2">
          <small className="text-muted">Showing {pagedRows.length} of {sortedRows.length} assignees</small>
          <div className="btn-group">
            <button className="btn btn-outline-secondary btn-sm" type="button" disabled={page <= 1} onClick={() => setPage((current) => Math.max(1, current - 1))}>Previous</button>
            <button className="btn btn-outline-secondary btn-sm" type="button" disabled>Page {page} of {totalPages}</button>
            <button className="btn btn-outline-secondary btn-sm" type="button" disabled={page >= totalPages} onClick={() => setPage((current) => Math.min(totalPages, current + 1))}>Next</button>
          </div>
        </div>
      </div>
    </PageContainer>
  )
}

export default TeamWorkloadReport
