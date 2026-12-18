import { createContext } from 'react'

export const TaskCompletion = createContext<{
  requestedId: number | null
  request: (id: number | null) => void
}>({ requestedId: null, request: () => {} })
