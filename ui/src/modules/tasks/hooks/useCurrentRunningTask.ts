import { plannedMinutes } from '../../../utils/taskTiming'
import { useCallback, useEffect, useState } from 'react'
import { getExpertTasks, RUNNING_TASK_CHANGED_EVENT, type ExpertTaskItem } from '../api/expertTasksApi'

const POLL_INTERVAL_MS = 20_000

export const getScheduledMinutes = (task: ExpertTaskItem | null) =>
  task?.duration || (task ? plannedMinutes(task.start_time, task.end_time) ?? 0 : 0)

export const getTaskStartTime = (task: ExpertTaskItem | null) => {
  if (task?.started_epoch) return task.started_epoch * 1000
  if (!task?.task_start_time) return 0
  const value = task.task_start_time.trim()
  const parsed = new Date(`${value.replace(' ', 'T')}${/[zZ]|[+-]\d\d:\d\d$/.test(value) ? '' : 'Z'}`)
  return Number.isNaN(parsed.getTime()) ? 0 : parsed.getTime()
}

export const useCurrentRunningTask = () => {
  const [state,setState]=useState<'loading'|'ready'|'failed'>('loading')
  const [runningTask, setRunningTask] = useState<ExpertTaskItem | null>(null)

  const refresh = useCallback(async () => {
    try {
      const tasks = await getExpertTasks({ activeOnly: true })
      setState('ready')
      setRunningTask(tasks.find((task) => task.is_own_task === 1 && ['in progress','active','running'].includes(task.status_name.trim().toLowerCase().replace('_',' '))) ?? null)
    } catch {
      setState('failed')
    }
  }, [])

  useEffect(() => {
    const initial=window.setTimeout(()=>void refresh(),0)
    const poll = window.setInterval(() => void refresh(), POLL_INTERVAL_MS)
    const handleTaskChange = () => void refresh()
    window.addEventListener(RUNNING_TASK_CHANGED_EVENT, handleTaskChange)
    return () => {
      window.clearTimeout(initial)
      window.clearInterval(poll)
      window.removeEventListener(RUNNING_TASK_CHANGED_EVENT, handleTaskChange)
    }
  }, [refresh])

  return {runningTask,state}
}
