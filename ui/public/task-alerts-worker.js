self.addEventListener('push', (event) => {
  const alert = event.data?.json()
  if (!alert?.id || !alert.title) return
  event.waitUntil(self.registration.showNotification(alert.title, {
    body: alert.body,
    tag: `crm-task-alert-${alert.id}`,
    requireInteraction: true,
    data: { url: '/tasks' },
  }))
})

self.addEventListener('notificationclick', (event) => {
  event.notification.close()
  event.waitUntil((async () => {
    const url = new URL('/tasks', self.location.origin).href
    const windows = await self.clients.matchAll({ type: 'window', includeUncontrolled: true })
    const existing = windows.find((window) => window.url === url)
    if (existing) return existing.focus()
    return self.clients.openWindow(url)
  })())
})
