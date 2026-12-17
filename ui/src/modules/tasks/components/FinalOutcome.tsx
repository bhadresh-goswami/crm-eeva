import { useEffect, useRef, useState } from 'react'
import { apiRequest } from '../../../api/client'
import { useAuth } from '../../../context/AuthContext'

type Review = { id:number; outcome:string; reason:string; final_comment:string; author:string; actor_role:string; at:string }
type Reviews = { history:Review[]; reasons:string[] }

export default function FinalOutcome({taskId,onSaved}:{taskId:number;onSaved?:()=>void}) {
  const {user}=useAuth()
  const [open,setOpen]=useState(false)
  const [saved,setSaved]=useState('')
  if (!['manager','coordinator'].includes(user?.role??'')) return null
  return <>
    <button type="button" className="btn btn-sm btn-outline-primary" onClick={()=>setOpen(true)}>
      {saved || 'Final status'}
    </button>
    {open && <ReviewDialog taskId={taskId} close={()=>setOpen(false)} save={value=>{
      setSaved(value==='failed'?'Failed ✓':'Success ✓')
      setOpen(false)
      onSaved?.()
    }}/>}
  </>
}

function ReviewDialog({taskId,close,save}:{taskId:number;close:()=>void;save:(value:string)=>void}) {
  const dialog=useRef<HTMLDialogElement>(null)
  const [data,setData]=useState<Reviews>()
  const [outcome,setOutcome]=useState('')
  const [reason,setReason]=useState('')
  const [comment,setComment]=useState('')
  const [error,setError]=useState('')
  const [busy,setBusy]=useState(false)
  useEffect(()=>{
    const el=dialog.current!
    el.showModal()
    const controller=new AbortController()
    apiRequest<Reviews>('/tasks/final-outcome?task_id='+taskId,{signal:controller.signal,cache:'no-store',suppressErrorToast:true})
      .then(result=>{
        setData(result)
        setOutcome(result.history[0]?.outcome??'')
        setReason(result.history[0]?.reason??'')
      }).catch(e=>{if(!controller.signal.aborted) setError(e.message)})
    return ()=>{controller.abort();el.close()}
  },[taskId])
  const submit=async()=>{
    if (!data || busy || !comment.trim()) return
    setBusy(true)
    setError('')
    try {
      await apiRequest('/tasks/final-outcome',{method:'POST',suppressErrorToast:true,body:JSON.stringify({
        task_id:taskId,previous_id:data.history[0]?.id??0,outcome,reason,comment:comment.trim()
      })})
      save(outcome)
    } catch(e) {
      setError(e instanceof Error?e.message:'Could not save the final status.')
      setBusy(false)
    }
  }
  return <dialog aria-label="Final status" ref={dialog} className="border-0 rounded-3 shadow p-4 text-start"
    style={{width:520,maxWidth:'95vw',maxHeight:'85vh',whiteSpace:'normal',margin:'auto'}}
    onCancel={e=>{e.preventDefault();if(!busy) close()}}>
    <div className="d-flex justify-content-between"><h5>Final status · TAS-{taskId}</h5>
      <button type="button" className="btn-close" aria-label="Close" disabled={busy} onClick={close}/></div>
    <p className="text-muted">Each update keeps the previous comments and leaves completed work intact.</p>
    {error && <p role="alert" className="alert alert-danger">{error}</p>}
    {!data && !error && <p>Loading reviews…</p>}
    {data && <form onSubmit={e=>{e.preventDefault();void submit()}}>
      <label className="w-100 mb-3">Outcome
        <select className="form-select" required value={outcome} onChange={e=>setOutcome(e.target.value)}>
          <option value="">Choose outcome</option><option value="success">Success</option><option value="failed">Failed</option>
        </select></label>
      {outcome==='failed' && <label className="w-100 mb-3">Failure reason
        <select className="form-select" required value={reason} onChange={e=>setReason(e.target.value)}>
          <option value="">Choose reason</option>{data.reasons.map(r=><option key={r}>{r}</option>)}
        </select></label>}
      <label className="w-100">Final comment
        <textarea className="form-control" rows={4} required maxLength={2000} value={comment}
          placeholder="Describe the decision, feedback received and any follow-up needed." onChange={e=>setComment(e.target.value)}/></label>
      <button className="btn btn-primary my-3" disabled={busy||!comment.trim()||!outcome||(outcome==='failed'&&!reason)}>{busy?'Saving…':'Save final status'}</button>
      {data.history.map(r=><article className="border-top py-2" key={r.id}>
        <strong>{r.author} · {r.actor_role}</strong> · {r.at}
        <div>{r.outcome} {r.reason}</div><div style={{whiteSpace:'pre-wrap',overflowWrap:'anywhere'}}>{r.final_comment}</div>
      </article>)}
    </form>}
  </dialog>
}
