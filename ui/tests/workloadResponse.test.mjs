import test from 'node:test'
import assert from 'node:assert/strict'
import { defaultWorkloadRange, parseDateOnly, readWorkload } from '../src/modules/tasks/pages/workloadResponse.ts'

const range={from:'2026-09-17',to:'2026-12-17'}
test('missing or invalid response dates preserve requested dates as a pair',()=>{
  for (const from of [undefined,null,42,'','2026-02-30','2027-01-01']) {
    assert.equal(parseDateOnly(undefined),null)
    assert.deepEqual(readWorkload({data:[],from,to:'2026-11-30'},range),{...range,rows:[]})
  }
  assert.equal(defaultWorkloadRange('2024-05-31').from,'2024-02-29')
})
test('invalid payloads fail safely before rendering',()=>{
  for (const payload of [null,'<html>',{}, {success:false,data:[]},{data:[null]},{data:[{}]}]) {
    assert.equal(readWorkload(payload,range),null)
  }
})
test('valid rows without date metadata still render',()=>{
  const row={ownerId:1,coordinatorName:'Demo',assignedTasks:1,pendingTasks:0,inProgressTasks:0,
    completedTasks:0,overdueTasks:0,totalActiveTasks:1,totalWorkMinutes:'75'}
  assert.deepEqual(readWorkload({data:[row]},range),{...range,rows:[{...row,totalWorkMinutes:75}]})
})
