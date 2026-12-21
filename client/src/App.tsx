import { useEffect, useState } from 'react'
import { StoreProvider, useStore } from './services/store'
import Auth from './pages/Auth'
import Public from './pages/Public'
import ReplyDetailPage from './pages/ReplyDetailPage'
import VoterDashboard from './pages/VoterDashboard'
import Workspace from './Workspace'

function Router() {
  const { user } = useStore()
  const [hash, setHash] = useState(location.hash)
  useEffect(() => {
    const h = () => setHash(location.hash)
    window.addEventListener('hashchange', h)
    return () => window.removeEventListener('hashchange', h)
  }, [])
  const m = hash.match(/^#\/p\/([^/]+)/)
  if (m) return <Public slug={m[1]} />
  const rb = hash.match(/^#\/balasan\/([^/]+)/)
  if (rb) return <ReplyDetailPage responseId={decodeURIComponent(rb[1])} />
  // Riwayat pengisi: #/riwayat (termasuk alias #/riwayat-saya) dan
  // alias #/dashboard-pengisi — hasil resolusi konflik T5, kedua rute dipertahankan.
  if (hash.startsWith('#/riwayat') || hash.startsWith('#/dashboard-pengisi')) return <VoterDashboard />
  return user ? <Workspace /> : <Auth />
}

export default function App() {
  return (
    <StoreProvider>
      <Router />
    </StoreProvider>
  )
}
