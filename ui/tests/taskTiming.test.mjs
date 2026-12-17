import { test } from 'node:test'
import assert from 'node:assert/strict'
import { scheduledEnd, reminderStage, plannedMinutes, extraMinutes } from '../src/utils/taskTiming.ts'

test('scheduled end uses Eastern time and includes overnight tasks', () => {
  assert.equal(scheduledEnd('2026-12-15', '10:00', '11:00:00'), Date.parse('2026-12-15T16:00Z'))
  assert.equal(scheduledEnd('2026-12-15', '23:30', '00:30'), Date.parse('2026-12-16T05:30Z'))
  assert.equal(scheduledEnd('2026-02-30', '09:00', '10:00'), null)
  assert.equal(scheduledEnd('2026-12-15', '09:00', ''), null)
})

test('duration variance separates time spent from scheduled end', () => {
  assert.equal(plannedMinutes('23:45', '00:45'), 60)
  assert.equal(extraMinutes('10:00', '11:00', 75), 15)
  assert.equal(extraMinutes('10:00', '11:00', 50), 0)
  assert.equal(extraMinutes('10:00', '11:00', NaN), null)
})

test('reminders escalate at the correct threshold for each role', () => {
  assert.deepEqual([-6, -5, -1, 0, 4, 5, 35].map(m => reminderStage('expert', m)), [null, -5, -5, 0, 0, 5, 5])
  assert.equal(reminderStage('coordinator', 14), null)
  assert.equal(reminderStage('coordinator', 15), 15)
  assert.equal(reminderStage('manager', 29), null)
  assert.equal(reminderStage('manager', 30), 30)
  assert.equal(reminderStage('admin', 60), null)
})

test('Eastern reminders handle summer offset and daylight saving changes', () => {
  assert.equal(scheduledEnd('2026-06-10', '10:00', '11:00'), Date.parse('2026-06-10T15:00Z'))
  assert.equal(scheduledEnd('2026-03-07', '23:00', '03:30'), Date.parse('2026-03-08T07:30Z'))
  assert.equal(scheduledEnd('2026-03-08', '01:30', '02:30'), null)
  assert.equal(scheduledEnd('2026-11-01', '00:30', '01:30'), null)
})

import { reminderTiming } from '../src/utils/taskTiming.ts'
test('no overdue estimate from an unknown schedule or a future start',()=>{
  assert.equal(reminderTiming(0,10,20000),null)
  assert.equal(reminderTiming(NaN,10,20000),null)
  assert.equal(reminderTiming(1000,30,20000),null)
})
test('late starts show actual elapsed separately from deadline variance',()=>{
  const end=Date.parse('2026-12-16T16:00:00Z')
  const now=end+812*60000
  const {timing}=reminderTiming(end,(now-5*60000)/1000,now)
  assert.match(timing,/13h 32m past scheduled end/)
  assert.match(timing,/Running for 5m/)
  assert.match(timing,/11:00 AM EST/)
})
