export const easternZone = 'America/New_York'
const local = new Intl.DateTimeFormat('sv-SE', {
  timeZone:easternZone, year:'numeric',month:'2-digit',day:'2-digit',
  hour:'2-digit',minute:'2-digit',second:'2-digit',hourCycle:'h23'
})
export const easternDate = (date=new Date()) => local.format(date).slice(0,10)
export const easternTime = (date:Date) => local.format(date).slice(11,16)

// Reject gaps and folds. For persisted tasks prefer the precise server instant.
export function parseEastern(date?:string, time?:string) {
  if (!date || !time) return null
  const text=date+' '+(time.length===5?time+':00':time)
  const ms=Date.parse(text.replace(' ','T')+'Z')
  if (!Number.isFinite(ms)) return null
  const matches=[4,5].map(h=>new Date(ms+h*3600000)).filter(d=>local.format(d)===text)
  return matches.length===1 ? matches[0] : null
}

export function formatEastern(value:string|Date) {
  const date=value instanceof Date ? value : new Date(value)
  return Number.isFinite(date.getTime()) ? new Intl.DateTimeFormat('en-US',{
    timeZone:easternZone,year:'numeric',month:'short',day:'numeric',hour:'numeric',minute:'2-digit',second:'2-digit',timeZoneName:'short'
  }).format(date) : 'Unavailable'
}
