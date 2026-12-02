'use client'

import { useState, useRef, useEffect } from 'react'
import { Download, FileSpreadsheet, FileText } from 'lucide-react'

interface QuotationRow {
  number: string
  status: string
  etapa?: string
  client_name?: string
  client_rut?: string
  fecha_salida?: string | null
  issue_date: string
  total: number
  vendedor_name?: string
  pipeline_name?: string
  company?: string
}

const STATUS_ES: Record<string, string> = {
  open: 'Abierta',
  won: 'Ganada',
  lost: 'Perdida',
}

const ETAPA_ES: Record<string, string> = {
  lead: 'Lead',
  contactado: 'Contactado',
  cotizacion: 'Cotización',
  negociacion: 'Negociación',
  cierre: 'Cierre',
}

function formatCLP(n: number) {
  return new Intl.NumberFormat('es-CL', { style: 'currency', currency: 'CLP', maximumFractionDigits: 0 }).format(n)
}

function formatDate(d?: string | null) {
  if (!d) return ''
  const [y, m, day] = d.split('-')
  return `${day}/${m}/${y}`
}

interface Props {
  quotations: QuotationRow[]
  filterLabel?: string   // e.g. "Noviembre 2026" or "2026"
}

export default function ExportButton({ quotations, filterLabel }: Props) {
  const [open, setOpen] = useState(false)
  const ref = useRef<HTMLDivElement>(null)

  useEffect(() => {
    function handleClick(e: MouseEvent) {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false)
    }
    document.addEventListener('mousedown', handleClick)
    return () => document.removeEventListener('mousedown', handleClick)
  }, [])

  const filename = `negocios${filterLabel ? `-${filterLabel.toLowerCase().replace(/\s+/g, '-')}` : ''}`

  function exportXLS() {
    setOpen(false)
    const headers = ['N° Negocio', 'Cliente', 'RUT', 'Fecha servicio', 'Fecha emisión', 'Estado', 'Etapa', 'Ejecutivo', 'Pipeline', 'Total CLP']
    const rows = quotations.map(q => [
      q.number,
      q.client_name ?? '',
      q.client_rut ?? '',
      formatDate(q.fecha_salida),
      formatDate(q.issue_date),
      STATUS_ES[q.status] ?? q.status,
      ETAPA_ES[q.etapa ?? ''] ?? (q.etapa ?? ''),
      q.vendedor_name ?? '',
      q.pipeline_name ?? '',
      q.total,
    ])

    const escXml = (v: string | number) => String(v).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;')

    const headerCells = headers.map(h => `<Cell ss:StyleID="hdr"><Data ss:Type="String">${escXml(h)}</Data></Cell>`).join('')
    const dataRows = rows.map(row =>
      '<Row>' + row.map((cell, i) => {
        const isNum = i === 9  // columna Total
        return `<Cell><Data ss:Type="${isNum ? 'Number' : 'String'}">${escXml(cell)}</Data></Cell>`
      }).join('') + '</Row>'
    ).join('\n')

    const xml = `<?xml version="1.0" encoding="UTF-8"?>
<?mso-application progid="Excel.Sheet"?>
<Workbook xmlns="urn:schemas-microsoft-com:office:spreadsheet"
 xmlns:ss="urn:schemas-microsoft-com:office:spreadsheet">
 <Styles>
  <Style ss:ID="hdr">
   <Font ss:Bold="1" ss:Color="#FFFFFF"/>
   <Interior ss:Color="#1B8A4B" ss:Pattern="Solid"/>
  </Style>
 </Styles>
 <Worksheet ss:Name="Negocios">
  <Table>
   <Row>${headerCells}</Row>
${dataRows}
  </Table>
 </Worksheet>
</Workbook>`

    const blob = new Blob([xml], { type: 'application/vnd.ms-excel;charset=utf-8' })
    const url = URL.createObjectURL(blob)
    const a = document.createElement('a')
    a.href = url
    a.download = `${filename}.xls`
    a.click()
    URL.revokeObjectURL(url)
  }

  function exportPDF() {
    setOpen(false)
    const rows = quotations.map(q => `
      <tr>
        <td>${q.number}</td>
        <td>${q.client_name ?? ''}</td>
        <td>${q.client_rut ?? ''}</td>
        <td>${formatDate(q.fecha_salida)}</td>
        <td>${STATUS_ES[q.status] ?? q.status}</td>
        <td>${q.vendedor_name ?? ''}</td>
        <td style="text-align:right">${formatCLP(q.total)}</td>
      </tr>`).join('')

    const total = quotations.reduce((s, q) => s + (q.total || 0), 0)
    const won = quotations.filter(q => q.status === 'won').length
    const html = `<!DOCTYPE html>
<html lang="es">
<head>
<meta charset="utf-8">
<title>Negocios${filterLabel ? ' — ' + filterLabel : ''}</title>
<style>
  body { font-family: Arial, sans-serif; font-size: 11px; color: #111; margin: 24px; }
  h1 { font-size: 16px; margin-bottom: 4px; color: #1B8A4B; }
  .meta { font-size: 11px; color: #666; margin-bottom: 16px; }
  table { width: 100%; border-collapse: collapse; }
  th { background: #1B8A4B; color: white; padding: 6px 8px; text-align: left; font-size: 10px; }
  td { padding: 5px 8px; border-bottom: 1px solid #e5e7eb; vertical-align: top; }
  tr:nth-child(even) td { background: #f9fafb; }
  .footer { margin-top: 12px; font-weight: bold; text-align: right; font-size: 12px; }
  @media print { body { margin: 12px; } button { display: none; } }
</style>
</head>
<body>
<h1>TransCCL — Negocios${filterLabel ? ' · ' + filterLabel : ''}</h1>
<div class="meta">${quotations.length} negocios · ${won} ganados · Generado ${new Date().toLocaleDateString('es-CL')}</div>
<table>
  <thead>
    <tr>
      <th>N° Negocio</th><th>Cliente</th><th>RUT</th>
      <th>Fecha servicio</th><th>Estado</th><th>Ejecutivo</th><th>Total</th>
    </tr>
  </thead>
  <tbody>${rows}</tbody>
</table>
<div class="footer">Total: ${formatCLP(total)}</div>
<script>window.onload = () => window.print()</script>
</body>
</html>`

    const win = window.open('', '_blank', 'width=900,height=700')
    if (!win) return
    win.document.write(html)
    win.document.close()
  }

  return (
    <div ref={ref} className="relative">
      <button
        onClick={() => setOpen(o => !o)}
        className="flex items-center gap-1.5 px-3 py-2 text-sm font-medium rounded-lg border border-gray-200 text-gray-600 hover:bg-gray-50 transition-colors"
      >
        <Download className="w-4 h-4" />
        Exportar
      </button>

      {open && (
        <div className="absolute right-0 top-full mt-1 z-50 bg-white border border-gray-200 rounded-lg shadow-lg py-1 min-w-[160px]">
          <button
            onClick={exportXLS}
            className="w-full flex items-center gap-2.5 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 transition-colors"
          >
            <FileSpreadsheet className="w-4 h-4 text-green-600 flex-shrink-0" />
            Excel (.xls)
          </button>
          <button
            onClick={exportPDF}
            className="w-full flex items-center gap-2.5 px-4 py-2 text-sm text-gray-700 hover:bg-gray-50 transition-colors"
          >
            <FileText className="w-4 h-4 text-red-500 flex-shrink-0" />
            PDF (imprimir)
          </button>
        </div>
      )}
    </div>
  )
}
