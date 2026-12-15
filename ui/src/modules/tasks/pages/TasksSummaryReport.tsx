import ManagerReportPageBase from './ManagerReportPageBase'

const TasksSummaryReport = () => (
  <ManagerReportPageBase
    title="Tasks Summary"
    subtitle="Comprehensive operational summary of all assigned tasks."
    endpoint="/manager/reports/tasks-summary"
    columns={[
      { key: 'taskId', label: 'Task ID' },
      { key: 'candidate', label: 'Candidate' },
      { key: 'clientCompany', label: 'Client Company' },
      { key: 'taskType', label: 'Task Type' },
      { key: 'technicalExpert', label: 'Technical Expert' },
      { key: 'assignedBy', label: 'Assigned By' },
      { key: 'status', label: 'Status' },
      { key: 'dueDate', label: 'Due Date' },
      { key: 'assigned_at', label: 'Assigned At' },
      { key: 'schedule', label: 'Schedule' },
      { key: 'task_start_time', label: 'Actual Start' },
      { key: 'task_end_time', label: 'Actual End' },
      { key: 'planned', label: 'Planned (min)' },
      { key: 'duration', label: 'Duration (min)' },
      { key: 'extra', label: 'Overtime (min)' },
      { key: 'estTime', label: 'ET Time' },
      { key: 'averageScore', label: 'Average Score' },
      { key: 'action', label: 'Action' },
    ]}
  />
)

export default TasksSummaryReport
