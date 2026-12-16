import test from 'node:test'
import assert from 'node:assert/strict'
import {compareClock} from '../src/modules/tasks/pages/legacyClock.ts'

test('legacy comparison uses dated clocks and whole minutes', () => {
  const row = {task_start_time:'2026-12-16 23:45:00',task_end_time:'2026-12-17 01:00:59',duration:'75'}
  assert.deepEqual(compareClock(row), {seconds:4559,check:'Whole minutes match'})
  assert.equal(compareClock({...row,duration:60}).check,'Duration mismatch')
  assert.equal(compareClock({...row,duration:null}).check,'No stored minutes')
  assert.equal(compareClock({...row,task_end_time:row.task_start_time,duration:0}).seconds,0)
})

test('unavailable or invalid clocks never generate minutes', () => {
  for (const end of [undefined,null,'2026-02-30 12:00:00','2026-01-01 10:00:00','11:00:00']) {
    assert.equal(compareClock({task_start_time:'2026-01-01 11:00:00',task_end_time:end}).seconds,undefined)
  }
})
