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

const additionalFields: FeedbackFieldConfiguration = {
  area_of_improvements: { label: 'Area of Improvements', type: 'text', section: 'Additional Feedback' },
  strengths: { label: 'Strengths', type: 'text', section: 'Strengths' },
  recommendations: { label: 'Recommendations', type: 'text', section: 'Recommendations' },
  next_action: { label: 'Next Action', type: 'text', section: 'Next Action' },
  additional_feedback: { label: 'Additional Feedback', type: 'text', section: 'Additional Feedback' },
  recording_url: { label: 'Recording URL', type: 'text', section: 'Additional Feedback' },
}

const rating = (label: string, section: string, storage: 'column' | 'custom' = 'column'): FeedbackFieldDefinition => ({
  label, type: 'rating', required: true, min: 1, max: 5, storage, section,
})

const configurations: Record<string, FeedbackFieldConfiguration> = {
  'interview support': {
    company_name: { label: 'Company Name', type: 'text', required: true, section: 'Interview Details' },
    interviewer_name: { label: 'Interviewer Name', type: 'text', required: true, section: 'Interview Details' },
    interview_round: { label: 'Interview Round', type: 'text', section: 'Interview Details' },
    communication: rating('Communication', 'Communication Assessment'),
    technical: rating('Technical', 'Technical Assessment'),
    confidence: rating('Confidence', 'Communication Assessment'),
    project_explanation: rating('Project Explanation', 'Technical Assessment'),
    read_proper: { label: 'Read Proper', type: 'select', options: ['Yes', 'No'], section: 'Technical Assessment' },
    ...additionalFields,
  },
  'free counselling': {
    communication: rating('Communication', 'Communication Assessment'),
    career_clarity: rating('Career Clarity', 'Career Assessment', 'custom'),
    confidence: rating('Confidence', 'Communication Assessment'),
    resume_readiness: rating('Resume Readiness', 'Resume Review', 'custom'),
    career_goal_understanding: rating('Career Goal Understanding', 'Career Assessment', 'custom'),
    ...additionalFields,
  },
  jdc: {
    jd_understanding: rating('JD Understanding', 'Technical Assessment', 'custom'),
    role_alignment: rating('Role Alignment', 'Career Assessment', 'custom'),
    ...additionalFields,
  },
  ruc: {
    resume_quality: rating('Resume Quality', 'Resume Review', 'custom'),
    role_alignment: rating('Role Alignment', 'Career Assessment', 'custom'),
    ...additionalFields,
  },
  tac: {
    technical: rating('Core Technical Knowledge', 'Technical Assessment'),
    confidence: rating('Confidence', 'Communication Assessment'),
    role_readiness: rating('Role Readiness', 'Career Assessment', 'custom'),
    ...additionalFields,
  },
  'training session': {
    participation: rating('Participation', 'Training Assessment', 'custom'),
    assignment_completion: rating('Assignment Completion', 'Training Assessment', 'custom'),
    ...additionalFields,
  },
  mock: {
    ...Object.fromEntries([
      ['overall_interview_readiness', 'Overall Interview Readiness'], ['confidence_level', 'Confidence Level'],
      ['communication', 'Communication'], ['professional_introduction', 'Professional Introduction'],
      ['resume_explanation', 'Resume Explanation'], ['technical_knowledge', 'Technical Knowledge'],
      ['problem_solving', 'Problem Solving'], ['behavioral_questions', 'Behavioral Questions'],
      ['situation_based_answers', 'Situation Based Answers'], ['system_design_architecture', 'System Design / Architecture'],
      ['coding_skills', 'Coding Skills'], ['debugging_approach', 'Debugging Approach'],
      ['time_management', 'Time Management'], ['listening_skills', 'Listening Skills'],
      ['english_fluency', 'English Fluency'], ['body_language', 'Body Language'], ['professionalism', 'Professionalism'],
    ].map(([name, label]) => [name, rating(label, 'Candidate Readiness', 'custom')])),
    overall_recommendation: { label: 'Overall Recommendation', type: 'select', required: true, storage: 'custom', options: ['Ready for Interview', 'Needs Practice', 'Needs More Preparation', 'Not Ready'], section: 'Candidate Readiness' },
    strengths: { label: 'Strengths', type: 'textarea', section: 'Strengths' },
    weaknesses: { label: 'Weaknesses', type: 'textarea', storage: 'custom', section: 'Weaknesses' },
    improvement_suggestions: { label: 'Improvement Suggestions', type: 'textarea', storage: 'custom', section: 'Improvement Suggestions' },
    recommended_topics: { label: 'Recommended Topics', type: 'multiselect', storage: 'custom', options: ['Communication', 'Java', 'React', 'AWS', 'SQL', 'Behavioral', 'System Design', 'Leadership', 'Problem Solving', 'Confidence Building', 'Mock Practice'], section: 'Recommended Topics' },
    overall_expert_notes: { label: 'Overall Expert Notes', type: 'textarea', storage: 'custom', section: 'Overall Expert Notes' },
    candidate_action_plan: { label: 'Candidate Action Plan', type: 'textarea', storage: 'custom', section: 'Candidate Action Plan' },
  },
}

const humanize = (name: string) => name.replace(/_/g, ' ').replace(/\b\w/g, (letter) => letter.toUpperCase())
const normalizeTaskType = (taskType: string) => {
  const normalized = taskType.trim().toLowerCase().replace(/\s+/g, ' ')
  const aliases: Record<string, string> = {
    'interview support - google doc': 'interview support',
    'otter support': 'interview support',
    'resume + ruc': 'ruc',
    'normal training support session': 'interview support',
    'o training support session': 'interview support',
    'job description understanding session': 'jdc',
    'resume understanding session': 'ruc',
    'ats resume content and resume understanding session': 'ruc',
    'technical assessment understanding session': 'tac',
    'mock interview session': 'mock',
    'free counseling': 'free counselling',
    'free counseling call': 'free counselling',
    training: 'training session',
  }
  return aliases[normalized] ?? normalized
}

export const getFeedbackConfiguration = (taskType: string, apiFields?: unknown): FeedbackFieldConfiguration => {
  if (apiFields && typeof apiFields === 'object' && !Array.isArray(apiFields)) {
    const taskConfiguration = configurations[normalizeTaskType(taskType)]
    return Object.fromEntries(Object.entries(apiFields as Record<string, Record<string, unknown>>).map(([name, field]) => {
      const definition: FeedbackFieldDefinition = {
        label: String(field.label ?? humanize(name)),
        type: field.type === 'rating' ? 'rating' : field.type === 'select' ? 'select' : field.type === 'multiselect' ? 'multiselect' : field.type === 'textarea' ? 'textarea' : 'text',
        required: Boolean(field.required),
        min: Number.isFinite(Number(field.min)) ? Number(field.min) : undefined,
        max: Number.isFinite(Number(field.max)) ? Number(field.max) : undefined,
        storage: field.storage === 'custom' ? 'custom' : field.storage === 'column' ? 'column' : taskConfiguration?.[name]?.storage ?? (name in additionalFields ? 'column' : undefined),
        options: Array.isArray(field.options) ? field.options.map(String) : name === 'read_proper' ? ['Yes', 'No'] : undefined,
        section: taskConfiguration?.[name]?.section ?? (name in additionalFields ? additionalFields[name].section : 'Assessment'),
      }
      return [name, definition]
    }))
  }
  const configuration = configurations[normalizeTaskType(taskType)]
  return configuration ? Object.fromEntries(Object.entries(configuration).map(([name, definition]) => [name, { ...definition }])) : {}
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
