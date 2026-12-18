import { TaskCompletion } from '../../modules/tasks/hooks/taskCompletion'
import { TeamReminders } from '../components/TaskReminders'
import { useState } from 'react'
import { Outlet } from 'react-router-dom'
import Header from '../components/Header'
import Sidebar from '../components/Sidebar'
import CurrentRunningTaskBar from '../components/CurrentRunningTaskBar'
import { useAuth } from '../../context/AuthContext'

const MainLayout = () => {
  const [isSidebarOpen, setIsSidebarOpen] = useState(true)
  const [requestedId, request] = useState<number | null>(null)
  const { user } = useAuth()

  return (
    <div className={`app-layout ${isSidebarOpen ? 'app-layout--nav-open' : 'app-layout--nav-closed'}`}>
      <Header onMenuToggle={() => setIsSidebarOpen((prev) => !prev)} />
      <Sidebar isOpen={isSidebarOpen} onClose={() => setIsSidebarOpen(false)} />
      <main className="main-content">
        <TaskCompletion.Provider value={{ requestedId, request }}>
          {user?.role === 'expert' || user?.role === 'expertlead' ? <CurrentRunningTaskBar key={user.id} /> : <TeamReminders key={user?.id} />}
          <Outlet />
        </TaskCompletion.Provider>
      </main>
    </div>
  )
}

export default MainLayout
