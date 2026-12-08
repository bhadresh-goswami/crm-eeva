import { NavLink } from 'react-router-dom'
import RoleDashboard from '../components/RoleDashboard'
import DeliveryHealthPanel from '../components/DeliveryHealthPanel'
import AdminDayEndPanel from '../components/AdminDayEndPanel'

const AdminDashboard = () => (
  <>
    <div className="workspace-actions"><NavLink to="/admin/reports">Open Admin Reports</NavLink></div>
    <AdminDayEndPanel />
    <DeliveryHealthPanel />
    <RoleDashboard roleLabel="Admin" mode="admin" />
  </>
)

export default AdminDashboard
