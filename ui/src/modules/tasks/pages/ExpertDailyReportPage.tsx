import { taskTypeLabel } from '../../../utils/taskTypeLabels'
import { useEffect, useMemo, useState, type CSSProperties, type ReactNode } from 'react'
import { createPortal } from 'react-dom'
import { sendDailyReportNow } from '../api/expertTasksApi'
import { BsBriefcase, BsCalendar3, BsCheckCircle, BsClock, BsCupHot, BsEye, BsPeople, BsSend, BsX, BsXCircle } from 'react-icons/bs'
import { apiRequest } from '../../../api/client'
import { useAuth } from '../../../context/AuthContext'
import ExpertWorkspaceHeader from '../../../shared/components/ExpertWorkspaceHeader'
import PageContainer from '../../../shared/components/PageContainer'
import TaskDetailsModal from '../../../shared/components/TaskDetailsModal'
import { useAlert } from '../../../shared/alerts/useAlert'
import './expertDailyReport.css'

type Feedback={text:string;task_type:string;candidate_name:string}
type PendingFeedback={task_id:number;task_date:string;task_type:string;candidate_name:string;completed_at:string}
type Task={id:number;title:string;description:string;task_date:string;candidate_name:string;task_type:string;status_name:string;start_time:string;end_time:string;task_start_time:string;task_end_time:string;planned_minutes:number;actual_minutes:number}
type Report={report_date:string;expert:{name:string;email:string};summary:{assigned:number;completed:number;pending:number;cancelled:number;scheduled_minutes:number;actual_minutes:number;pending_feedback:number};task_types:Record<string,number>;tasks:Task[];break_minutes:number;success_ratio:{eligible:number;successful:number;other:number;percentage:number|null};pending_feedback:PendingFeedback[];pending_feedback_counts:Record<string,number>;positive_feedback:Feedback[];negative_feedback:Feedback[];delivery:{status:string;sent_at:string}|null;delivery_available?:boolean}
const today=()=>new Intl.DateTimeFormat('sv-SE',{timeZone:'Asia/Kolkata',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date())
const minutes=(n:number,compact=false)=>n<=0?'0 min':`${n>=60?`${Math.floor(n/60)}h `:''}${n%60?`${n%60}${compact?'m':' min'}`:''}`.trim()
const dateLabel=(d:string)=>new Intl.DateTimeFormat('en-GB',{day:'numeric',month:'long',year:'numeric'}).format(new Date(`${d}T12:00:00`))
const time=(v:string)=>v?new Date(v.includes('T')||v.includes(' ')?v:`1970-01-01T${v}`).toLocaleTimeString('en-IN',{hour:'2-digit',minute:'2-digit',hour12:true}):'—'
const statusClass=(s:string)=>`daily-status status-${s.toLowerCase().replaceAll(' ','-')}`
const pages=(current:number,total:number)=>Array.from({length:Math.min(3,total)},(_,i)=>Math.min(Math.max(1,current-1)+i,total)).filter((v,i,a)=>a.indexOf(v)===i)

export default function ExpertDailyReportPage(){
 const {user}=useAuth(); const alert=useAlert(); const [report,setReport]=useState<Report|null>(null); const [loading,setLoading]=useState(true); const [drawer,setDrawer]=useState(false); const [sending,setSending]=useState(false); const [page,setPage]=useState(1); const [size,setSize]=useState(10); const [detail,setDetail]=useState<Task|null>(null); const [loadError,setLoadError]=useState(''); const reportDate=today()
 const load=async()=>{
   setLoading(true)
   setLoadError('')
   try {
     const response=await apiRequest<{data:Report}>(`/expert/daily-report?report_date=${reportDate}`, { suppressErrorToast: true })
     setReport(response.data)
   } catch (error) {
     setLoadError(error instanceof Error ? error.message : 'Unable to load report.')
   } finally {
     setLoading(false)
   }
 }
 useEffect(()=>{void load()},[reportDate]) // eslint-disable-line react-hooks/exhaustive-deps
 const total=report?.tasks.length||0,totalPages=Math.max(1,Math.ceil(total/size)),visible=useMemo(()=>report?.tasks.slice((page-1)*size,page*size)||[],[report,page,size]); const s=report?.summary; const rate=s?.assigned?Math.round(s.completed/s.assigned*100):0; const diff=(s?.actual_minutes||0)-(s?.scheduled_minutes||0)
 const send=async()=>{
   if (!report || sending) return
   setSending(true)
   try {
     const response = await sendDailyReportNow(report.report_date)
     if (response.email_status === 'sent') {
       alert.showToast({type:'success',message:'Daily report sent.'})
       setDrawer(false)
       await load()
     } else if (response.email_error === 'already_sent_or_sending') {
       alert.showToast({type:'info',message:'The report has already been sent or is being sent.'})
       setDrawer(false)
       await load()
     } else {
       const message = response.email_error === 'missing_or_invalid_expert_email'
         ? 'Add a valid email address to your profile before sending.'
         : response.email_error === 'not_active_technical_expert'
           ? 'Daily report delivery is available to active experts.'
           : response.email_error || 'Email delivery failed.'
       alert.showToast({type:'error',message})
     }
   } catch (error) {
     alert.showToast({type:'error',message:error instanceof Error?error.message:'Email delivery failed.'})
   } finally {
     setSending(false)
   }
 }
 if(loading&&!report)return <PageContainer><ExpertWorkspaceHeader title="Reports"/><div className="daily-loading">Loading today’s report…</div></PageContainer>
 if(!report||!s)return <PageContainer><ExpertWorkspaceHeader title="Reports"/><div className="daily-loading"><p role="alert">{loadError || 'Today’s report is unavailable.'}</p><button type="button" onClick={()=>void load()}>Retry</button></div></PageContainer>
 const cards=[['assigned','ASSIGNED',s.assigned,'Tasks assigned today',<BsPeople/>],['completed','COMPLETED',s.completed,`${rate}% completion rate`,<BsCheckCircle/>],['pending','PENDING',s.pending,'Requires attention',<BsClock/>],['cancelled','CANCELLED / RESCHEDULED',s.cancelled,'Not completed',<BsXCircle/>],['scheduled','SCHEDULED DURATION',minutes(s.scheduled_minutes,true),'Planned workload',<BsCalendar3/>],['actual','ACTUAL WORK TIME',minutes(s.actual_minutes,true),'Tracked task duration',<BsBriefcase/>]] as const
 return <PageContainer><ExpertWorkspaceHeader title="Reports"/><main className="daily-report">
  <header className="daily-heading"><div><h1>TODAY’S WORK REPORT</h1><p>Daily summary of your assigned tasks, work activity and outcomes.</p></div><div className="daily-heading-actions"><span>Report Date: <b>{dateLabel(report.report_date)}</b></span><span className={report.delivery?.status==='sent'?'sent':'not-sent'}>{report.delivery?.status==='sent'?'✓ Report Sent':'● Not Sent'}{report.delivery?.sent_at&&<small>{time(report.delivery.sent_at)}</small>}</span>{user?.role === 'expert' && (report.delivery_available === false
    ? <small>Report delivery requires administrator setup.</small>
    : report.delivery?.status !== 'sent' && <button type="button" onClick={()=>setDrawer(true)}><BsSend/>{report.delivery?.status === 'sending' ? 'Check or retry delivery' : 'Send Today’s Report'}</button>)}</div></header>
  <section className="daily-kpis">{cards.map(([tone,label,value,desc,icon])=><article key={label} className={`daily-kpi ${tone}`}><i>{icon}</i><div><label>{label}</label><strong>{value}</strong><small>{desc}</small></div></article>)}</section>
  <section className="daily-panel"><h2>TASK TYPE BREAKDOWN</h2><div className="type-grid">{Object.entries(report.task_types).length?Object.entries(report.task_types).map(([name,count])=><article key={name}><i><BsBriefcase/></i><span title={name}>{taskTypeLabel(name)}</span><strong>{count}</strong></article>):<p className="empty">No task types were recorded today.</p>}</div></section>
  <section className="daily-panel activity"><h2>TODAY’S TASK ACTIVITY</h2><div className="daily-table-wrap"><table><thead><tr><th>Action</th><th>Task ID</th><th>Task Type</th><th>Candidate</th><th>Scheduled Time</th><th>Actual Start</th><th>Actual End</th><th>Planned Duration</th><th>Actual Duration</th><th>Status</th></tr></thead><tbody>{visible.length?visible.map(t=><tr key={t.id}><td><button className="eye" title="View Task Details" onClick={()=>setDetail(t)}><BsEye/></button></td><td>TAS-{t.id}</td><td title={taskTypeLabel(t.task_type)}>{taskTypeLabel(t.task_type)}</td><td title={t.candidate_name}>{t.candidate_name||'—'}</td><td>{time(t.start_time)}</td><td>{time(t.task_start_time)}</td><td>{time(t.task_end_time)}</td><td>{minutes(t.planned_minutes,true)}</td><td>{t.actual_minutes?minutes(t.actual_minutes,true):'—'}</td><td><span className={statusClass(t.status_name)}>{t.status_name}</span></td></tr>):<tr><td colSpan={10} className="empty">No tasks were recorded today.</td></tr>}</tbody></table></div><footer><span>Showing {total?(page-1)*size+1:0} to {Math.min(page*size,total)} of {total} tasks</span><label>Rows per page <select value={size} onChange={e=>{setSize(+e.target.value);setPage(1)}}>{[10,50,100,200,500].map(n=><option key={n}>{n}</option>)}</select></label><nav><button disabled={page===1} onClick={()=>setPage(p=>p-1)}>‹</button>{pages(page,totalPages).map(n=><button key={n} className={page===n?'active':''} onClick={()=>setPage(n)}>{n}</button>)}<button disabled={page===totalPages} onClick={()=>setPage(p=>p+1)}>›</button></nav></footer></section>
  <section className="analysis-grid"><article><h2>DAILY PERFORMANCE SUMMARY</h2><dl><div><dt>Completion Rate</dt><dd className="green">{rate}%</dd></div><div><dt>Tasks Completed</dt><dd>{s.completed} / {s.assigned}</dd></div><div><dt>Scheduled Duration</dt><dd>{minutes(s.scheduled_minutes,true)}</dd></div><div><dt>Actual Work Duration</dt><dd>{minutes(s.actual_minutes,true)}</dd></div><div><dt>Duration Difference</dt><dd className={diff>0?'green':''}>{diff>0?'+':''}{diff} min</dd></div><div><dt>Pending Tasks</dt><dd>{s.pending}</dd></div><div><dt>Pending Task Feedback (through today)</dt><dd className={s.pending_feedback?'amber':'green'}>{s.pending_feedback}</dd></div></dl></article><article><h2>SUCCESS RATIO (TODAY)</h2>{report.success_ratio.percentage===null?<div className="empty ratio-empty"><b>N/A</b><span>No interview outcomes recorded today.</span></div>:<div className="ratio"><div className="donut" style={{'--ratio':`${report.success_ratio.percentage}%`} as CSSProperties}><b>{report.success_ratio.percentage}%</b><span>Success</span></div><div><p><i className="success-dot"/>Success <b>{report.success_ratio.successful} ({report.success_ratio.percentage}%)</b></p><p><i/>Other Outcomes <b>{report.success_ratio.other} ({100-report.success_ratio.percentage}%)</b></p></div></div>}</article><PendingFeedbackCard items={report.pending_feedback} counts={report.pending_feedback_counts}/><FeedbackCard title="NEGATIVE FEEDBACK (TODAY)" items={report.negative_feedback} positive={false}/><FeedbackCard title="TOP POSITIVE FEEDBACK (TODAY)" items={report.positive_feedback} positive/></section>
  <div className="break-total"><BsCupHot/><b>Total Break Time Today:</b> {minutes(report.break_minutes)}</div>
 </main><TaskDetailsModal isOpen={!!detail} role="expert" task={detail?{taskId:detail.id,title:detail.title,status:detail.status_name,candidateName:detail.candidate_name,supportType:detail.task_type,dueDate:detail.task_date,startTime:detail.start_time,endTime:detail.end_time,description:detail.description}:null} onClose={()=>setDetail(null)}/>{drawer&&<EmailDrawer report={report} rate={rate} diff={diff} sending={sending} onClose={()=>setDrawer(false)} onSend={send} expertEmail={report.expert.email||user?.email||''}/>}</PageContainer>
}
function FeedbackCard({title,items,positive}:{title:string;items:Feedback[];positive:boolean}){return <article className="feedback-card"><h2>{title}</h2>{items.length?<div className="feedback-list">{items.map((f,i)=><div key={i} className={positive?'positive':'negative'}><b>{positive?'★':'⚠'} {f.text}</b><small>{taskTypeLabel(f.task_type)} · {f.candidate_name||'No candidate'}</small></div>)}</div>:<div className={`empty feedback-empty ${positive?'':'okay'}`}>{positive?'No positive feedback recorded today.':'✓ No negative feedback recorded today.'}</div>}</article>}
function PendingFeedbackCard({items,counts}:{items:PendingFeedback[];counts:Record<string,number>}){return <article className="feedback-card pending-feedback-card"><h2>PENDING TASK FEEDBACK — THROUGH TODAY <span>{items.length}</span></h2>{items.length?<><div className="pending-feedback-counts">{Object.entries(counts).map(([type,count])=><span key={type}>{taskTypeLabel(type)} <b>{count}</b></span>)}</div><div className="feedback-list pending-feedback-list">{items.map(item=><div key={item.task_id} className="pending-feedback"><b>Task TAS-{item.task_id}</b><small>{taskTypeLabel(item.task_type)} · {item.candidate_name||'No candidate'}</small><small>Task date: {dateLabel(item.task_date)}</small></div>)}</div><a href="/tasks/expert-reports">Complete pending feedback →</a></>:<div className="empty feedback-empty okay">✓ No task feedback pending through today.</div>}</article>}
function EmailDrawer({report,rate,diff,sending,onClose,onSend,expertEmail}:{report:Report;rate:number;diff:number;sending:boolean;onClose:()=>void;onSend:()=>void;expertEmail:string}){
 const s=report.summary
 useEffect(()=>{
  const previousOverflow=document.body.style.overflow
  const previousPaddingRight=document.body.style.paddingRight
  const scrollbarWidth=window.innerWidth-document.documentElement.clientWidth
  document.body.style.overflow='hidden'
  if(scrollbarWidth>0)document.body.style.paddingRight=`${scrollbarWidth}px`
  const handleKeyDown=(event:KeyboardEvent)=>{if(event.key==='Escape')onClose()}
  document.addEventListener('keydown',handleKeyDown)
  return()=>{document.body.style.overflow=previousOverflow;document.body.style.paddingRight=previousPaddingRight;document.removeEventListener('keydown',handleKeyDown)}
 },[onClose])
 return createPortal(<div className="drawer-backdrop" role="presentation" onMouseDown={e=>{if(e.target===e.currentTarget)onClose()}}><aside className="email-drawer" role="dialog" aria-modal="true" aria-labelledby="preview-email-title">
  <header className="email-drawer__header"><div><h2 id="preview-email-title">Preview Email</h2><p>Please review the report before sending.</p></div><button onClick={onClose} aria-label="Close preview email"><BsX/></button></header>
  <div className="email-drawer__body">
   <section className="recipients"><b>EMAIL TO</b><div><label>To:</label><span>dipesh.sharma@bedgetechinc.com</span>{expertEmail&&<span>{expertEmail}</span>}</div><div><label>CC:</label><span>bhadresh@bedgetechinc.com</span></div></section>
   <div className="email-preview"><div className="email-title"><h3>TECHNICAL EXPERT DAILY WORK REPORT</h3><p>{dateLabel(report.report_date)}</p></div><div className="email-meta"><span><small>Technical Expert</small><b>{report.expert.name}</b></span><span><small>Report Date</small><b>{dateLabel(report.report_date)}</b></span></div><EmailSection title="DAILY SUMMARY"><Summary rows={[["Assigned",s.assigned],["Completed",s.completed],["Pending",s.pending],["Cancelled / Rescheduled",s.cancelled],["Scheduled Duration",minutes(s.scheduled_minutes,true)],["Actual Work Duration",minutes(s.actual_minutes,true)],["Completion Rate",`${rate}%`],["Pending Task Feedback",s.pending_feedback]]}/></EmailSection><EmailSection title="TASK TYPE BREAKDOWN"><Summary rows={Object.entries(report.task_types)}/></EmailSection><EmailSection title="TASK ACTIVITY SUMMARY"><div className="email-table"><table><thead><tr><th>Task ID</th><th>Candidate</th><th>Type</th><th>Time</th><th>Duration</th><th>Status</th></tr></thead><tbody>{report.tasks.length?report.tasks.map(t=><tr key={t.id}><td>TAS-{t.id}</td><td>{t.candidate_name||'—'}</td><td>{taskTypeLabel(t.task_type)}</td><td>{time(t.start_time)}</td><td>{minutes(t.actual_minutes,true)}</td><td>{t.status_name}</td></tr>):<tr><td colSpan={6}>No tasks were recorded today.</td></tr>}</tbody></table></div></EmailSection><EmailSection title="PERFORMANCE SUMMARY"><Summary rows={[["Completion Rate",`${rate}%`],["Tasks Completed",`${s.completed} / ${s.assigned}`],["Scheduled Duration",minutes(s.scheduled_minutes,true)],["Actual Work Duration",minutes(s.actual_minutes,true)],["Duration Difference",`${diff>0?'+':''}${diff}m`],["Total Break Time",minutes(report.break_minutes)],["Pending Task Feedback",s.pending_feedback]]}/></EmailSection><EmailSection title="INTERVIEW SUCCESS"><Summary rows={report.success_ratio.percentage===null?[["Success Ratio","N/A"]]:[["Success Ratio",`${report.success_ratio.percentage}%`],["Successful Outcomes",report.success_ratio.successful],["Other Outcomes",report.success_ratio.other]]}/></EmailSection><EmailSection title="PENDING TASK FEEDBACK — THROUGH REPORT DATE">{report.pending_feedback.length?<><Summary rows={Object.entries(report.pending_feedback_counts)}/><div className="email-feedback-list">{report.pending_feedback.map(item=><p key={item.task_id}><b>TAS-{item.task_id}</b> — {taskTypeLabel(item.task_type)} · {item.candidate_name||'No candidate'} · {dateLabel(item.task_date)}</p>)}</div></>:<p>No task feedback pending through the report date.</p>}</EmailSection><EmailSection title="CLIENT FEEDBACK"><h4>Top Positive Feedback</h4>{report.positive_feedback.length?report.positive_feedback.map((f,i)=><p key={i}>★ {f.text}</p>):<p>No positive feedback recorded today.</p>}<h4>Negative Feedback / Attention Required</h4>{report.negative_feedback.length?report.negative_feedback.map((f,i)=><p key={i}>⚠ {f.text}</p>):<p>No negative feedback recorded today.</p>}</EmailSection></div>
   <div className="confirm"><b>This report will be sent to:</b><ul><li>dipesh.sharma@bedgetechinc.com</li>{expertEmail&&<li>{expertEmail}</li>}<li><b>CC:</b> bhadresh@bedgetechinc.com</li></ul></div>
  </div>
  <footer className="email-drawer__footer"><button onClick={onClose}>Cancel</button><button className="send" disabled={sending} onClick={onSend}><BsSend/>{sending?'Sending…':'Send Report'}</button></footer>
 </aside></div>,document.body)
}
function EmailSection({title,children}:{title:string;children:ReactNode}){return <section className="email-section"><h4>{title}</h4>{children}</section>}
function Summary({rows}:{rows:[string,string|number][]}){return <dl className="email-summary">{rows.map(([k,v])=><div key={k}><dt>{k}</dt><dd>{v}</dd></div>)}</dl>}
