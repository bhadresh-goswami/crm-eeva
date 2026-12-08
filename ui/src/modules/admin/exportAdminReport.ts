import { easternScheduled, reports, type Report, type ReportRow } from './adminReportDefinitions'

export default async function exportAdminReport(report: Report, rows: ReportRow[], filters: [string, string][]) {
  const { Workbook } = await import('exceljs')
  const workbook = new Workbook()
  workbook.creator = 'CRM Admin Reports'
  const definition = reports[report]
  const sheet = workbook.addWorksheet(definition.label, { views: [{ state: 'frozen', ySplit: 1 }] })
  sheet.columns = definition.columns.map(column => ({
    key: column.key, header: column.label, width: Math.min(36, Math.max(16, column.label.length + 4)),
    style: column.type === 'money' ? { numFmt: '#,##0.00' }
      : column.type === 'scheduled' ? { numFmt: 'yyyy-mm-dd hh:mm:ss' } : {},
  }))
  const header = sheet.getRow(1)
  header.font = { bold: true, color: { argb: 'FFFFFFFF' } }
  header.fill = { type: 'pattern', pattern: 'solid', fgColor: { argb: 'FF192A43' } }
  sheet.autoFilter = { from: { row: 1, column: 1 }, to: { row: rows.length + 1, column: definition.columns.length } }
  for (const row of rows) {
    sheet.addRow(definition.columns.map(column => {
      const value = row[column.key]
      if (value === null || value === undefined || value === '') return null
      if (column.type === 'number' || column.type === 'money') return Number(value)
      if (column.type === 'scheduled') {
        const wallClock = new Date(easternScheduled(value).replace(' ', 'T') + 'Z')
        return Number.isNaN(wallClock.getTime()) ? String(value) : wallClock
      }
      return String(value).slice(0, 32767)
    }))
  }
  const notes = workbook.addWorksheet('Report filters')
  notes.columns = [{ header: 'Filter', width: 28 }, { header: 'Value', width: 44 }]
  notes.getRow(1).font = { bold: true }
  notes.addRows([['Report', definition.label], ['Rows', rows.length], ...filters])
  const buffer = await workbook.xlsx.writeBuffer()
  const blob = new Blob([new Uint8Array(buffer)], {
    type: 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
  })
  const url = URL.createObjectURL(blob)
  const link = document.createElement('a')
  link.href = url
  link.download = `crm-${report}-${new Date().toISOString().slice(0, 10)}.xlsx`
  link.click()
  window.setTimeout(() => URL.revokeObjectURL(url), 1000)
}
