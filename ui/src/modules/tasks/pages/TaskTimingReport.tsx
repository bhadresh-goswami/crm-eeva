import { compareClock } from './legacyClock'
import { useEffect, useState } from 'react'
import { apiRequest } from '../../../api/client'
import { useAuth } from '../../../context/AuthContext'
import ExpertDailyReportPage from './ExpertDailyReportPage'
import { getManagerReportTaskDetails } from '../api/tasksApi'
import { FeedbackDetailsContent } from '../components/FeedbackDetailModal'
import TimingEditor from './TimingEditor'
import './taskTimingReport.css'

type Entry = { reason?:string; event: string; at: string; actor?: string; expert?: string; schedule?: string }
type Row = {
  id: number; status: string; title: string; task_type: string; candidate: string; company: string
  due_date: string; expert: string; coordinator: string; assigned_at: string; quality: string
  scheduled_start: string; scheduled_end: string; actual_start: string; actual_end: string
  planned_seconds: number | null; actual_seconds: number | null; stored_minutes: number | null
  extra_seconds: number | null; late_start: number | null; late_end: number | null
  estimated_schedule?:boolean; estimated_seconds?:number; zone_unknown?:boolean; start_missing?:boolean; end_missing?:boolean; clock_mismatch?:boolean; unverified_seconds?: number; completed_by: string; completion_source: string; score: number | null
  history: Entry[]; as_of: string
}
const compareRows=new Intl.Collator('en',{numeric:true})
const duration = (seconds?: number | null) => seconds == null ? 'Unavailable' :
  [Math.floor(seconds / 3600), Math.floor(seconds / 60) % 60, seconds % 60].map(n => String(n).padStart(2,'0')).join(':')
const minutes = (seconds: number | null) => seconds == null ? 'Unavailable' : (seconds / 60).toFixed(2) + ' min'
const missing = (row: Row) => row.quality === 'Not started' ? 'Not started' : row.zone_unknown ? 'Zone unknown' : 'Not recorded'
const review = (row: Row) => !['Matches','Not started','Running'].includes(row.quality) || row.estimated_schedule || row.assigned_at?.includes('estimated') || row.assigned_at==='Time missing' || !row.scheduled_end
const actualEnd = (row: Row) => row.actual_end || (row.end_missing || row.quality==='Missing end'?'Not recorded':null) || (row.quality === 'Running' ? 'Running' : missing(row))
const fields = ['expert','coordinator','task_type','status'] as const
const exportRows = (rows: Row[]) => {
  const columns: Record<string, keyof Row> = {
    Task:'id', Title:'title', Type:'task_type', Candidate:'candidate', Company:'company', Expert:'expert',
    Coordinator:'coordinator', 'Assigned ET':'assigned_at', Status:'status', 'Scheduled start ET':'scheduled_start','Schedule estimated':'estimated_schedule','Estimated seconds':'estimated_seconds',
    'Scheduled end ET':'scheduled_end', 'Actual start ET':'actual_start','Actual end ET':'actual_end',
    'Planned seconds':'planned_seconds', 'Actual seconds':'actual_seconds', 'Stored minutes':'stored_minutes',
    'Extra seconds':'extra_seconds', 'Start delay seconds':'late_start', 'End delay seconds':'late_end',
    'Completed by':'completed_by', Source:'completion_source', 'Unverified difference seconds':'unverified_seconds', 'Unverified mismatch':'clock_mismatch', Verification:'quality', 'As of ET':'as_of', Score:'score',
  }
  const escape = (value: unknown) => '"' + String(value ?? 'Unavailable').replace(/^([\s]*[=+@-])/, "'$1").replaceAll('"','""') + '"'
  const csv = [Object.keys(columns).join(','), ...rows.map(row => Object.values(columns).map(key => escape(row[key])).join(','))]
  const link = document.createElement('a')
  link.href = URL.createObjectURL(new Blob(['\uFEFF'+csv.join('\r\n')], {type:'text/csv;charset=utf-8'}))
  link.download = 'task-timing-eastern.csv'
  link.click()
  setTimeout(() => URL.revokeObjectURL(link.href), 1000)
}

function Calculation({ row, close, saved }: { row: Row; close: () => void; saved:()=>void }) {
  const {user} = useAuth()
  const [feedback,setFeedback]=useState<Record<string,unknown>|null>(null)
  const [feedbackError,setFeedbackError]=useState(false)
  const [events, setEvents] = useState<Entry[] | null>(null)
  const [failed, setFailed] = useState(false)
  useEffect(() => {
    let active = true
    apiRequest<{data: Row[]}>(`/reports/tasks?view=timing&task=${row.id}`).then(result => {
      if (active) setEvents(result.data[0].history)
    }).catch(() => { if (active) setFailed(true) })
    return () => { active = false }
  }, [row.id])
  const lines = [
    ['Assigned', row.assigned_at], ['Scheduled start',row.scheduled_start],['Scheduled end',row.scheduled_end],
    ['Planned duration',duration(row.planned_seconds)],['Actual start',row.actual_start || (row.start_missing?'Not recorded':missing(row))],
    ['Actual end',actualEnd(row)],['Estimated elapsed',duration(row.estimated_seconds)],['Measured elapsed',duration(row.actual_seconds)],['Calculated minutes',minutes(row.actual_seconds)],
    ['Stored whole minutes',row.stored_minutes],['Extra time worked',duration(row.extra_seconds)],
    ['Started late',duration(row.late_start)],['Past scheduled end',duration(row.late_end)],
    ['Completed by',row.completed_by],['Completion source',row.completion_source],['Verification',row.quality],
  ]
  return <dialog className="timing-detail" ref={el => { if (el && !el.open) el.showModal() }} onClose={close}>
    <button className="btn-close float-end" aria-label="Close" onClick={close} />
    <h4>TAS-{row.id} · Calculation</h4>
    <p>Elapsed time = end − start. Running tasks use the report time of {row.as_of}. The stored value counts full minutes.</p>
    <dl>{lines.map(([label,value]) => <div key={label}><dt>{label}</dt><dd>{value ?? 'Not recorded'}</dd></div>)}</dl>
    {row.unverified_seconds != null && <p className="alert alert-warning">Original clock difference {duration(row.unverified_seconds)}. The source timezone is unconfirmed. This value is excluded from verified totals.</p>}
    {(user?.role==='admin'||user?.role==='manager') && <details className="mb-3" onToggle={e=>{
      if (e.currentTarget.open && !feedback) getManagerReportTaskDetails(row.id).then(setFeedback).catch(()=>setFeedbackError(true))
    }}>
      <summary>Task &amp; feedback details</summary>
      {feedback ? <FeedbackDetailsContent data={feedback}/> : feedbackError ? 'Unable to load details' : 'Loading…'}
    </details>}
    {user?.role==='admin' && <TimingEditor task={row.id} saved={saved}/>}
    <h5>Task history</h5>
    {failed ? 'Unable to load history' : events === null ? 'Loading…' : events.length === 0 ? 'No recorded events' : events.map((event,index) =>
      <p key={index}><strong>{event.event}</strong> {event.expert} {event.actor && 'by '+event.actor}<br/>{event.at}<br/>{event.schedule}{event.reason && <em>{event.reason}</em>}</p>)}
  </dialog>
}

export default function TaskTimingReport({ summary=false }: {summary?: boolean}) {
  const {user} = useAuth()
  if (user?.role === 'expert' || user?.role === 'expertlead') return <ExpertDailyReportPage />
  return <Activity summary={summary} admin={user?.role === 'admin'} />
}

type BasicTask = {
  id: number | string
  title?: string
  assigned_by?: string
  due_date?: string
  task_start_time?: string | null
  task_end_time?: string | null
  assigned_to_name?: string
  candidate_name?: string
  company_name?: string
  status?: string
  duration?: number | string | null
}

function Activity({ summary, admin }: {summary:boolean; admin:boolean}) {
  const [needsMigration,setNeedsMigration]=useState(false)
  const [basic,setBasic]=useState<BasicTask[]|null>(null)
  const [rows,setRows]=useState<Row[]>([])
  const [filters,setFilters]=useState<Record<string,string>>({})
  const [selected,setSelected]=useState<Row|null>(null)
  const [order,setOrder]=useState<{key:keyof Row;asc:boolean}>({key:'id',asc:false})
  const [page,setPage]=useState(0)
  const [message,setMessage]=useState('Loading…')
  const [revision,refresh]=useState(0)
  useEffect(() => {
    let active=true
    let timer: ReturnType<typeof setTimeout>
    const load=()=>apiRequest<{timing_version?:number; data:Row[]|BasicTask[]}>('/reports/tasks?view=timing', {cache:'no-store'}).then(result=>{
      if (!active) return
      if (!Array.isArray(result.data)) throw new Error('Invalid report')
      setMessage('')
      if (result.timing_version===1 || (result.data[0] && 'quality' in result.data[0])) {
        setBasic(null)
        setRows(result.data as Row[])
      } else {
        setNeedsMigration(result.timing_version===0)
        setBasic(result.data as BasicTask[])
        return
      }
      timer=setTimeout(load,60000)
    }).catch(()=>{ if (active) setMessage('Could not refresh task timing. Check the API and migration.') })
    void load()
    return ()=>{ active=false; clearTimeout(timer) }
  },[revision])
  const change=(key:string,value:string)=>{setFilters(prev=>({...prev,[key]:value}));setPage(0)}
  if (basic) {
    const matches=basic.filter(row=>(!filters.status || row.status===filters.status) &&
      [row.id,row.title,row.candidate_name,row.company_name,row.assigned_to_name].join(' ').toLowerCase().includes(filters.search?.toLowerCase() || ''))
    const index=Math.min(page,Math.max(0,Math.ceil(matches.length/20)-1))
    return <section className="timing-report">
      <header><h2>{summary?'Tasks Summary':'Task Reports'}</h2>
        <button className="btn btn-outline-primary" onClick={()=>refresh(revision+1)}>Refresh</button>
      </header>
      <p className="alert alert-info" role="status">
        {needsMigration ? 'The timing API is connected. The database still needs the timing migration.'
          : 'This server returned the basic task report. Check the API deployment and configured API address.'}
        {' '}Eastern timestamps and corrections are unavailable. Clock differences compare recorded times without timezone adjustments and may differ from elapsed time.
      </p>
      {message && <p role="alert">{message}</p>}
      <div className="timing-filters">
        <label>Search<input value={filters.search||''} onChange={e=>change('search',e.target.value)}/></label>
        <label>Status<select value={filters.status||''} onChange={e=>change('status',e.target.value)}>
          <option value="">All</option>
          {[...new Set(basic.map(row=>row.status).filter(Boolean))].map(status=><option key={status}>{status}</option>)}
        </select></label>
      </div>
      <div className="table-responsive"><table className="table table-hover">
        <thead><tr><th>ID</th><th>Task</th><th>Due date</th><th>Candidate</th><th>Client</th><th>Assigned by</th><th>Assigned to</th><th>Status</th><th>Stored minutes</th><th>Clock difference (hh:mm:ss)</th><th>Comparison</th></tr></thead>
        <tbody>{matches.slice(index*20,index*20+20).map(row=>{
          const {seconds,check}=compareClock(row)
          const running = ['active','in progress','running'].includes((row.status||'').toLowerCase().replace('_',' ')) && !row.task_end_time
          return <tr key={row.id}>
            <td>{row.id}</td><td>{row.title||'—'}</td><td>{row.due_date||'—'}</td>
            <td>{row.candidate_name||'—'}</td><td>{row.company_name||'—'}</td>
            <td>{row.assigned_by||'—'}</td><td>{row.assigned_to_name||'—'}</td><td>{row.status}</td>
            <td>{row.duration??'—'}</td><td>{running?'In progress':duration(seconds)}</td>
            <td className={check==='Duration mismatch'?'text-danger fw-bold':''}>{running?'Awaiting completion':check}</td>
          </tr>
        })}</tbody>
      </table></div>
      <footer>{matches.length} tasks
        <button className="btn btn-light" disabled={!index} onClick={()=>setPage(index-1)}>Previous</button>
        <button className="btn btn-light" disabled={(index+1)*20>=matches.length} onClick={()=>setPage(index+1)}>Next</button>
      </footer>
    </section>
  }
  function matchesTiming(row: Row) {
    switch (filters.check) {
      case 'Review': return review(row)
      case 'Overdue': return row.quality==='Running' && Number(row.late_end)>0
      case 'Duration mismatch': return row.clock_mismatch || row.quality==='Duration mismatch'
      case 'Missing end': return row.quality==='Missing end' || (row.status==='Completed' && row.end_missing)
      case 'Timezone unverified': return row.zone_unknown
      default: return !filters.check || row.quality===filters.check
    }
  }
  const filtered=rows.filter(row=>fields.every(key=>!filters[key] || row[key]===filters[key]) &&
    (!filters.from || row.due_date>=filters.from) && (!filters.to || row.due_date<=filters.to) &&
    (!filters.search || [`TAS-${row.id}`,row.title,row.candidate,row.company].join(' ').toLowerCase().includes(filters.search.toLowerCase())) &&
    matchesTiming(row)).sort((a,b)=>{
      const value=(r:Row)=>{
        const v=order.key==='actual_seconds'?r.actual_seconds??r.estimated_seconds:r[order.key]
        if (typeof v==='string' && ['assigned_at','actual_start','scheduled_start'].includes(order.key)) {
          const stamp=Date.parse(v.replace(' (estimated)','').replace(' EST',' GMT-0500').replace(' EDT',' GMT-0400'))
          if (Number.isFinite(stamp)) return String(stamp)
        }
        return String(v??'')
      }
      return compareRows.compare(value(a),value(b))*(order.asc?1:-1)
    })
  const total=filtered.reduce((sum,row)=>sum+(row.actual_seconds??0),0)
  const current=Math.min(page,Math.max(0,Math.ceil(filtered.length/20)-1))
  return <section className="timing-report">
    <header><div><h2>{summary?'Tasks Summary':'Task Reports'}</h2><small>US Eastern time · Durations in hh:mm:ss · {rows[0]?.as_of}</small></div>
      <div><button className="btn btn-outline-secondary" onClick={()=>refresh(revision+1)}>Refresh</button>{' '}
      <button className="btn btn-primary" disabled={!filtered.length} onClick={()=>exportRows(filtered)}>Export CSV</button></div>
    </header>
    <div className="timing-filters">
      <label>Search<input value={filters.search||''} placeholder="ID, task, candidate, client" onChange={e=>change('search',e.target.value)}/></label>
      {['from','to'].map(k=><label key={k}>Due {k}<input type="date" value={filters[k]||''} onChange={e=>change(k,e.target.value)}/></label>)}
      {fields.map(key=><label key={key}>{key.replace('_',' ')}<select value={filters[key]||''} onChange={e=>change(key,e.target.value)}>
        <option value="">All</option>{[...new Set(rows.map(r=>r[key]).filter(Boolean))].sort().map(value=><option key={value}>{value}</option>)}</select></label>)}
      <label>Timing<select value={filters.check||''} onChange={e=>change('check',e.target.value)}><option value="">All</option>
        {['Running','Overdue','Review','Matches','Duration mismatch','End before start','Missing start','Missing end','Timezone unverified','Not started'].map(k=><option key={k}>{k}</option>)}</select></label>
      <button className="btn btn-link" onClick={()=>{setFilters({});setPage(0)}}>Reset</button>
    </div>
    <p>Estimates assume UTC for legacy work and assignment clocks and the configured legacy zone for schedules (India by default). Estimated time is excluded from measured totals.</p>
    <div className="timing-stats"><strong>{filtered.length} tasks</strong><span>{duration(total)} measured · {duration(filtered.reduce((sum,r)=>sum+(r.estimated_seconds??0),0))} estimated · {filtered.filter(r=>r.actual_seconds!=null).length} timed tasks</span>
      <button onClick={()=>change('check','Review')}>{admin?'Timing data quality · ':''}{filtered.filter(review).length} need review</button></div>
    {message && <p role="status">{message}</p>}
    <div className="timing-scroll"><table><thead><tr>{['Task / status','Expert / assigned by','Assigned','Scheduled start → end','Actual start → end','Planned','Elapsed','Extra worked','Verification','Candidate / client','Score'].map((h,i)=>{
        const key= (['id','expert','assigned_at','scheduled_start','actual_start','planned_seconds','actual_seconds','extra_seconds','quality','candidate','score'] as const)[i]
        return <th key={h}><button onClick={()=>{setOrder({key,asc:order.key!==key||!order.asc});setPage(0)}}>{h} {order.key===key?(order.asc?'↑':'↓'):'↕'}</button></th>
      })}</tr></thead>
      <tbody>{filtered.slice(current*20,current*20+20).map(r=><tr key={r.id}>
        <td><button onClick={()=>setSelected(r)}>TAS-{r.id}</button><small>{r.title || r.task_type}</small>{r.status}</td>
        <td>{r.expert || 'Unassigned'}<small>By {r.coordinator || 'unknown'}</small></td>
        <td>{r.assigned_at}</td><td>{r.scheduled_start || 'Not scheduled'}<small>{r.scheduled_end || 'End missing'}{r.estimated_schedule && ' (estimated)'}</small></td>
        <td>{r.actual_start || (r.start_missing || r.quality==='Missing start'?'Not recorded':missing(r))}<small>{actualEnd(r)}</small></td><td>{duration(r.planned_seconds)}</td>
        <td><b>{duration(r.actual_seconds??r.estimated_seconds)}</b><small>{r.estimated_seconds!=null ? "Estimated" : minutes(r.actual_seconds)}</small></td><td>{duration(r.extra_seconds)}</td>
        <td><strong className={review(r)?'text-danger':'text-success'}>{r.quality}</strong>{r.clock_mismatch && <small>Clock difference ≠ stored</small>}<small><button onClick={()=>setSelected(r)}>View calculation</button></small></td>
        <td>{r.candidate || 'Not recorded'}<small>{r.company}</small></td><td>{r.score ?? 'No feedback'}</td>
      </tr>)}</tbody></table></div>
    {!message && !filtered.length && <p>No matching tasks.</p>}
    <footer><button disabled={!current} onClick={()=>setPage(current-1)}>Previous</button> Page {current+1} of {Math.max(1,Math.ceil(filtered.length/20))} <button disabled={(current+1)*20>=filtered.length} onClick={()=>setPage(current+1)}>Next</button></footer>
    {selected&&<Calculation row={selected} close={()=>setSelected(null)} saved={()=>{setSelected(null);refresh(n=>n+1)}}/>}
  </section>
}
