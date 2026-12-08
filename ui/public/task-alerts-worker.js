self.addEventListener('push', (event) => {
  const alert = event.data?.json()
  if (!alert?.id || !alert.title) return
  event.waitUntil(self.registration.showNotification(alert.title, {
    body: alert.body,
    tag: `crm-task-alert-${alert.id}`,
    requireInteraction: true,
    data: { taskId: alert.taskId },
  }))
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  event.waitUntil((async () => {
    const target = new URL('/tasks', self.location.origin)
    const taskId = Number(event.notification.data?.taskId)
    if (Number.isSafeInteger(taskId) && taskId > 0) target.searchParams.set('task', String(taskId))
    const url = target.href
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
    const existing = windows.find((window) => window.url === url)
    if (existing) return existing.focus()
    return self.clients.openWindow(url)
  })())
})
