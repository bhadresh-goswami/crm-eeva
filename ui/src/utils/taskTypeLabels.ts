export const renamedTaskTypes = [
  { id: 1, old: 'Interview Support - Google Doc', name: 'Normal Training Support Session', short: 'Normal Training' },
  { id: 2, old: 'Otter Support', name: 'O Training Support Session', short: 'O Training' },
  { id: 3, old: 'JDC', name: 'Job Description Understanding Session', short: 'JD Understanding' },
  { id: 4, old: 'RUC', name: 'Resume Understanding Session', short: 'Resume Understanding' },
  { id: 5, old: 'Resume + RUC', name: 'ATS resume Content and Resume Understanding Session', short: 'ATS Resume' },
  { id: 6, old: 'TAC', name: 'Technical Assessment Understanding Session', short: 'Technical Assessment' },
  { id: 8, old: 'Mock', name: 'Mock Interview Session', short: 'Mock Interview' },
]

const normalize = (value: string) => value.trim().toLowerCase().replace(/\s+/g, ' ')
const labelsByName = new Map(renamedTaskTypes.flatMap((type) =>
  [type.old, type.name, type.short].map((name) => [normalize(name), type] as const),
))

export const taskTypeLabel = (value: unknown, id?: number | string | null) => {
  const name = String(value ?? '').trim()
  const byName = labelsByName.get(normalize(name))
  const type = name ? byName : renamedTaskTypes.find((item) => item.id === Number(id))
  return type?.short ?? name
}

export const legacyTaskTypeName = (name: string) => labelsByName.get(normalize(name))?.old ?? name
