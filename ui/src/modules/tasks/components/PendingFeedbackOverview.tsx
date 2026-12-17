import { useEffect, useState } from 'react'
import { apiRequest } from '../../../api/client'
import type { ManagerReportFilters } from '../api/tasksApi'
import { FEEDBACK_SUBMITTED_EVENT } from '../api/feedbackApi'

export type PendingFeedbackSummaryItem = { expertName: string; count: number }

export const FEEDBACK_PENDING_ENDPOINT = '/manager/reports/feedback-pending'

export const getPendingSummaryTone = (count: number) => {
  if (count > 10) return 'danger'
  if (count >= 5) return 'warning'
  return 'success'
}

export const usePendingFeedbackSummary = (filters: ManagerReportFilters = {}) => {
  const [summary,setSummary] = useState<PendingFeedbackSummaryItem[]>([])
  const [loading,setLoading] = useState(true)
  const [failed,setFailed] = useState(false)
  const [revision,refresh] = useState(0)
  const params = new URLSearchParams({summary:'expert'})
  for (const [key,value] of Object.entries(filters)) {
    if (value && !['page','limit','sort','direction'].includes(key)) params.set(key,String(value))
  }
  const url = FEEDBACK_PENDING_ENDPOINT + '?' + params.toString()

  useEffect(() => {
    const controller = new AbortController()
    const {signal} = controller
    const reload = () => refresh(value=>value+1)
    window.addEventListener(FEEDBACK_SUBMITTED_EVENT,reload)
    setLoading(true)
    setFailed(false)
    queueMicrotask(async () => {
      if (signal.aborted) return
      try {
        const result = await apiRequest<{summary:PendingFeedbackSummaryItem[]}>(url,
          {signal,suppressErrorToast:true,cache:'no-store'})
        if (!Array.isArray(result?.summary) || result.summary.some(row=>
          typeof row?.expertName !== 'string' || !Number.isSafeInteger(row.count) || row.count<0)) {
          throw new Error('Invalid feedback summary')
        }
        if (!signal.aborted) setSummary(result.summary)
      } catch {
        if (!signal.aborted) setFailed(true)
      } finally {
        if (!signal.aborted) setLoading(false)
      }
    })
    return () => {
      controller.abort()
      window.removeEventListener(FEEDBACK_SUBMITTED_EVENT,reload)
    }
  }, [url,revision])

  const totalPending = summary.reduce((total,item)=>total+item.count,0)
  return {loading,failed,summary,totalPending,retry:()=>refresh(value=>value+1)}
}

type PendingFeedbackOverviewProps = {
  filters?: ManagerReportFilters
  title?: string
  subtitle?: string
  emptyTitle?: string
  emptyMessage?: string
  dashboardVariant?: boolean
  onExpertClick?: (expertName: string) => void
}

const PendingFeedbackOverview = ({
  filters = {},
  title = 'Expert-wise Pending Feedback Summary',
  subtitle = 'Counts are grouped from the same filtered pending feedback report records.',
  emptyTitle,
  emptyMessage = 'No pending feedback found.',
  dashboardVariant = false,
  onExpertClick,
}: PendingFeedbackOverviewProps) => {
  const { loading, summary, totalPending, failed, retry } = usePendingFeedbackSummary(filters)
  const handleExpertClick = (expertName: string) => {
    if (onExpertClick) {
      onExpertClick(expertName)
      return
    }
  }

  return (
    <div className={`pending-feedback-summary card${dashboardVariant ? ' pending-feedback-summary--dashboard' : ''}`}>
      <div className="d-flex flex-column flex-md-row justify-content-between gap-2 mb-3">
        <div>
          <h3 className="card-title mb-1">{title}</h3>
          <p className="text-muted mb-0">{subtitle}</p>
        </div>
        {!loading && !failed && <span className="badge bg-primary-subtle text-primary align-self-start">{totalPending} Total Pending</span>}
      </div>
      {failed ? <div role="alert">Pending feedback is unavailable. <button className="btn btn-link" onClick={retry}>Retry</button></div>
        : loading ? <div className="dashboard-cards pending-feedback-summary__grid">{[0, 1, 2, 3].map((item) => <div key={item} className="metric-card skeleton-card" />)}</div> : summary.length === 0 ? <div className="text-center text-muted py-3">{emptyTitle ? <div className="pending-feedback-summary__empty-title">{emptyTitle}</div> : null}<div>{emptyMessage}</div></div> : <div className="dashboard-cards pending-feedback-summary__grid">
        {summary.map((item, index) => {
          const tone = getPendingSummaryTone(item.count)
          const cardContent = (
            <>
              {dashboardVariant ? <span className="pending-feedback-summary__rank">#{index + 1}</span> : null}
              <div className="dashboard-card__label">Technical Expert</div>
              <div className="pending-feedback-summary__expert" title={item.expertName}>{item.expertName}</div>
              <div className="d-flex align-items-end justify-content-between gap-2 mt-3">
                <div className="dashboard-card__value mb-0">{item.count}</div>
                <span className={`badge bg-${tone}-subtle text-${tone}${tone === 'warning' ? '-emphasis' : ''}`}>Pending Feedbacks</span>
              </div>
            </>
          )

          return onExpertClick || dashboardVariant ? (
            <button key={item.expertName} type="button" className={`metric-card pending-feedback-summary__card pending-feedback-summary__card--${tone} pending-feedback-summary__card--clickable`} onClick={() => handleExpertClick(item.expertName)}>
              {cardContent}
            </button>
          ) : (
            <div key={item.expertName} className={`metric-card pending-feedback-summary__card pending-feedback-summary__card--${tone}`}>
              {cardContent}
            </div>
          )
        })}
      </div>}
    </div>
  )
}

export default PendingFeedbackOverview
