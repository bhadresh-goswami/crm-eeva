export type Cell = string | number | null
export type ReportRow = Record<string, Cell>
export type Column = { key: string; label: string; type?: 'number' | 'money' | 'scheduled' }
export type Option = { id: number | string; name: string }
export type Options = Record<string, Option[]>

const column = (key: string, label: string, type?: Column['type']): Column => ({ key, label, type })
const taskColumns = [
  column('id', 'Task ID', 'number'), column('title', 'Title'), column('client', 'Client'), column('candidate', 'Candidate'),
  column('employee', 'Assigned employee'), column('task_type', 'Task type'), column('status', 'Task status'),
  column('scheduled_at', 'Scheduled start (ET)', 'scheduled'),
]
const directoryColumns = [column('id', 'ID', 'number'), column('name', 'Name')]
const directoryEnd = [column('email', 'Email'), column('mobile', 'Phone'), column('status', 'Status'), column('created_at', 'Created at')]

export const reports = {
  tasks: { label: 'Tasks', description: 'Task status, ownership, scheduling, and overall ratings.', columns: [
    ...taskColumns, column('duration', 'Recorded minutes', 'number'), column('rating', 'Overall rating', 'number'),
    column('feedback_status', 'Feedback'), column('payment_status', 'Payment status'), column('amount', 'Task value (INR)', 'money'),
  ] },
  feedback: { label: 'Feedback & ratings', description: 'Latest submitted feedback for each task, including ratings and written feedback.', columns: [
    ...taskColumns, column('rating', 'Overall rating', 'number'), column('communication', 'Communication', 'number'),
    column('technical', 'Technical', 'number'), column('confidence', 'Confidence', 'number'), column('strengths', 'Strengths'),
    column('area_of_improvements', 'Areas for improvement'), column('recommendations', 'Recommendations'),
    column('next_action', 'Next action'), column('additional_feedback', 'Additional feedback'),
    column('custom_fields', 'Template-specific responses'), column('feedback_at', 'Feedback submitted at'),
  ] },
  clients: { label: 'Clients', description: 'Client records, contact details, billing type, and status.', columns: [
    ...directoryColumns, column('company_name', 'Company'), ...directoryEnd,
    column('address', 'Address'), column('gst', 'GST number'), column('billing_type', 'Billing type'),
  ] },
  contacts: { label: 'Client contacts', description: 'Points of contact and the clients they belong to.', columns: [
    ...directoryColumns, column('client', 'Client'), ...directoryEnd,
  ] },
  candidates: { label: 'Candidates', description: 'Candidate records by client and status.', columns: [
    ...directoryColumns, column('candidate_code', 'Candidate code'), column('client', 'Client'), ...directoryEnd,
  ] },
  workload: { label: 'Employee workload', description: 'Assignments by status, scheduled minutes, and time recorded between task start and end.', columns: [
    ...directoryColumns, column('role', 'Role'), column('status', 'Employee status'), column('assigned', 'Total assignments', 'number'),
    column('pending', 'Pending or assigned', 'number'), column('running', 'In progress', 'number'),
    column('completed', 'Completed', 'number'), column('cancelled', 'Cancelled', 'number'),
    column('scheduled_minutes', 'Scheduled minutes', 'number'), column('work_minutes', 'Actual minutes', 'number'),
  ] },
  revenue: { label: 'Revenue', description: 'Recorded value of completed tasks in INR, with billing and payment status.', columns: [
    ...taskColumns, column('amount', 'Task revenue (INR)', 'money'), column('payment_status', 'Payment status'),
    column('billing_status', 'Billing status'), column('invoice_id', 'Invoice ID', 'number'), column('paid_at', 'Recorded payment date'),
  ] },
} as const

export type Report = keyof typeof reports
const eastern = new Intl.DateTimeFormat('en-CA', {
  timeZone: 'America/New_York', year: 'numeric', month: '2-digit', day: '2-digit',
  hour: '2-digit', minute: '2-digit', second: '2-digit', hourCycle: 'h23',
})

export const easternScheduled = (value: Cell) => {
  const instant = new Date(String(value).replace(' ', 'T') + '+05:30')
  if (Number.isNaN(instant.getTime())) return String(value)
  const parts = Object.fromEntries(eastern.formatToParts(instant).map(part => [part.type, part.value]))
  return `${parts.year}-${parts.month}-${parts.day} ${parts.hour}:${parts.minute}:${parts.second}`
}
