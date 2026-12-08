import RoleDashboard from '../components/RoleDashboard'
import AdminDayEndPanel from '../components/AdminDayEndPanel'

const AdminDashboard = () => (
  <>
    <AdminDayEndPanel />
    <RoleDashboard roleLabel="Admin" mode="admin" />
  </>
)

export default AdminDashboard
