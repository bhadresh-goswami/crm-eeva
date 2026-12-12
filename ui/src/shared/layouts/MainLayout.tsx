import { useEffect, useState } from 'react'
import { Outlet } from 'react-router-dom'
import Header from '../components/Header'
import Sidebar from '../components/Sidebar'
import CurrentRunningTaskBar from '../components/CurrentRunningTaskBar'
import { useAuth } from '../../context/AuthContext'

const narrowScreenQuery = '(max-width: 900px)'

const MainLayout = () => {
  const [narrowScreen, setNarrowScreen] = useState(() => window.matchMedia(narrowScreenQuery).matches)
  const [desktopOpen, setDesktopOpen] = useState(true)
  const [drawerOpen, setDrawerOpen] = useState(false)
  const { user } = useAuth()
  const sidebarOpen = narrowScreen ? drawerOpen : desktopOpen

  useEffect(() => {
    const media = window.matchMedia(narrowScreenQuery)
    const updateScreen = () => {
      setNarrowScreen(media.matches)
      setDrawerOpen(false)
    }
    media.addEventListener('change', updateScreen)
    return () => media.removeEventListener('change', updateScreen)
  }, [])

  useEffect(() => {
    if (!narrowScreen || !drawerOpen) return
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key === 'Escape') {
        setDrawerOpen(false)
        document.getElementById('workspace-menu-toggle')?.focus()
      }
    }
    window.addEventListener('keydown', closeOnEscape)
    return () => window.removeEventListener('keydown', closeOnEscape)
  }, [narrowScreen, drawerOpen])

  return (
    <div className={`app-layout ${sidebarOpen ? 'app-layout--nav-open' : 'app-layout--nav-closed'}`}>
      <Sidebar isOpen={sidebarOpen} onNavigate={() => setDrawerOpen(false)} />
      {narrowScreen && drawerOpen && (
        <button className="workspace-sidebar-backdrop" type="button" onClick={() => setDrawerOpen(false)} aria-label="Close navigation" />
      )}
      <div className="workspace-body">
        <Header
          menuOpen={sidebarOpen}
          onMenuToggle={() => narrowScreen ? setDrawerOpen((open) => !open) : setDesktopOpen((open) => !open)}
        />
        <main className="main-content">
          {user?.role === 'expert' ? <CurrentRunningTaskBar /> : null}
          <Outlet />
        </main>
      </div>
    </div>
  )
}

export default MainLayout
