import { apiRequest } from '../../../api/client'

export type FeedbackValue = string | number | string[] | null

export type FeedbackPayload = {
  task_id: number
  custom_fields?: Record<string, FeedbackValue>
  [key: string]: FeedbackValue | Record<string, FeedbackValue> | undefined
}

export type FeedbackRecord = Record<string, unknown>

export type FeedbackFieldDefinition = {
  label: string
  type: 'text' | 'textarea' | 'rating' | 'select' | 'multiselect'
  required?: boolean
  min?: number
  max?: number
  storage?: 'column' | 'custom'
  options?: string[]
  section: string
}

export type FeedbackFieldConfiguration = Record<string, FeedbackFieldDefinition>
export const FEEDBACK_SUBMITTED_EVENT = 'feedback:submitted'

export const loadFeedbackTemplate = async (taskId: number) => {
  const response = await apiRequest<{data: FeedbackRecord}>(`/feedback/${taskId}/configuration`)
  return response.data
}

export const getFeedbackConfiguration = (apiFields: unknown): FeedbackFieldConfiguration => {
  if (!apiFields || typeof apiFields !== 'object' || Array.isArray(apiFields)) return {}
  return Object.fromEntries(Object.entries(apiFields as FeedbackFieldConfiguration).map(([name, field]) =>
    [name, { ...field, section: field.section || (field.type === 'rating' ? 'Assessment' : 'Additional Feedback') }]
  ))
}

export const createFeedback = async (payload: FeedbackPayload) => {
  return apiRequest('/feedback', {
    method: 'POST',
    body: JSON.stringify(payload),
  })
}

export const getFeedbackByTaskId = async (taskId: number) => {
  const response = await apiRequest<{ data?: FeedbackRecord }>(`/feedback/${taskId}`)
  return (response?.data ?? null) as FeedbackRecord | null
}

export const getAllFeedback = async () => {
  const response = await apiRequest<{ data?: FeedbackRecord[] }>('/feedback')
  return Array.isArray(response?.data) ? response.data : []
}
