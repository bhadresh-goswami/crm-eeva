// Compare database wall clocks without assuming the user's browser zone or
// treating the difference as verified elapsed time across DST transitions.
function wallClock(value: string) {
  const stamp = value.replace(' ', 'T')
  if (!/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d$/.test(stamp)) return NaN
  const ms = Date.parse(stamp + 'Z')
  return Number.isFinite(ms) && new Date(ms).toISOString().slice(0,19) === stamp ? ms : NaN
}

export function compareClock(row: {
  task_start_time?: string | null
  task_end_time?: string | null
  duration?: number | string | null
}): { seconds?: number; check: string } {
  const {task_start_time: start, task_end_time: end, duration} = row
  if (start === undefined || end === undefined) return {check:'Times unavailable'}
  if (!start && !end) return {check:'No times recorded'}
  if (!start || !end) return {check: start ? 'No end recorded' : 'No start recorded'}
  const seconds = (wallClock(end) - wallClock(start)) / 1000
  if (!Number.isFinite(seconds)) return {check:'Invalid timestamp'}
  if (seconds < 0) return {check:'End before start'}
  if (duration == null || String(duration).trim() === '') return {seconds, check:'No stored minutes'}
  const stored = Number(duration)
  if (!Number.isInteger(stored) || stored < 0) return {seconds, check:'Invalid minutes'}
  return {seconds, check: Math.floor(seconds / 60) === stored ? 'Whole minutes match' : 'Duration mismatch'}
}
