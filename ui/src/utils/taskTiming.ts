import { parseEastern } from './timezone.ts'

const clock = /^(?:[01]\d|2[0-3]):[0-5]\d(?::[0-5]\d)?$/

export function scheduledEnd(date: string, start: string, end: string) {
  if (!clock.test(end)) return null
  const day = new Date(date+'T00:00:00Z')
  if (!Number.isFinite(day.getTime()) || day.toISOString().slice(0,10)!==date) return null
  if (clock.test(start) && end.slice(0,5)<start.slice(0,5)) day.setUTCDate(day.getUTCDate()+1)
  return parseEastern(day.toISOString().slice(0,10), end)?.getTime() ?? null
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

// Deadline variance and elapsed work are independent. Never infer the zone of a
// legacy schedule from the browser, task title or stored duration.
const deadlineLabel = new Intl.DateTimeFormat('en-US',{
  timeZone:'America/New_York',month:'short',day:'numeric',year:'numeric',
  hour:'numeric',minute:'2-digit',timeZoneName:'short'
})
function span(minutes:number) {
  return [Math.floor(minutes/1440)+'d',Math.floor(minutes/60)%24+'h',minutes%60+'m']
    .filter(part=>!part.startsWith('0')).join(' ') || '0m'
}
export function reminderTiming(end:number, startedSeconds:number|undefined, now:number) {
  const start=(startedSeconds || 0)*1000
  if (!(end>0) || !Number.isFinite(new Date(end).getTime()) || start>now) return null
  const late=Math.floor((now-end)/60000)
  const label=late<0 ? 'ends in '+span(-late) : late===0 ? 'due now' : span(late)+' past scheduled end'
  const elapsed=start>0 ? 'Running for '+span(Math.floor((now-start)/60000)) : 'Elapsed time unverified'
  return {late,timing:'· Scheduled end '+deadlineLabel.format(end)+' ('+label+'). '+elapsed}
}
