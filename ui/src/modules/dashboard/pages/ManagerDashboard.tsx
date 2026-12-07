import { formatEastern } from '../../../utils/timezone'
import { taskTypeLabel } from '../../../utils/taskTypeLabels'
import { useEffect, useMemo, useState, type KeyboardEvent } from 'react'
import { NavLink } from 'react-router-dom'
import AnimatedModal from '../../../shared/components/AnimatedModal'
import TaskDetailsModal from '../../../shared/components/TaskDetailsModal'
import { useAlert } from '../../../shared/alerts/useAlert'
import PageContainer from '../../../shared/components/PageContainer'
import ManagerWorkspaceHeader from '../../../shared/components/ManagerWorkspaceHeader'
import {
  assignManagerTask,
  getManagerAvailableExperts,
  getManagerTasksByStatus,
  type DashboardExpert,
  type DashboardTask,
  type ManagerTaskStatus,
} from '../api/dashboardApi'
import { getTaskDetail } from '../../tasks/api/tasksApi'
import { FaClock, FaEye, FaFile, FaPlus, FaRedo, FaSearch, FaUserPlus } from 'react-icons/fa'
import StatusBadge from '../../../components/dashboard/StatusBadge'
import { easternDate, ManagerFeedbackDue, ManagerLiveWorkload, ManagerRevenue, taskSchedule } from '../components/ManagerDashboardPanels'

const dashboardTabs = [
  { id: 'workload', label: 'Live Workload' },
  { id: 'revenue', label: 'Revenue' },
  { id: 'status', label: 'Task Status' },
] as const
type DashboardTab = typeof dashboardTabs[number]['id']

const tabLabels: Record<ManagerTaskStatus, string> = {
  pending: 'Pending',
  assigned: 'Assigned',
  in_progress: 'In Progress',
  completed: 'Completed',
  cancelled: 'Cancelled',
}

const isOverdueTask = (task: DashboardTask) => {
  if (['completed', 'cancelled'].includes(task.status)) return false
  const { start, end } = taskSchedule(task)
  return end ? end.getTime() < Date.now() : Boolean(start && easternDate(start) < easternDate(new Date()))
}

const ManagerDashboard = () => {
  const { showToast, showAlert } = useAlert()
  const [dashboardTab, setDashboardTab] = useState<DashboardTab>('workload')
  const [liveTasks, setLiveTasks] = useState<DashboardTask[]>([])
  const [activeTab, setActiveTab] = useState<ManagerTaskStatus>('pending')
  const [feedbackDue, setFeedbackDue] = useState(false)
  const [loadingTasks, setLoadingTasks] = useState(true)
  const [tasksError, setTasksError] = useState<string | null>(null)
  const tasksData = useMemo(() => liveTasks.filter(task => task.status === activeTab), [liveTasks, activeTab])

  const [assigningTask, setAssigningTask] = useState<DashboardTask | null>(null)
  const [availableExperts, setAvailableExperts] = useState<DashboardExpert[]>([])
  const [loadingExperts, setLoadingExperts] = useState(false)
  const [assignError, setAssignError] = useState<string | null>(null)
  const [selectedExpertId, setSelectedExpertId] = useState<string>('')
  const [submittingAssign, setSubmittingAssign] = useState(false)
  const isAssignModalOpen = Boolean(assigningTask)

  const [detailTask, setDetailTask] = useState<DashboardTask | null>(null)
  const [isAlertsModalOpen, setIsAlertsModalOpen] = useState(false)
  const [search, setSearch] = useState('')
  const [companyFilter, setCompanyFilter] = useState('')
  const [expertFilter, setExpertFilter] = useState('')
  const [dueFilter, setDueFilter] = useState('')
  const [page, setPage] = useState(1)
  const [pageSize, setPageSize] = useState(10)

  const loadLiveTasks = async (signal?: AbortSignal, initial = false) => {
    if (initial) setLoadingTasks(true)
    try {
      const statuses = Object.keys(tabLabels) as ManagerTaskStatus[]
      const groups = await Promise.all(statuses.map(status => getManagerTasksByStatus(status, signal)))
      if (signal?.aborted) return
      const byId = new Map(groups.flat().map(task => [task.id, task]))
      setLiveTasks(Array.from(byId.values()).sort((a, b) => Number(b.id) - Number(a.id)))
      setTasksError(null)
    } catch (error) {
      if (!signal?.aborted) setTasksError(error instanceof Error ? error.message : 'Unable to load dashboard tasks.')
    } finally {
      if (!signal?.aborted) setLoadingTasks(false)
    }
  }

  useEffect(() => {
    if (dashboardTab === 'revenue') return
    const controller = new AbortController()
    void loadLiveTasks(controller.signal, true)
    const timer = window.setInterval(() => {
      if (document.visibilityState === 'visible') void loadLiveTasks(controller.signal)
    }, 30_000)
    return () => { controller.abort(); window.clearInterval(timer) }
  }, [dashboardTab])

  useEffect(() => {
    let mounted = true

    const loadExperts = async () => {
      if (!isAssignModalOpen || !assigningTask) {
        setAvailableExperts([])
        setAssignError(null)
        setSelectedExpertId('')
        return
      }

      try {
        setLoadingExperts(true)
        setAssignError(null)
        const response = await getManagerAvailableExperts({
          taskDate: assigningTask.dueDate ?? '',
          startTime: assigningTask.startTime ?? '',
          endTime: assigningTask.endTime ?? '',
        })

        if (!mounted) return

        setAvailableExperts(Array.isArray(response) ? response : [])
        setSelectedExpertId('')
      } catch (error) {
        if (!mounted) return
        setAssignError(error instanceof Error ? error.message : 'Unable to load experts.')
        setAvailableExperts([])
      } finally {
        if (mounted) {
          setLoadingExperts(false)
        }
      }
    }

    void loadExperts()

    return () => {
      mounted = false
    }
  }, [assigningTask, isAssignModalOpen])

  const tabCounts = useMemo(() => liveTasks.reduce((counts, task) => {
    const status = task.status as ManagerTaskStatus
    if (status in counts) counts[status] += 1
    return counts
  }, { pending: 0, assigned: 0, in_progress: 0, completed: 0, cancelled: 0 }), [liveTasks])

  const companies = useMemo(() => [...new Set(tasksData.map((task) => task.client).filter((value) => value && value !== '—'))].sort(), [tasksData])
  const experts = useMemo(() => [...new Set(tasksData.map((task) => task.assignedToName).filter((value): value is string => Boolean(value)))].sort(), [tasksData])
  const filteredTasks = useMemo(() => {
    const query = search.trim().toLowerCase()
    const today = easternDate(new Date())
    return tasksData.filter((task) => {
      const matchesSearch = !query || [task.id, task.title, task.candidate, task.client, task.assignedToName, taskTypeLabel(task.supportType)].some((value) => String(value ?? '').toLowerCase().includes(query))
      const { start } = taskSchedule(task)
      const date = start ? easternDate(start) : task.dueDate?.slice(0, 10) ?? ''
      const matchesDue = !dueFilter || (dueFilter === 'today' ? date === today : dueFilter === 'overdue' ? isOverdueTask(task) : true)
      return matchesSearch && (!companyFilter || task.client === companyFilter) && (!expertFilter || task.assignedToName === expertFilter) && matchesDue
    })
  }, [companyFilter, dueFilter, expertFilter, search, tasksData])
  const totalPages = Math.max(1, Math.ceil(filteredTasks.length / pageSize))
  const currentPage = Math.min(page, totalPages)
  const visibleTasks = filteredTasks.slice((currentPage - 1) * pageSize, currentPage * pageSize)

  useEffect(() => { setPage(1) }, [activeTab, companyFilter, dueFilter, expertFilter, search, pageSize])

  const statusMetrics = useMemo(() => {
    const today = easternDate(new Date())
    const weekEnd = new Date(); weekEnd.setDate(weekEnd.getDate() + 7)
    const dueToday = tasksData.filter((task) => { const { start } = taskSchedule(task); return start ? easternDate(start) === today : task.dueDate?.slice(0, 10) === today }).length
    const overdue = tasksData.filter(isOverdueTask).length
    const dueWeek = tasksData.filter((task) => task.dueDate && new Date(task.dueDate) >= new Date(today) && new Date(task.dueDate) <= weekEnd).length
    const labels: Record<ManagerTaskStatus, [string, string][]> = {
      pending: [['Total Pending', String(tasksData.length)], ['Unassigned', String(tasksData.filter(t => !t.assignedToName).length)], ['Due Today', String(dueToday)], ['Overdue', String(overdue)]],
      assigned: [['Total Assigned Tasks', String(tasksData.length)], ['Due Today', String(dueToday)], ['Due This Week', String(dueWeek)], ['Overdue', String(overdue)]],
      in_progress: [['Currently Running', String(tasksData.length)], ['Ending Today', String(dueToday)], ['Ending This Week', String(dueWeek)], ['Overdue', String(overdue)]],
      completed: [['Completed', String(tasksData.length)], ['Scheduled Today', String(dueToday)]],
      cancelled: [['Cancelled', String(tasksData.length)], ['Scheduled Today', String(dueToday)]],
    }
    return labels[activeTab]
  }, [activeTab, tasksData])

  const dashboardAlerts = useMemo(() => {
    const normalizedStatus = (task: DashboardTask) => task.status.replace(/_/g, ' ').trim().toLowerCase()
    const isPendingAssignment = (task: DashboardTask) => normalizedStatus(task) === 'pending'
    const isUpcoming = (task: DashboardTask) => {
      if (!task.dueDate) return true
      const taskDate = task.dueDate.slice(0, 10)
      const taskDateTime = taskSchedule(task).start ?? new Date(taskDate)
      if (Number.isNaN(taskDateTime.getTime())) return true
      return taskDateTime >= new Date()
    }
    const isScheduled = (task: DashboardTask) => normalizedStatus(task) === 'assigned' && isUpcoming(task)
    const isInProgress = (task: DashboardTask) => normalizedStatus(task) === 'in progress'
    const counts = {
      pendingAssignment: liveTasks.filter(isPendingAssignment).length,
      scheduled: liveTasks.filter(isScheduled).length,
      inProgress: liveTasks.filter(isInProgress).length,
    }

    const rows = liveTasks
      .filter((task) => isPendingAssignment(task) || isScheduled(task) || isInProgress(task))
      .map((task) => {
        const alertType = isPendingAssignment(task)
          ? 'Pending Assignment'
          : isScheduled(task)
            ? 'Scheduled'
            : 'In Progress'
        const alertMessage = isPendingAssignment(task)
          ? 'Task created but not assigned.'
          : isScheduled(task)
            ? 'Task scheduled and awaiting execution.'
            : 'Task currently in progress.'

        return { task, alertType, alertMessage }
      })

    return { counts, rows }
  }, [liveTasks])

  const handleAssign = async () => {
    if (!assigningTask || !selectedExpertId) return

    try {
      setSubmittingAssign(true)
      setAssignError(null)
      const response = await assignManagerTask(assigningTask.id, selectedExpertId)
      showToast({ type: 'success', message: 'Task assigned successfully.' })
      if (response?.email_status === 'failed') {
        showToast({ type: 'warning', message: 'Task assigned but email failed.' })
      }
      setAssigningTask(null)
      setSelectedExpertId('')
      await loadLiveTasks()
    } catch (error) {
      const message = error instanceof Error ? error.message : 'Unable to assign task.'
      setAssignError(message)
      showAlert({ type: 'error', title: 'Assignment failed', message })
    } finally {
      setSubmittingAssign(false)
    }
  }


  const handleTabKey = (event: KeyboardEvent<HTMLButtonElement>, index: number) => {
    const indexByKey: Record<string, number> = {
      ArrowRight: (index + 1) % dashboardTabs.length,
      ArrowLeft: (index + dashboardTabs.length - 1) % dashboardTabs.length,
      Home: 0,
      End: dashboardTabs.length - 1,
    }
    const next = indexByKey[event.key]
    if (next === undefined) return
    event.preventDefault()
    setDashboardTab(dashboardTabs[next].id)
    document.getElementById(`manager-tab-${dashboardTabs[next].id}`)?.focus()
  }

  const openFeedbackTask = async (id: number) => {
    try {
      const task = await getTaskDetail(id)
      setDetailTask({
        id: String(task.id), title: task.title, status: task.status, candidate: task.candidate,
        client: task.client, scheduleTime: '', supportType: task.task_type,
        assignedToName: task.assigned_to_name, dueDate: task.due_date,
        startTime: task.time_start, endTime: task.time_end, description: task.description,
      })
    } catch {
      // The API client reports the failure.
    }
  }

  return (
    <PageContainer>
      <ManagerWorkspaceHeader
        title="Manager Dashboard"
        subtitle="Track task progress, monitor schedules, and ensure timely delivery across all coordinators and experts."
        notificationCount={dashboardAlerts.rows.length}
        onNotificationsClick={() => setIsAlertsModalOpen(true)}
        actions={(
          <>
            <button className="manager-action" type="button" onClick={() => (window.location.href = '/tasks')}><FaPlus /> Create Task</button>
            <NavLink className="manager-action" to="/tasks"><FaUserPlus /> Bulk Assign</NavLink>
            <button className="manager-action" type="button" onClick={() => { setFeedbackDue(false); setActiveTab('assigned'); setDashboardTab('status') }}><FaRedo /> Reassign Tasks</button>
          </>
        )}
      />

      <div className="manager-dashboard-tabs" role="tablist" aria-label="Manager dashboard">
        {dashboardTabs.map(({ id, label }, index) => (
          <button key={id} id={`manager-tab-${id}`} type="button" role="tab"
            className={`task-status-tab${dashboardTab === id ? ' is-active' : ''}`}
            aria-selected={dashboardTab === id} aria-controls={`manager-panel-${id}`}
            tabIndex={dashboardTab === id ? 0 : -1} onKeyDown={event => handleTabKey(event, index)} onClick={() => setDashboardTab(id)}
          >{label}</button>
        ))}
      </div>
      <div className="manager-dashboard-tab-panel" id="manager-panel-workload" role="tabpanel" aria-labelledby="manager-tab-workload" hidden={dashboardTab !== 'workload'}>
        {dashboardTab === 'workload' && <ManagerLiveWorkload tasks={liveTasks} loading={loadingTasks} error={tasksError}
          onOpen={setDetailTask} onRefresh={() => void loadLiveTasks(undefined, true)} />}
      </div>
      <div className="manager-dashboard-tab-panel" id="manager-panel-revenue" role="tabpanel" aria-labelledby="manager-tab-revenue" hidden={dashboardTab !== 'revenue'}>
        {dashboardTab === 'revenue' && <ManagerRevenue />}
      </div>
      <div className="manager-dashboard-tab-panel" id="manager-panel-status" role="tabpanel" aria-labelledby="manager-tab-status" hidden={dashboardTab !== 'status'}>
      <section className="task-operations section">
      <div className="task-operations__tabs" role="group" aria-label="Task status filters">
        {(Object.keys(tabLabels) as ManagerTaskStatus[]).map((status) => (
          <button
            key={status}
            type="button"
            className={`task-status-tab ${!feedbackDue && activeTab === status ? 'is-active' : ''}`}
            aria-pressed={!feedbackDue && activeTab === status}
            onClick={() => { setFeedbackDue(false); setActiveTab(status) }}
          >
            {tabLabels[status]} <span>{tabCounts[status]}</span>
          </button>
        ))}
        <button type="button" className={`task-status-tab${feedbackDue ? ' is-active' : ''}`} aria-pressed={feedbackDue} onClick={() => setFeedbackDue(true)}>Feedback Due</button>
        {!feedbackDue && <button className="task-refresh" type="button" onClick={() => void loadLiveTasks(undefined, true)}><FaRedo /> Refresh</button>}
      </div>

      {feedbackDue ? (dashboardTab === 'status' && <ManagerFeedbackDue onOpen={id => void openFeedbackTask(id)} />) : <>
      {tasksError ? <p className="dashboard-notice">{tasksError}</p> : null}

      <div className="task-metrics">
        {statusMetrics.map(([label, value]) => <div className="task-metric" key={label}><span>{label}</span><strong>{value}</strong></div>)}
      </div>
      <div className="task-toolbar">
        <label className="task-search"><FaSearch /><input aria-label="Search tasks" value={search} onChange={(event) => setSearch(event.target.value)} placeholder="Search task, candidate, company or expert…" /></label>
        <select aria-label="All Companies" value={companyFilter} onChange={(event) => setCompanyFilter(event.target.value)}><option value="">All Companies</option>{companies.map(value => <option key={value}>{value}</option>)}</select>
        <select aria-label="All Experts" value={expertFilter} onChange={(event) => setExpertFilter(event.target.value)}><option value="">All Experts</option>{experts.map(value => <option key={value}>{value}</option>)}</select>
        <select aria-label="Due Date" value={dueFilter} onChange={(event) => setDueFilter(event.target.value)}><option value="">Due Date</option><option value="today">Due Today</option><option value="overdue">Overdue</option></select>
        {(search || companyFilter || expertFilter || dueFilter) && <button className="task-reset" type="button" onClick={() => { setSearch(''); setCompanyFilter(''); setExpertFilter(''); setDueFilter('') }}>Reset</button>}
      </div>
      <div className="task-table-scroll">
          <table className="manager-task-table">
          <thead>
            <tr>
              <th>Actions</th>
              <th>SR No</th>
              <th>Task ID</th>
              <th>Candidate</th>
              <th>Company</th>
              <th>Assign To</th>
              <th>Due Date (ET)</th>
              <th>Status</th>
              <th>Time (ET)</th>
              <th>File</th>
            </tr>
          </thead>
          <tbody>
            {loadingTasks ? (
              <tr>
                <td colSpan={10} className="dashboard-empty">Loading tasks...</td>
              </tr>
            ) : visibleTasks.length === 0 ? (
              <tr>
                <td colSpan={10}><div className="task-empty"><FaClock /><strong>No {tabLabels[activeTab].toLowerCase()} tasks found</strong><span>There are currently no tasks matching this status and your filters.</span>{activeTab === 'pending' && <NavLink className="button" to="/tasks">Create Task</NavLink>}</div></td>
              </tr>
            ) : (
              visibleTasks.map((task, index) => {
                const { start, end } = taskSchedule(task)
                return (
                  <tr key={task.id}>
                    <td><div className="task-actions"><button type="button" title="View Task" onClick={() => setDetailTask(task)}><FaEye /></button>{['pending', 'assigned'].includes(activeTab) && <button type="button" title="Assign Expert" onClick={() => setAssigningTask(task)}><FaUserPlus /></button>}</div></td>
                    <td>{(currentPage - 1) * pageSize + index + 1}</td>
                    <td><strong>#{task.id}</strong></td>
                    <td>{task.candidate || '—'}</td>
                    <td>{task.client || '—'}</td>
                    <td>{task.assignedToName || 'Unassigned'}</td>
                    <td>{start ? easternDate(start) : task.dueDate?.slice(0, 10) || '—'}</td>
                    <td><StatusBadge status={task.status} /></td>
                    <td className="dashboard-time">{start && end ? `${formatEastern(start)} – ${formatEastern(end)}` : '—'}</td>
                    <td>{task.fileUrl ? <a className="task-file" href={task.fileUrl} target="_blank" rel="noreferrer" title="Open file"><FaFile /></a> : '—'}</td>
                  </tr>
                )
              })
            )}
          </tbody>
          </table>
      </div>
      <div className="task-pagination"><span>Showing {filteredTasks.length ? (currentPage - 1) * pageSize + 1 : 0}–{Math.min(currentPage * pageSize, filteredTasks.length)} of {filteredTasks.length} tasks</span><div><label>Rows per page: <select value={pageSize} onChange={(event) => setPageSize(Number(event.target.value))}><option>5</option><option>10</option><option>20</option></select></label><button type="button" disabled={currentPage === 1} onClick={() => setPage(currentPage - 1)}>‹</button><span>{currentPage} / {totalPages}</span><button type="button" disabled={currentPage === totalPages} onClick={() => setPage(currentPage + 1)}>›</button></div></div>
      </>}
      </section>
      </div>

      <AnimatedModal
        isOpen={isAlertsModalOpen}
        onClose={() => setIsAlertsModalOpen(false)}
        title="Dashboard Alerts"
      >
        <h3 className="modal-title">Dashboard Alerts</h3>
        <div className="dashboard-action-group section">
          <span className="crm-status-badge crm-status-badge--pending">Pending Assignment : {dashboardAlerts.counts.pendingAssignment}</span>
          <span className="crm-status-badge crm-status-badge--pending">Scheduled : {dashboardAlerts.counts.scheduled}</span>
          <span className="crm-status-badge crm-status-badge--pending">In Progress : {dashboardAlerts.counts.inProgress}</span>
        </div>
        <div className="roles-table__wrapper" style={{ maxHeight: '55vh', overflowY: 'auto' }}>
          <table className="roles-table dashboard-table dashboard-table-modern">
            <thead>
              <tr>
                <th>Alert Type</th>
                <th>Candidate Name</th>
                <th>Company</th>
                <th>Task Type</th>
                <th>Task Status</th>
                <th>Assigned To</th>
                <th>Task Date</th>
                <th>Start Time</th>
                <th>Alert Message</th>
              </tr>
            </thead>
            <tbody>
              {dashboardAlerts.rows.length === 0 ? (
                <tr>
                  <td colSpan={9} className="dashboard-empty">No dashboard alerts found</td>
                </tr>
              ) : dashboardAlerts.rows.map(({ task, alertType, alertMessage }) => (
                <tr key={`${alertType}-${task.id}`}>
                  <td>{alertType}</td>
                  <td>{task.candidate || '—'}</td>
                  <td>{task.client || '—'}</td>
                  <td>{taskTypeLabel(task.supportType) || '—'}</td>
                  <td><StatusBadge status={task.status} /></td>
                  <td>{task.assignedToName || 'Unassigned'}</td>
                  <td>{task.dueDate?.slice(0, 10) || '—'}</td>
                  <td>{formatEastern(taskSchedule(task).start ?? '')}</td>
                  <td>{alertMessage}</td>
                </tr>
              ))}
            </tbody>
          </table>
        </div>
      </AnimatedModal>

      <AnimatedModal
        isOpen={isAssignModalOpen}
        onClose={() => {
          setAssigningTask(null)
          setSelectedExpertId('')
        }}
        title={assigningTask?.status === 'assigned' ? '🧑‍💻 Reassign Expert' : '🧑‍💻 Assign Expert'}
      >
        <h3 className="modal-title">{assigningTask?.status === 'assigned' ? '🧑‍💻 Reassign Expert' : '🧑‍💻 Assign Expert'}</h3>
        {loadingExperts ? (
          <p className="card-text">Loading experts...</p>
        ) : (
          <div className="roles-table__wrapper" style={{ maxHeight: '50vh', overflowY: 'auto' }}>
            <table className="roles-table">
              <thead>
                <tr>
                  <th>Expert Name</th>
                  <th>Status</th>
                  <th>Action</th>
                </tr>
              </thead>
              <tbody>
                {Array.isArray(availableExperts) && availableExperts.length > 0 ? (
                  availableExperts.map((expert) => (
                    <tr key={expert.id}>
                      <td>{expert.name}</td>
                      <td>
                        {expert.status === 'available' ? (
                          <span className="status-pill status-pill--active">🟢 Available</span>
                        ) : (
                          <span className="status-pill status-pill--cancelled">🔴 Busy</span>
                        )}
                      </td>
                      <td>
                        <button
                          type="button"
                          className="button users-icon-btn action-btn"
                          disabled={expert.status !== 'available'}
                          title={
                            expert.status === 'available'
                              ? selectedExpertId === expert.id
                                ? 'Selected expert'
                                : 'Select expert'
                              : 'Expert unavailable'
                          }
                          aria-label={
                            expert.status === 'available'
                              ? selectedExpertId === expert.id
                                ? 'Selected expert'
                                : 'Select expert'
                              : 'Expert unavailable'
                          }
                          onClick={() => setSelectedExpertId(expert.id)}
                        >
                          {expert.status === 'available' ? (selectedExpertId === expert.id ? '✅' : '✔️') : '⛔'}
                        </button>
                      </td>
                    </tr>
                  ))
                ) : (
                  <tr>
                    <td colSpan={3} className="dashboard-empty">⚠️ No experts available for selected time</td>
                  </tr>
                )}
              </tbody>
            </table>
          </div>
        )}
        {assignError ? <p className="auth-card__error">{assignError}</p> : null}
        <div className="modal-actions">
          <button
            type="button"
            className="button"
            onClick={() => {
              setAssigningTask(null)
              setSelectedExpertId('')
            }}
          >
            Cancel
          </button>
          <button
            type="button"
            className="button button--primary"
            disabled={loadingExperts || submittingAssign || !selectedExpertId}
            onClick={() => void handleAssign()}
          >
            {submittingAssign ? 'Submitting...' : assigningTask?.status === 'assigned' ? 'Reassign' : 'Assign'}
          </button>
        </div>
      </AnimatedModal>

      <TaskDetailsModal
        isOpen={Boolean(detailTask)}
        role="manager"
        task={detailTask ? {
          taskId: Number(detailTask.id),
          title: detailTask.title,
          status: detailTask.status,
          candidateName: detailTask.candidate || '—',
          companyName: detailTask.client || '—',
          supportType: detailTask.supportType || '—',
          assignedTo: detailTask.assignedToName || '—',
          dueDate: detailTask.dueDate,
          startTime: detailTask.startTime,
          endTime: detailTask.endTime,
          description: detailTask.description || '',
        } : null}
        onClose={() => setDetailTask(null)}
      />
    </PageContainer>
  )
}

export default ManagerDashboard
