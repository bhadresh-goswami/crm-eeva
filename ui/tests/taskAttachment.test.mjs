import test from 'node:test'
import assert from 'node:assert/strict'
import { readFileSync } from 'node:fs'
import { runInNewContext } from 'node:vm'
import ts from 'typescript'

const source = readFileSync(new URL('../src/api/taskAttachment.ts', import.meta.url), 'utf8')
const js = ts.transpile(source, { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 })

async function open(response, blocked = false) {
  const events = []
  const tab = { close: () => events.push('closed'), location: { replace: url => events.push(url) } }
  const exports = {}
  runInNewContext(js, {
    exports, URLSearchParams, Error,
    URL: { createObjectURL: () => 'blob:preview' },
    window: { open: () => blocked ? null : tab, setTimeout() {} },
    document: { body: { appendChild() {} }, createElement: () => ({ click() { events.push(this.download) }, remove() {} }) },
    require: () => ({
      apiFetch: path => { events.push(path); return response },
      alertBus: { showToast: toast => events.push(toast.message) },
    }),
  })
  await exports.openTaskAttachment(23, 'supporting-document/candidate resume.pdf')
  assert.equal(events.shift(), '/tasks/file?task_id=23&file=candidate+resume.pdf')
  return events
}

test('preview a PDF from the authenticated response', async () => {
  assert.deepEqual(await open(new Response('pdf', { headers: { 'Content-Type': 'application/pdf' } })), ['blob:preview'])
})
test('download documents when preview is unavailable', async () => {
  assert.deepEqual(await open(new Response('doc')), ['closed', 'candidate resume.pdf'])
  assert.deepEqual(await open(new Response('pdf'), true), ['candidate resume.pdf'])
})
test('close the tab and show missing-file errors', async () => {
  assert.deepEqual(await open(Response.json({ message: 'Missing file' }, { status: 404 })), ['closed', 'Missing file'])
})

function taskApi(apiRequest) {
  const source = readFileSync(new URL('../src/modules/tasks/api/tasksApi.ts', import.meta.url), 'utf8')
  const exports = {}
  runInNewContext(ts.transpile(source, { module: ts.ModuleKind.CommonJS, target: ts.ScriptTarget.ES2022 }), {
    exports, FormData, Error, require: () => ({ apiRequest }),
  })
  return exports
}

test('a selected PDF requires upload confirmation and never retries without the file', async () => {
  let calls = 0
  const api = taskApi(async (path, { body }) => {
    calls++
    assert.equal(path, '/tasks/create')
    assert.equal(body.get('attachment_expected'), '1')
    assert.equal(body.get('files[]').type, 'application/pdf')
    return { task_id: 4158 }
  })
  await assert.rejects(api.createTask({ attachment: new Blob(['pdf'], { type: 'application/pdf' }) }), /TAS-4158/)
  assert.equal(calls, 1)
})

test('reattach to the selected task without updating its details', async () => {
  const api = taskApi(async (path, { body }) => {
    assert.equal(path, '/tasks/upload')
    assert.deepEqual([...body.keys()], ['task_id', 'files[]'])
    assert.equal(body.get('task_id'), '4158')
    return { task_id: 4158, file_url: 'resume.pdf' }
  })
  assert.equal(await api.uploadTaskAttachment(4158, new Blob(['pdf'])), 'resume.pdf')
})
