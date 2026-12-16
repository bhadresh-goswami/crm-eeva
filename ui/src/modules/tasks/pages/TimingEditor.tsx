import { useState } from 'react'
import { apiRequest } from '../../../api/client'

const fields = {
  task_start_time: 'Actual start', task_end_time: 'Actual end',
  scheduled_start_utc: 'Scheduled start', scheduled_end_utc: 'Scheduled end',
  assigned_utc: 'Assigned at',
}
type Field = keyof typeof fields
type Snapshot = { version: string; record: Record<Field,string|null> & {
  assigned_at:string|null; assignment_id:number|null; clock_verified:number; status:string
} }
type Preview = {token:string; assigned:string|null; timing:{
  scheduled_start:string|null; scheduled_end:string|null; actual_start:string|null; actual_end:string|null
  actual_seconds:number|null; stored_minutes:number|null
}}
const groups = [
  {name:'Actual work', keys:['task_start_time','task_end_time']},
  {name:'Schedule',keys:['scheduled_start_utc','scheduled_end_utc']},
  {name:'Assignment',keys:['assigned_utc']},
] as const

const eastern = new Intl.DateTimeFormat('sv-SE',{ timeZone:'America/New_York',year:'numeric',month:'2-digit',day:'2-digit',hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23' })
function localTime(value:string|null, source:string) {
  if (!value || !source) return ''
  const input=value.replace(' ','T')
  return source==='ET' ? input : eastern.format(new Date(input+source)).replace(' ','T')
}

export default function TimingEditor({task,saved}:{task:number;saved:()=>void}) {
  const [snapshot,setSnapshot]=useState<Snapshot>()
  const [changes,setChanges]=useState<Partial<Record<Field,string>>>({})
  const [reason,setReason]=useState('')
  const [preview,setPreview]=useState<Preview>()
  const [busy,setBusy]=useState(false)
  const [error,setError]=useState('')
  async function send(action:'read'|'preview'|'save') {
    setBusy(true)
    setError('')
    try {
      const result=await apiRequest<Snapshot|Preview>('/reports/timing/correction',{
        method:'POST',body:JSON.stringify({action,task,changes,reason,version:snapshot?.version,token:preview?.token}),
      })
      if(action==='read') setSnapshot(result as Snapshot)
      else if(action==='preview') setPreview(result as Preview)
      else saved()
    } catch(e) {setError(e instanceof Error?e.message:'Could not correct timing.')}
    finally {setBusy(false)}
  }
  function change(values:typeof changes) {
    setPreview(undefined)
    setChanges(values)
  }
  const row=snapshot?.record
  function populate(keys:readonly Field[],source:string) {
    if(!row)return
    const next={...changes}
    for(const key of keys) {
      const raw=key==='assigned_utc'?row.assigned_utc||row.assigned_at:row[key]
      next[key]=localTime(raw,source)
    }
    change(next)
  }
  return <fieldset disabled={busy} className="border rounded p-3 mb-3">
    {!row ? <button type="button" className="btn btn-outline-primary" onClick={()=>void send('read')}>Correct timing</button> : <>
      <h5>Correct TAS-{task}</h5>
      <p>Enter Eastern dates and times. Select a source zone only when you can confirm it. Unchecked groups stay unchanged.</p>
      {groups.map(({name,keys})=>{
        const first=keys[0]
        const assigned=first==='assigned_utc'
        const actual=first==='task_start_time'
        if (assigned && !row.assignment_id) return null
        if (actual && /^(pending|assigned|active|in[ _]progress)$/i.test(row.status)) return null
        const known=assigned?Boolean(row.assigned_utc):!actual||Boolean(Number(row.clock_verified))
        const enabled=first in changes
        return <section className="mb-3" key={name}>
          <label><input type="checkbox" checked={enabled} onChange={e=>{
            if(e.target.checked) populate(keys,known?'Z':'')
            else {const next={...changes}; for(const key of keys)delete next[key];change(next)}
          }}/> {name}</label>
          {enabled && <>
            {keys.map(key=><div key={key} className="my-2">
              {!known && <>
                <small>Original {fields[key].toLowerCase()} · {(assigned?row.assigned_at:row[key])||'Missing'} · timezone unverified</small>
                <select aria-label={fields[key]+' source'} className="form-select" onChange={e=>populate([key],e.target.value)}>
                  <option value="">Enter manually in Eastern time</option>
                  <option value="Z">Convert confirmed UTC</option>
                  <option value="+05:30">Convert confirmed India time</option>
                  <option value="ET">Already Eastern</option>
                </select>
              </>}
              <label className="d-block my-1">{fields[key]} (ET)
              <input type="datetime-local" step="1" className="form-control" value={changes[key]||''} onChange={e=>change({...changes,[key]:e.target.value})}/>
              </label>
            </div>)}
          </>}
        </section>
      })}
      <label className="d-block mb-2">Reason and evidence
        <textarea className="form-control" maxLength={500} value={reason} onChange={e=>{setPreview(undefined);setReason(e.target.value)}}/>
      </label>
      <button className="btn btn-outline-primary" disabled={!reason.trim()||!Object.keys(changes).length||Object.values(changes).some(v=>!v)} onClick={()=>void send('preview')}>Preview correction</button>
      {preview && <div className="alert alert-info mt-2">
        <strong>Proposed changes</strong>
        {'assigned_utc' in changes && <p>Assigned {preview.assigned}</p>}
        {'scheduled_start_utc' in changes && <p>Schedule {preview.timing.scheduled_start} → {preview.timing.scheduled_end}</p>}
        {'task_start_time' in changes && <p>Work {preview.timing.actual_start} → {preview.timing.actual_end}<br/>{preview.timing.actual_seconds} seconds · {preview.timing.stored_minutes} whole minutes</p>}
        <button className="btn btn-primary" onClick={()=>void send('save')}>Save correction</button>
      </div>}
    </>}
    {error && <p className="text-danger" role="alert">{error}</p>}
  </fieldset>
}
