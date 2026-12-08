import RoleDashboard from '../components/RoleDashboard'
import DeliveryHealthPanel from '../components/DeliveryHealthPanel'
import AdminDayEndPanel from '../components/AdminDayEndPanel'

const AdminDashboard = () => (
  <>
    <AdminDayEndPanel />
    <DeliveryHealthPanel />
    <RoleDashboard roleLabel="Admin" mode="admin" />
  </>
)

export default AdminDashboard
