import { parseISTDateTime } from './timezone.ts'

const clock = /^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/

export function scheduledEnd(date: string, start: string, end: string) {
  if (!clock.test(end)) return null
  const finish = parseISTDateTime(date, end)
  if (!finish || new Date(finish.getTime() + 330 * 60000).toISOString().slice(0, 10) !== date) return null
  const begin = clock.test(start) && parseISTDateTime(date, start)
  return finish.getTime() + (begin && finish < begin ? 86400000 : 0)
}

export function reminderStage(role: string, minutesLate: number) {
  if (role === 'manager') return minutesLate >= 30 ? 30 : null
  if (role === 'coordinator') return minutesLate >= 15 ? 15 : null
  if (role !== 'expert' && role !== 'expertlead') return null
  if (minutesLate >= 5) return 5
  if (minutesLate >= 0) return 0
  return minutesLate >= -5 ? -5 : null
}

export function plannedMinutes(start: string, end: string) {
  if (!clock.test(start) || !clock.test(end)) return null
  const minutes = (value: string) => Number(value.slice(0, 2)) * 60 + Number(value.slice(3, 5))
  return (minutes(end) - minutes(start) + 1440) % 1440
}

export function extraMinutes(start: string, end: string, actual: number) {
  const planned = plannedMinutes(start, end)
  return planned === null || !Number.isFinite(actual) ? null : Math.max(0, actual - planned)
}
