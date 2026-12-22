import { apiFetch } from './client'
import { alertBus } from '../shared/alerts/alertBus'

// Reserve a tab during the click. When popups are blocked, download instead.
export async function openTaskAttachment(taskId: number | string, reference: string) {
  const file = reference.split('/').pop() || ''
  const tab = /\.(pdf|png|jpe?g)$/i.test(file) ? window.open('about:blank', '_blank') : null
  if (tab) tab.opener = null
  try {
    const params = new URLSearchParams({ task_id: String(taskId), file })
    const response = await apiFetch(`/tasks/file?${params}`)
    if (!response.ok) {
      const body = await response.json().catch(() => null)
      throw new Error(body?.message || body?.error || 'Unable to open the task attachment.')
    }
    const blob = await response.blob()
    if (!blob.size || /json|html/i.test(blob.type)) throw new Error('The server did not return a document.')
    const url = URL.createObjectURL(blob)
    window.setTimeout(() => URL.revokeObjectURL(url), 120000)
    if (tab && !tab.closed && ['application/pdf', 'image/png', 'image/jpeg'].includes(blob.type)) {
      tab.location.replace(url)
      return
    }
    tab?.close()
    const link = document.createElement('a')
    link.href = url
    link.download = file
    document.body.appendChild(link)
    link.click()
    link.remove()
  } catch (error) {
    tab?.close()
    alertBus.showToast({ type: 'error', title: 'Task attachment', message: error instanceof Error ? error.message : 'Unable to open file.' })
  }
}
