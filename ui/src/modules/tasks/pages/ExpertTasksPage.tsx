import { useEffect, useState } from 'react'
import ExpertGroupedTaskBoard from '../components/ExpertGroupedTaskBoard'
import { getExpertTasks, type ExpertTaskItem } from '../api/expertTasksApi'
import { useAuth } from '../../../context/AuthContext'
import ExpertWorkspaceHeader from '../../../shared/components/ExpertWorkspaceHeader'

const ExpertTasksPage = () => {
  const { user } = useAuth()
  const [tasks, setTasks] = useState<ExpertTaskItem[]>([])
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState<string | null>(null)

  const loadTasks = async () => {
    setLoading(true)
    setError(null)
    try {
      const result = await getExpertTasks()
      setTasks(result)
    } catch (loadError) {
      setError(loadError instanceof Error ? loadError.message : 'Unable to fetch tasks.')
    } finally {
      setLoading(false)
    }
  }

  useEffect(() => {
    let mounted = true
    const load = async () => {
      if (!mounted) return
      await loadTasks()
    }
    void load()
    return () => {
      mounted = false
    }
  }, [])

  return (
    <section className="expert-tasks-page">
      <ExpertWorkspaceHeader title="Tasks" />
      <ExpertGroupedTaskBoard
        tasks={tasks}
        loading={loading}
        error={error}
        currentUserId={Number(user?.id ?? 0)}
        onTaskUpdated={loadTasks}
      />
    </section>
  )
}

export default ExpertTasksPage
