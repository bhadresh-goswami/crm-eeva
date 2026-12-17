import { apiFetch, apiRequest } from '../../../api/client'
const FILE_BASE_URL = 'https://support.bsquareg-developers.com/supporting-document'

export type TaskRecord = {
  id: number
  client_id: number | null
  client: string
  candidate: string
  candidate_id: number | null
  poc: string
  poc_id: number | null
  task_type_id: number | null
  task_type: string
  title: string
  description: string
  due_date: string
  time_start: string
  time_end: string
  duration: number
  total_amount: number
  payment_mode: string
  payment_status: string
  status: string
  assigned_to_id: number | null
  assigned_to_name: string
  file_url: string
  has_attachment: boolean
  resume_url: string
  can_assign: boolean
  end_epoch?: number
  started_epoch?: number
  assigned_at?: string
  assigned_by_id?: string
  assigned_by_name?: string
  task_start_time?: string
  task_end_time?: string
}

export type TaskPayload = {
  id?: number
  client_id: number
  poc_id: number
  candidate_id: number
  task_type_id: number
  title: string
  description: string
  due_date: string
  start_time: string
  end_time: string
  duration: number
  total_amount: number
  payment_mode: string
  attachment?: File | null
}

export type ExpertRecord = {
  id: number
  name: string
}

export type CandidateOption = {
  id: number
  name: string
}

export type PocOption = {
  id: number
  name: string
}

export type TaskTypeOption = {
  id: number
  name: string
}

type TaskQuery = {
  recent?: boolean
  status?: string
  excludeStatus?: string
  section?: string
  page?: number
  pageSize?: number
  search?: string
  companyId?: number | null
  candidateId?: number | null
  taskTypeId?: number | null
  assignedTo?: number | null
  dateFrom?: string
  dateTo?: string
  sort?: string
  direction?: 'asc' | 'desc'
}

export type TaskPagination = { page: number; page_size: number; total: number; total_pages: number; has_next: boolean; has_previous: boolean }
export type TaskListResponse = { tasks: TaskRecord[]; pagination: TaskPagination }
export type TaskSummary = { pending: number; in_progress: number; assigned: number; completed: number; cancelled: number }

export type TaskUpdateCheck = {
  newTasks: TaskRecord[]
  upcomingTasks: TaskRecord[]
}

export type TaskFilterOptions = {
  companies: { id: number; name: string }[]
  statuses: string[]
  assignees: { id: number; name: string }[]
  task_types: { id: number; name: string }[]
  candidates: { id: number; name: string }[]
}

export const getTasksLastUpdate = async (): Promise<string | null> => {
  const response = await apiRequest<Record<string, unknown>>('/tasks/last-update')
  const value = String(response.last_update ?? '').trim()
  return value || null
}

export const getTaskFilterOptions = async (reports=false): Promise<TaskFilterOptions> => {
  const response = await apiRequest<Record<string, unknown>>(reports ? '/tasks/filter-options?reports=1' : '/tasks/filter-options')
  const root = response && typeof response === 'object' ? (response as Record<string, unknown>) : {}
  const data = (root.data && typeof root.data === 'object' ? root.data : root) as Record<string, unknown>

  const companiesRaw = data.companies ?? data.clients ?? data.company_names ?? data.company
  const statusesRaw = data.statuses ?? data.task_statuses ?? data.taskStatuses ?? data.status
  const assigneesRaw = data.assignees ?? data.assigned_to ?? data.users ?? data.experts
  const taskTypesRaw = data.task_types ?? data.taskTypes ?? data.types ?? data.support_types
  const candidatesRaw = data.candidates ?? data.candidate_list ?? data.candidate

  return {
    companies: Array.isArray(companiesRaw)
      ? companiesRaw.map((v) => typeof v === 'object' && v ? ({ id: Number((v as UnknownMap).id), name: String((v as UnknownMap).name ?? (v as UnknownMap).company_name ?? '') }) : ({ id: 0, name: String(v) })).filter((v) => v.name)
      : [],
    statuses: Array.isArray(statusesRaw)
      ? statusesRaw.map((v) => String(v).trim().toLowerCase()).filter(Boolean)
      : [],
    assignees: Array.isArray(assigneesRaw)
      ? assigneesRaw
          .map((row) => ({
            id: Number((row as Record<string, unknown>).id ?? (row as Record<string, unknown>).user_id ?? 0),
            name: String((row as Record<string, unknown>).name ?? (row as Record<string, unknown>).full_name ?? '').trim(),
          }))
          .filter((row) => row.id > 0 && row.name)
      : [],
    task_types: Array.isArray(taskTypesRaw)
      ? taskTypesRaw
          .map((row) => ({ id: Number((row as Record<string, unknown>).id ?? 0), name: String((row as Record<string, unknown>).name ?? '').trim() }))
          .filter((row) => row.id > 0 && row.name)
      : [],
    candidates: Array.isArray(candidatesRaw)
      ? candidatesRaw
          .map((row) => ({ id: Number((row as Record<string, unknown>).id ?? 0), name: String((row as Record<string, unknown>).name ?? '').trim() }))
          .filter((row) => row.id > 0 && row.name)
      : [],
  }
}

export type BulkPriceTaskRecord = {
  id: number
  description: string
  created_at: string
  due_date: string
  candidate_name: string
  company_name: string
  status: string
  assigned_to_name: string
  start_time: string
  end_time: string
  total_amount: number
  support_type: string
  invoice_status: string
  paid_amount: number
  pending_amount: number
}

export type BulkPriceListResponse = {
  tasks: BulkPriceTaskRecord[]
  summary: {
    total_pending_tasks: number
    total_pending_amount: number
  }
}

type UnknownMap = Record<string, unknown>

const getList = (value: unknown): unknown[] => {
  if (Array.isArray(value)) return value
  if (!value || typeof value !== 'object') return []

  const payload = value as UnknownMap
  const keys = ['data', 'tasks', 'list', 'rows', 'items', 'payload', 'result', 'experts', 'pocs', 'candidates', 'task_types']

  for (const key of keys) {
    if (Array.isArray(payload[key])) {
      return payload[key] as unknown[]
    }
  }

  for (const key of keys) {
    const nested = payload[key]
    if (nested && typeof nested === 'object') {
      const parsed = getList(nested)
      if (parsed.length) return parsed
    }
  }

  return []
}

const asNumber = (value: unknown): number => {
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : 0
}

const asNullableNumber = (value: unknown): number | null => {
  if (value === null || value === undefined || value === '') return null
  const parsed = Number(value)
  return Number.isFinite(parsed) ? parsed : null
}

const normalizeTask = (raw: UnknownMap): TaskRecord => ({
  id: asNumber(raw.id ?? raw.task_id),
  client_id: asNullableNumber(raw.client_id),
  client: String(raw.client ?? raw.company_name ?? raw.client_name ?? raw.company ?? '').trim(),
  candidate: String(raw.candidate ?? raw.candidate_name ?? '').trim(),
  candidate_id: asNullableNumber(raw.candidate_id),
  poc: String(raw.poc ?? raw.point_of_contact ?? raw.poc_name ?? '').trim(),
  poc_id: asNullableNumber(raw.poc_id),
  task_type_id: asNullableNumber(raw.task_type_id),
  task_type: String(raw.task_type ?? raw.task_type_name ?? '').trim(),
  title: String(raw.title ?? raw.task_title ?? '').trim(),
  description: String(raw.description ?? raw.task_description ?? raw.desc ?? '').trim(),
  end_epoch: Number(raw.end_epoch || 0),
  started_epoch: Number(raw.started_epoch || 0),
  due_date: String(raw.due_date ?? raw.date ?? raw.created_at ?? '').trim(),
  time_start: String(raw.time_start ?? raw.task_start_time ?? raw.start_time ?? raw.startTime ?? raw.from_time ?? raw.time_from ?? '').trim(),
  time_end: String(raw.time_end ?? raw.task_end_time ?? raw.end_time ?? raw.endTime ?? raw.to_time ?? raw.time_to ?? '').trim(),
  duration: asNumber(raw.duration),
  total_amount: asNumber(raw.total_amount ?? raw.amount),
  payment_mode: String(raw.payment_mode ?? '').trim(),
  payment_status: String(raw.payment_status ?? 'pending').trim().toLowerCase(),
  status: String(raw.status ?? 'pending').trim().toLowerCase(),
  assigned_to_id: asNullableNumber(raw.assigned_to_id ?? raw.expert_id),
  assigned_to_name: String(raw.assigned_to_name ?? raw.assigned_to ?? raw.expert_name ?? '').trim(),
  file_url: (() => {
    const value = String(raw.file ?? raw.file_url ?? raw.attachment ?? raw.attachment_url ?? raw.uploaded_file ?? '').trim()
    if (!value) return ''
    if (value.startsWith('http://') || value.startsWith('https://')) return value
    return `${FILE_BASE_URL}/${value}`
  })(),
  has_attachment: Boolean(raw.has_attachment ?? raw.file ?? raw.file_url ?? raw.attachment),
  resume_url: (() => {
    const value = String(raw.resume_url ?? raw.resume ?? raw.candidate_resume ?? raw.cv_url ?? '').trim()
    if (!value) return ''
    if (value.startsWith('http://') || value.startsWith('https://')) return value
    return `${FILE_BASE_URL}/${value}`
  })(),
  can_assign: raw.can_assign === undefined ? true : Boolean(raw.can_assign),
})

export const getTaskPage = async (query: TaskQuery = {}, signal?: AbortSignal): Promise<TaskListResponse> => {
  const searchParams = new URLSearchParams()
  if (query.status) searchParams.set('status', query.status)
  if (query.excludeStatus) searchParams.set('status_ne', query.excludeStatus)
  if (query.section) searchParams.set('section', query.section)
  if (query.page) searchParams.set('page', String(query.page))
  if (query.pageSize) searchParams.set('page_size', String(query.pageSize))
  if (query.search) searchParams.set('search', query.search)
  if (query.companyId) searchParams.set('company_id', String(query.companyId))
  if (query.candidateId) searchParams.set('candidate_id', String(query.candidateId))
  if (query.taskTypeId) searchParams.set('task_type_id', String(query.taskTypeId))
  if (query.assignedTo) searchParams.set('assigned_to', String(query.assignedTo))
  if (query.dateFrom) searchParams.set('date_from', query.dateFrom)
  if (query.recent) searchParams.set('period','3m')
  if (query.dateTo) searchParams.set('date_to', query.dateTo)
  if (query.sort) searchParams.set('sort', query.sort)
  if (query.direction) searchParams.set('direction', query.direction)
  const endpoint = searchParams.toString() ? `/tasks/list?${searchParams.toString()}` : '/tasks/list'
  const response = await apiRequest<unknown>(endpoint, { signal, cache: 'no-store' })

  const tasks = getList(response)
    .map((item) => (item && typeof item === 'object' ? normalizeTask(item as UnknownMap) : null))
    .filter((item): item is TaskRecord => Boolean(item?.id))
  const root = response as UnknownMap
  const pagination = (root.pagination ?? {}) as UnknownMap
  return { tasks, pagination: { page: asNumber(pagination.page) || 1, page_size: asNumber(pagination.page_size) || query.pageSize || 10, total: asNumber(pagination.total) || tasks.length, total_pages: asNumber(pagination.total_pages), has_next: Boolean(pagination.has_next), has_previous: Boolean(pagination.has_previous) } }
}

/** Backward-compatible helper for reports that intentionally consume the full list. */
export const getTasks = async (query: TaskQuery = {}) => {
  const first = await getTaskPage({ ...query, page: 1, pageSize: 100 })
  if (first.pagination.total_pages <= 1) return first.tasks
  const pages = [first]
  // Bound legacy bulk readers until each has an aggregate or paginated API.
  for (let page=2; page<=first.pagination.total_pages; page+=3) {
    const batch = Array.from({length:Math.min(3,first.pagination.total_pages-page+1)},
      (_,offset)=>getTaskPage({...query,page:page+offset,pageSize:100}))
    pages.push(...await Promise.all(batch))
  }
  return pages.flatMap(page=>page.tasks)
}

const buildGlobalParams = (query: TaskQuery) => {
  const params = new URLSearchParams()
  if (query.search) params.set('search', query.search)
  if (query.companyId) params.set('company_id', String(query.companyId))
  if (query.candidateId) params.set('candidate_id', String(query.candidateId))
  if (query.taskTypeId) params.set('task_type_id', String(query.taskTypeId))
  if (query.assignedTo) params.set('assigned_to', String(query.assignedTo))
  if (query.dateFrom) params.set('date_from', query.dateFrom)
  if (query.recent) params.set('period','3m')
  if (query.dateTo) params.set('date_to', query.dateTo)
  return params
}

export const getTaskSummary = async (query: TaskQuery, signal?: AbortSignal): Promise<TaskSummary> => {
  const response = await apiRequest<UnknownMap>(`/tasks/summary?${buildGlobalParams(query)}`, { signal, cache: 'no-store' })
  const data = (response.data ?? response) as UnknownMap
  return { pending: asNumber(data.pending), in_progress: asNumber(data.in_progress), assigned: asNumber(data.assigned), completed: asNumber(data.completed), cancelled: asNumber(data.cancelled) }
}

export const getTaskDetail = async (id: number, signal?: AbortSignal): Promise<TaskRecord> => {
  const response = await apiRequest<UnknownMap>(`/tasks/${id}`, { signal })
  return normalizeTask((response.data ?? response) as UnknownMap)
}

export const searchCandidates = async (companyId: number | null, query = '', signal?: AbortSignal): Promise<CandidateOption[]> => {
  const params = new URLSearchParams({ q: query, limit: '20' })
  if (companyId) params.set('company_id', String(companyId))
  const response = await apiRequest<unknown>(`/candidates/search?${params}`, { signal })
  return getList(response).map((row) => ({ id: asNumber((row as UnknownMap).id), name: String((row as UnknownMap).name) })).filter((row) => row.id > 0)
}

export const checkTaskUpdates = async (sinceId = 0, windowMinutes = 30): Promise<TaskUpdateCheck> => {
  const params = new URLSearchParams()
  if (sinceId > 0) params.set('since_id', String(sinceId))
  params.set('window_minutes', String(windowMinutes))

  const response = await apiRequest<Record<string, unknown>>(`/tasks/check-updates?${params.toString()}`)

  const newTasks = getList(response.new_tasks ?? response.newTasks)
    .map((item) => (item && typeof item === 'object' ? normalizeTask(item as UnknownMap) : null))
    .filter((item): item is TaskRecord => Boolean(item?.id))

  const upcomingTasks = getList(response.upcoming_tasks ?? response.upcomingTasks)
    .map((item) => (item && typeof item === 'object' ? normalizeTask(item as UnknownMap) : null))
    .filter((item): item is TaskRecord => Boolean(item?.id))

  return { newTasks, upcomingTasks }
}

export const createTask = async (payload: TaskPayload) => {
  await submitTask('/tasks/create', payload)
}

export const updateTask = async (payload: TaskPayload & { id: number }) => {
  await submitTask('/tasks/update', payload)
}

const submitTask = async (path: '/tasks/create' | '/tasks/update', payload: TaskPayload & { id?: number }) => {
  const formData = new FormData()
  if (payload.id) formData.append('task_id', String(payload.id))
  formData.append('client_id', String(payload.client_id))
  if (payload.poc_id > 0) formData.append('poc_id', String(payload.poc_id))
  if (payload.candidate_id > 0) formData.append('candidate_id', String(payload.candidate_id))
  formData.append('task_type_id', String(payload.task_type_id))
  formData.append('title', payload.title)
  formData.append('description', payload.description)
  formData.append('due_date', payload.due_date)
  formData.append('start_time', payload.start_time)
  formData.append('end_time', payload.end_time)
  formData.append('duration', String(payload.duration))
  formData.append('total_amount', String(payload.total_amount))
  formData.append('payment_mode', payload.payment_mode)
  if (payload.attachment) {
    formData.append('files[]', payload.attachment)
  }

  try {
    const response = await apiRequest<Record<string, unknown>>(path, {
      method: 'POST',
      body: formData,
    })
    throwIfApiError(response)
    return
  } catch (error) {
    if (error instanceof Error && error.message.trim()) {
      const shouldFallback =
        (!payload.attachment && path === '/tasks/update') ||
        error.message.includes('415') ||
        error.message.includes('Unsupported Media Type') ||
        error.message.includes('Cannot parse') ||
        error.message.includes('multipart')

      if (!shouldFallback) {
        throw error
      }
    }

    const fallback = {
      ...(payload.id ? { task_id: payload.id } : {}),
      client_id: payload.client_id,
      ...(payload.poc_id > 0 ? { poc_id: payload.poc_id } : {}),
      ...(payload.candidate_id > 0 ? { candidate_id: payload.candidate_id } : {}),
      task_type_id: payload.task_type_id,
      title: payload.title,
      description: payload.description,
      due_date: payload.due_date,
      start_time: payload.start_time,
      end_time: payload.end_time,
      duration: payload.duration,
      total_amount: payload.total_amount,
      payment_mode: payload.payment_mode,
    }
    const fallbackResponse = await apiRequest<Record<string, unknown>>(path, {
      method: 'POST',
      body: JSON.stringify(fallback),
    })
    throwIfApiError(fallbackResponse)
    return
  }
}

const throwIfApiError = (response: Record<string, unknown> | undefined) => {
  if (!response || typeof response !== 'object') return

  const success = response.success
  if (typeof success === 'boolean' && !success) {
    const message = String(response.message ?? response.error ?? 'Request failed').trim()
    throw new Error(message || 'Request failed')
  }

  const error = String(response.error ?? '').trim()
  if (error) {
    throw new Error(error)
  }
}

export const uploadTaskAttachment = async (file: File) => {
  const formData = new FormData()
  formData.append('files[]', file)
  const response = await apiRequest<Record<string, unknown>>('/tasks/upload', {
    method: 'POST',
    body: formData,
  })

  const nested = response.data && typeof response.data === 'object' ? (response.data as Record<string, unknown>) : null
  const path = String(response.file_path ?? response.path ?? response.url ?? nested?.file_path ?? nested?.path ?? '').trim()

  if (!path) {
    throw new Error('Upload endpoint did not return file path')
  }

  return path
}

export const deleteTask = async (id: number) => {
  await apiRequest('/tasks/delete', {
    method: 'POST',
    body: JSON.stringify({ id }),
  })
}

const normalizeExpert = (raw: UnknownMap): ExpertRecord => ({
  id: asNumber(raw.id ?? raw.user_id ?? raw.expert_id),
  name: String(raw.name ?? raw.expert_name ?? raw.full_name ?? '').trim(),
})

export const getExperts = async () => {
  const response = await apiRequest<unknown>('/dashboard/experts')

  return getList(response)
    .map((item) => (item && typeof item === 'object' ? normalizeExpert(item as UnknownMap) : null))
    .filter((item): item is ExpertRecord => Boolean(item?.id && item.name))
}

export const assignTask = async (payload: { task_id: number; user_id: number; reason?: string }) => {
  return apiRequest<{ success?: boolean; email_status?: 'sent' | 'failed'; email_error?: string; message?: string }>('/tasks/assign', {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export const bulkAssignTasks = async (payload: { task_ids: number[]; user_id: number }) => {
  await apiRequest('/tasks/bulk-assign', {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export const bulkCancelTasks = async (taskIds: number[]) => {
  await apiRequest('/tasks/bulk-status', {
    method: 'POST',
    body: JSON.stringify({ task_ids: taskIds, status: 'Cancelled' }),
  })
}

export const cancelTask = async (taskId: number, reason = '') => {
  await apiRequest('/tasks/cancel', {
    method: 'POST',
    body: JSON.stringify({ task_id: taskId, reason }),
  })
}

export const moveTaskToPending = async (taskId: number) => {
  await apiRequest('/tasks/bulk-status', {
    method: 'POST',
    body: JSON.stringify({ task_ids: [taskId], status: 'Pending' }),
  })
}

const normalizeCandidate = (raw: UnknownMap): CandidateOption => ({
  id: asNumber(raw.id ?? raw.candidate_id),
  name: String(raw.name ?? raw.candidate_name ?? '').trim(),
})

export const getCandidatesByClient = async (clientId: number) => {
  const response = await apiRequest<unknown>('/candidates/list')
  const rawList = getList(response).filter((item): item is UnknownMap => Boolean(item && typeof item === 'object'))
  return rawList
    .filter((item) => asNumber(item.client_id) === clientId)
    .map(normalizeCandidate)
    .filter((item): item is CandidateOption => Boolean(item?.id && item.name))
}

const normalizePoc = (raw: UnknownMap): PocOption => ({
  id: asNumber(raw.id ?? raw.poc_id),
  name: String(raw.name ?? raw.poc_name ?? '').trim(),
})

export const getPocsByClient = async (clientId: number) => {
  const response = await apiRequest<unknown>('/pocs/list')
  const rawList = getList(response).filter((item): item is UnknownMap => Boolean(item && typeof item === 'object'))
  return rawList
    .filter((item) => asNumber(item.client_id) === clientId)
    .map(normalizePoc)
    .filter((item): item is PocOption => Boolean(item?.id && item.name))
}

const normalizeTaskType = (raw: UnknownMap): TaskTypeOption | null => {
  const status = String(raw.status ?? raw.is_active ?? '').trim().toLowerCase()
  const isActive = status === '' || status === '1' || status === 'active' || status === 'true'
  if (!isActive) return null

  const id = asNumber(raw.id ?? raw.task_type_id)
  const name = String(raw.name ?? raw.task_type ?? raw.title ?? '').trim()
  return id && name ? { id, name } : null
}

export const getTaskTypes = async () => {
  const response = await apiRequest<unknown>('/task-types/list')
  return getList(response)
    .map((item) => (item && typeof item === 'object' ? normalizeTaskType(item as UnknownMap) : null))
    .filter((item): item is TaskTypeOption => Boolean(item))
}

const normalizeBulkPriceTask = (raw: UnknownMap): BulkPriceTaskRecord => ({
  id: asNumber(raw.id ?? raw.task_id),
  description: String(raw.description ?? raw.title ?? '').trim(),
  created_at: String(raw.created_at ?? raw.date ?? '').trim(),
  due_date: String(raw.due_date ?? '').trim(),
  candidate_name: String(raw.candidate_name ?? '').trim(),
  company_name: String(raw.company_name ?? raw.client_name ?? '').trim(),
  status: String(raw.status ?? '').trim().toLowerCase(),
  assigned_to_name: String(raw.assigned_to_name ?? '').trim(),
  start_time: String(raw.start_time ?? '').trim(),
  end_time: String(raw.end_time ?? '').trim(),
  total_amount: asNumber(raw.total_amount ?? 0),
  support_type: String(raw.support_type ?? '').trim(),
  invoice_status: String(raw.invoice_status ?? '').trim().toLowerCase(),
  paid_amount: asNumber(raw.paid_amount ?? 0),
  pending_amount: asNumber(raw.pending_amount ?? raw.total_amount ?? 0),
})

export const getBulkPriceTasks = async (query: { from_date?: string; to_date?: string; client_id?: number; search?: string } = {}): Promise<BulkPriceListResponse> => {
  const params = new URLSearchParams()
  if (query.from_date) params.set('from_date', query.from_date)
  if (query.to_date) params.set('to_date', query.to_date)
  if (query.client_id) params.set('client_id', String(query.client_id))
  if (query.search) params.set('search', query.search)

  const endpoint = params.toString() ? `/tasks/bulk-price?${params.toString()}` : '/tasks/bulk-price'
  try {
    const response = await apiFetch(endpoint, { method: 'GET' })
    if (response.ok) {
      const payload = (await response.json()) as unknown
      const tasks = getList(payload)
        .map((item) => (item && typeof item === 'object' ? normalizeBulkPriceTask(item as UnknownMap) : null))
        .filter((item): item is BulkPriceTaskRecord => Boolean(item?.id))

      const typedPayload = payload && typeof payload === 'object' ? (payload as Record<string, unknown>) : {}
      const rawSummary = typedPayload.summary && typeof typedPayload.summary === 'object'
        ? (typedPayload.summary as Record<string, unknown>)
        : {}

      return {
        tasks,
        summary: {
          total_pending_tasks: asNumber(rawSummary.total_pending_tasks ?? tasks.length),
          total_pending_amount: asNumber(rawSummary.total_pending_amount ?? tasks.reduce((sum, row) => sum + row.pending_amount, 0)),
        },
      }
    }

    if (response.status !== 404) {
      const message = await response.text()
      throw new Error(message || `Request failed with status ${response.status}`)
    }

    // 404 fallback for environments that have not yet deployed /tasks/bulk-price route
    const fallbackTasks = await getTasks()
    const searchTerm = (query.search ?? '').trim().toLowerCase()
    const tasks = fallbackTasks
      .filter((task) => ['completed', 'cancelled'].includes(task.status))
      .filter((task) => task.total_amount === 0)
      .filter((task) => task.payment_status !== 'paid')
      .filter((task) => (query.client_id ? task.client_id === query.client_id : true))
      .filter((task) => (query.from_date ? task.due_date.slice(0, 10) >= query.from_date : true))
      .filter((task) => (query.to_date ? task.due_date.slice(0, 10) <= query.to_date : true))
      .filter((task) => {
        if (!searchTerm) return true
        return [task.candidate, task.client, task.task_type].some((value) => value.toLowerCase().includes(searchTerm))
      })
      .map((task) => ({
        id: task.id,
        description: task.description || task.title,
        created_at: task.due_date,
        due_date: task.due_date,
        candidate_name: task.candidate,
        company_name: task.client,
        status: task.status,
        assigned_to_name: task.assigned_to_name,
        start_time: task.time_start,
        end_time: task.time_end,
        total_amount: task.total_amount,
        support_type: task.task_type,
        invoice_status: '',
        paid_amount: 0,
        pending_amount: task.total_amount,
      }))
    return {
      tasks,
      summary: {
        total_pending_tasks: tasks.length,
        total_pending_amount: tasks.reduce((sum, row) => sum + row.pending_amount, 0),
      },
    }
  } catch (error) {
    if (error instanceof Error && !error.message.toLowerCase().includes('route not found')) {
      throw error
    }
    const fallbackTasks = await getTasks()
    const tasks = fallbackTasks
      .filter((task) => ['completed', 'cancelled'].includes(task.status))
      .filter((task) => task.total_amount === 0)
      .map((task) => ({
        id: task.id,
        description: task.description || task.title,
        created_at: task.due_date,
        due_date: task.due_date,
        candidate_name: task.candidate,
        company_name: task.client,
        status: task.status,
        assigned_to_name: task.assigned_to_name,
        start_time: task.time_start,
        end_time: task.time_end,
        total_amount: task.total_amount,
        support_type: task.task_type,
        invoice_status: '',
        paid_amount: 0,
        pending_amount: task.total_amount,
      }))
    return {
      tasks,
      summary: {
        total_pending_tasks: tasks.length,
        total_pending_amount: tasks.reduce((sum, row) => sum + row.pending_amount, 0),
      },
    }
  }
}

export const updateTaskPrices = async (updates: Array<{ task_id: number; amount: number }>) => {
  return apiRequest<{ updated_count?: number; success?: boolean; message?: string }>('/tasks/bulk-price/update', {
    method: 'POST',
    body: JSON.stringify(updates),
  })
}

const normalizeReportTask = (raw: UnknownMap): TaskRecord => ({
  ...normalizeTask(raw),
  due_date: String(raw.due_date ?? ''),
  time_start: String(raw.time_start ?? ''),
  time_end: String(raw.time_end ?? ''),
  assigned_at: String(raw.assigned_at ?? ''),
  assigned_by_id: String(raw.assigned_by_id ?? ''),
  assigned_by_name: String(raw.assigned_by ?? ''),
  task_start_time: String(raw.task_start_time ?? ''),
  task_end_time: String(raw.task_end_time ?? ''),
  duration: raw.duration == null ? Number.NaN : Number(raw.duration),
})

export const getTaskReport = async (query: {
  status?: string
  from_date?: string
  to_date?: string
  client_id?: number
  candidate_id?: number
  assigned_user_id?: number
  task_type_id?: number
} = {}) => {
  const params = new URLSearchParams()
  if (query.status) params.set('status', query.status)
  if (query.from_date) params.set('from_date', query.from_date)
  if (query.to_date) params.set('to_date', query.to_date)
  if (query.client_id) params.set('client_id', String(query.client_id))
  if (query.candidate_id) params.set('candidate_id', String(query.candidate_id))
  if (query.assigned_user_id) params.set('assigned_user_id', String(query.assigned_user_id))
  if (query.task_type_id) params.set('task_type_id', String(query.task_type_id))
  const endpoint = params.toString() ? `/reports/tasks?${params.toString()}` : '/reports/tasks'
  const response = await apiRequest<unknown>(endpoint)
  return getList(response)
    .map((item) => (item && typeof item === 'object' ? normalizeReportTask(item as UnknownMap) : null))
    .filter((item): item is TaskRecord => Boolean(item?.id))
}

export type TaskAssignmentReportRow = {
  task_id: number
  assigned_to_name: string
  created_at: string
  status: string
}

export const getTaskAssignmentReport = async (query: {
  status?: string
  from_date?: string
  to_date?: string
} = {}) => {
  const params = new URLSearchParams()
  if (query.status) params.set('status', query.status)
  if (query.from_date) params.set('from_date', query.from_date)
  if (query.to_date) params.set('to_date', query.to_date)

  const endpoint = params.toString() ? `/reports/task-assignments?${params.toString()}` : '/reports/task-assignments'
  const response = await apiRequest<unknown>(endpoint)

  return getList(response)
    .map((item) => {
      if (!item || typeof item !== 'object') return null
      const row = item as UnknownMap
      return {
        task_id: asNumber(row.task_id ?? row.id),
        assigned_to_name: String(row.assigned_to_name ?? '').trim(),
        created_at: String(row.created_at ?? row.date ?? '').trim(),
        status: String(row.status ?? '').trim().toLowerCase(),
      } as TaskAssignmentReportRow
    })
    .filter((item): item is TaskAssignmentReportRow => Boolean(item?.task_id))
}

export type TechVsTasksSummaryRow = {
  expert_id: number
  task_id: string
  technical_expert: string
  completed_seconds: number | null
  timed_count: number | null
  verified_count: number | null
  total_completed_hours: number | null
  completed_count: number
  success_count: number
  failed_count: number
  other_count: number
  success_ratio: number
}

export type TechVsTaskDetailRow = {
  outcome:string; reason:string; final_comment:string; author:string; actor_role:string; reviewed_at:string
  task_id: number
  candidate_name: string
  client_company: string
  task_type: string
  status: string
  task_date: string
  est_time: string
  estimated: boolean
  duration: number | null
  feedback_status: string
  average_score: number | null
  assigned_by: string
}

export const getTechVsTasksSummary = async (query: Record<string, string | number>) => {
  const params = new URLSearchParams()
  Object.entries(query).forEach(([k, v]) => { if (v !== '' && v !== undefined && v !== null) params.set(k, String(v)) })
  const endpoint = params.toString() ? `/manager/reports/tech-vs-tasks?${params.toString()}` : '/manager/reports/tech-vs-tasks'
  const response = await apiRequest<unknown>(endpoint,{suppressErrorToast:true})
  return getList(response).map((item) => {
    const row = item as UnknownMap
    return {
      expert_id: asNumber(row.expert_id),
      task_id: String(row.task_id ?? ''),
      technical_expert: String(row.technical_expert ?? ''),
      completed_seconds: row.completed_seconds == null ? null : asNumber(row.completed_seconds),
      timed_count: row.timed_count == null ? null : asNumber(row.timed_count),
      verified_count: row.verified_count == null ? null : asNumber(row.verified_count),
      total_completed_hours: row.total_completed_hours == null ? null : asNumber(row.total_completed_hours),
      completed_count: asNumber(row.completed_count),
      success_count: asNumber(row.success_count),
      failed_count: asNumber(row.failed_count),
      other_count: asNumber(row.other_count),
      success_ratio: asNumber(row.success_ratio),
    } as TechVsTasksSummaryRow
  })
}

export const getTechVsTaskDetails = async (payload: Record<string, string | number>) => {
  const response = await apiRequest<unknown>('/manager/reports/tech-vs-task-details', {
    method: 'POST',
    body: JSON.stringify(payload),
  })
  return getList(response).map((item) => {
    const row = item as UnknownMap
    return {
      task_id: asNumber(row.task_id),
      candidate_name: String(row.candidate_name ?? ''),
      client_company: String(row.client_company ?? ''),
      task_type: String(row.task_type ?? ''),
      status: String(row.status ?? row.status_name ?? row.task_status ?? ''),
      task_date: String(row.task_date ?? ''),
      est_time: String(row.est_time ?? ''),
      outcome:String(row.outcome??''),reason:String(row.reason??''),final_comment:String(row.final_comment??''),
      author:String(row.author??''),actor_role:String(row.actor_role??''),reviewed_at:String(row.reviewed_at??''),
      estimated: asNumber(row.estimated) === 1,
      duration: row.duration == null ? null : asNumber(row.duration),
      feedback_status: String(row.feedback_status ?? ''),
      average_score: row.average_score === null ? null : asNumber(row.average_score),
      assigned_by: String(row.assigned_by ?? ''),
    } as TechVsTaskDetailRow
  })
}

export type ManagerReportFilters = {
  sort?: string; direction?: string
  candidate_id?: string
  expert_id?: string
  task_type_id?: string
  client_id?: string
  from_date?: string
  to_date?: string
  page?: number
  limit?: number
}

export type ManagerReportListResponse = {
  items: unknown[]
  total_records: number
  total_pages: number
  page: number
  limit: number
}

export const getManagerReportList = async (endpoint: string, filters: ManagerReportFilters): Promise<ManagerReportListResponse> => {
  const params = new URLSearchParams()
  Object.entries(filters).forEach(([k, v]) => {
    if (v !== '' && v !== undefined && v !== null) params.set(k, String(v))
  })
  const response = await apiRequest<Record<string, unknown>>(`${endpoint}?${params.toString()}`,{suppressErrorToast:true})
  return {
    items: getList(response),
    total_records: asNumber(response.total_records),
    total_pages: asNumber(response.total_pages),
    page: asNumber(response.page),
    limit: asNumber(response.limit),
  }
}


export type RecalculateTaskDurationResponse = {
  success: boolean
  updated: number
  skipped: number
}

export const recalculateTaskDuration = async () => apiRequest<RecalculateTaskDurationResponse>('/reports/recalculate-task-duration', {
  method: 'POST',
})

export const getManagerReportTaskDetails = async (taskId: number) => {
  const response = await apiRequest<Record<string, unknown>>(`/manager/reports/task-details/${taskId}`)
  const data = response.data
  return data && typeof data === 'object' ? (data as Record<string, unknown>) : {}
}

export type ExpertAvailabilityMatrixFilters = { date?: string; expert_id?: string; task_type_id?: string; status?: string }
export type ExpertAvailabilityMatrixResponse = {
  legacy_zone?: string | null
  invalid_slots?: number
  date: string
  experts: Array<{ id: number; name: string }>
  slots: Array<{ slot_key: string; est_label: string; tasks_by_expert: Record<string, { candidate_name: string; task_type: string; status_key: string }> }>
  filters: { experts: Array<{ id: number; name: string }>; task_types: Array<{ id: number; name: string }>; statuses: Array<{ key: string; label: string }> }
}

export const getExpertAvailabilityMatrixReport = async (filters: ExpertAvailabilityMatrixFilters) => {
  const params = new URLSearchParams()
  Object.entries(filters).forEach(([k,v])=>{ if(v) params.set(k, String(v)) })
  const endpoint = params.toString() ? `/manager/reports/expert-availability-matrix?${params.toString()}` : '/manager/reports/expert-availability-matrix'
  const response = await apiRequest<Record<string, unknown>>(endpoint,{suppressErrorToast:true})
  const data = (response.data && typeof response.data === 'object' ? response.data : {}) as Record<string, unknown>
  return data as unknown as ExpertAvailabilityMatrixResponse
}
