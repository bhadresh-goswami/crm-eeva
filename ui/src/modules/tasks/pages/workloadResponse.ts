export type WorkloadCounts = {
  ownerId: number
  coordinatorName: string
  assignedTasks: number
  pendingTasks: number
  inProgressTasks: number
  completedTasks: number
  overdueTasks: number
  totalActiveTasks: number
  workedSeconds?: number
  timedTasks?: number
  verifiedTasks?: number
  totalWorkMinutes: number
}

export function parseDateOnly(value: unknown) {
  if (typeof value !== 'string' || !/^\d{4}-\d{2}-\d{2}$/.test(value)) return null
  const [year,month,day] = value.split('-').map(Number)
  const date = new Date(year,month-1,day)
  return date.getFullYear()===year && date.getMonth()===month-1 && date.getDate()===day ? date : null
}

export function defaultWorkloadRange(today: string) {
  const start = new Date(today+'T00:00:00Z')
  const day = start.getUTCDate()
  start.setUTCMonth(start.getUTCMonth()-3,1)
  const last = new Date(Date.UTC(start.getUTCFullYear(),start.getUTCMonth()+1,0))
  start.setUTCDate(Math.min(day,last.getUTCDate()))
  return {from:start.toISOString().slice(0,10),to:today,includeOpen:true}
}

export function readWorkload(payload: unknown, requested: {from:string;to:string}) {
  if (!payload || typeof payload !== 'object') return null
  const {success,data,from,to} = payload as Record<string,unknown>
  if (success===false || !Array.isArray(data)) return null
  const fields = ['ownerId','assignedTasks','pendingTasks','inProgressTasks','completedTasks',
    'overdueTasks','totalActiveTasks','totalWorkMinutes'] as const
  const rows: WorkloadCounts[] = []
  for (const item of data) {
    if (!item || typeof item.coordinatorName !== 'string') return null
    const row = {coordinatorName:item.coordinatorName} as WorkloadCounts
    for (const key of fields) {
      const value = item[key]
      if (typeof value !== 'number' && !(typeof value === 'string' && /^\d+$/.test(value))) return null
      if (!Number.isSafeInteger(Number(value)) || Number(value)<0) return null
      row[key]=Number(value)
    }
    for (const key of ['workedSeconds','timedTasks','verifiedTasks'] as const) {
      if (Number.isSafeInteger(item[key]) && item[key]>=0) row[key]=item[key]
    }
    rows.push(row)
  }
  // The request always includes both dates, even for the initial three-month view.
  const range = typeof from==='string' && typeof to==='string' && parseDateOnly(from) &&
    parseDateOnly(to) && from<=to ? {from,to} : requested
  return {from:range.from,to:range.to,rows}
}
