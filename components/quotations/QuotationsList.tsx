'use client'

import { useRouter, usePathname } from 'next/navigation'
import { useState } from 'react'
import Link from 'next/link'
import { formatCLP, formatDate, getStatusLabel } from '@/lib/utils'
import { Input } from '@/components/ui/input'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { Eye, ArrowUpDown, ArrowUp, ArrowDown } from 'lucide-react'

interface Quotation {
  id: string
  number: string
  status: string
  issue_date: string
  expiry_date?: string
  fecha_salida?: string | null
  total: number
  client_name?: string
  vendedor_name?: string
  vendedor_id?: string
  payment_status?: string | null
}

type SortKey = 'fecha_salida' | 'issue_date' | 'total' | 'number'
type SortDir = 'asc' | 'desc'

interface Vendedor { id: string; name: string }

interface Props {
  quotations: Quotation[]
  vendedores: Vendedor[]
  isAdmin: boolean
  currentFilters: { status?: string; month?: string; vendedor?: string; q?: string }
}

const STATUS_OPTIONS = [
  { value: 'all', label: 'Todos los estados' },
  { value: 'open', label: 'Abiertas' },
  { value: 'won', label: 'Ganadas' },
  { value: 'lost', label: 'Perdidas' },
]

export default function QuotationsList({ quotations, vendedores, isAdmin, currentFilters }: Props) {
  const router = useRouter()
  const pathname = usePathname()
  const [sortKey, setSortKey] = useState<SortKey>('fecha_salida')
  const [sortDir, setSortDir] = useState<SortDir>('asc')

  function toggleSort(key: SortKey) {
    if (sortKey === key) setSortDir(d => d === 'asc' ? 'desc' : 'asc')
    else { setSortKey(key); setSortDir('asc') }
  }

  const sorted = [...quotations].sort((a, b) => {
    let av: string | number | null = null
    let bv: string | number | null = null
    if (sortKey === 'fecha_salida') { av = a.fecha_salida ?? a.issue_date; bv = b.fecha_salida ?? b.issue_date }
    else if (sortKey === 'issue_date') { av = a.issue_date; bv = b.issue_date }
    else if (sortKey === 'total') { av = a.total; bv = b.total }
    else if (sortKey === 'number') { av = a.number; bv = b.number }
    if (av == null && bv == null) return 0
    if (av == null) return 1
    if (bv == null) return -1
    const cmp = av < bv ? -1 : av > bv ? 1 : 0
    return sortDir === 'asc' ? cmp : -cmp
  })

  function SortIcon({ k }: { k: SortKey }) {
    if (sortKey !== k) return <ArrowUpDown className="w-3 h-3 ml-1 inline opacity-40" />
    return sortDir === 'asc' ? <ArrowUp className="w-3 h-3 ml-1 inline text-green-600" /> : <ArrowDown className="w-3 h-3 ml-1 inline text-green-600" />
  }

  function updateFilter(key: string, value: string | null) {
    const params = new URLSearchParams()
    const current = { ...currentFilters, [key]: (!value || value === 'all') ? '' : value }
    Object.entries(current).forEach(([k, v]) => { if (v) params.set(k, v) })
    router.push(`${pathname}?${params.toString()}`)
  }

  return (
    <div className="space-y-4">
      {/* Filtros */}
      <div className="flex flex-wrap gap-3">
        <Input
          placeholder="Buscar por N° o cliente..."
          defaultValue={currentFilters.q}
          onChange={e => updateFilter('q', e.target.value)}
          className="max-w-xs"
        />
        <Select
          value={currentFilters.status || 'all'}
          onValueChange={v => updateFilter('status', v)}
        >
          <SelectTrigger className="w-44">
            <SelectValue placeholder="Estado" />
          </SelectTrigger>
          <SelectContent>
            {STATUS_OPTIONS.map(o => (
              <SelectItem key={o.value} value={o.value}>{o.label}</SelectItem>
            ))}
          </SelectContent>
        </Select>

        {isAdmin && (
          <Select
            value={currentFilters.vendedor || 'all'}
            onValueChange={v => updateFilter('vendedor', v)}
          >
            <SelectTrigger className="w-44">
              <SelectValue placeholder="Vendedor" />
            </SelectTrigger>
            <SelectContent>
              <SelectItem value="all">Todos los vendedores</SelectItem>
              {vendedores.map(v => (
                <SelectItem key={v.id} value={v.id}>{v.name}</SelectItem>
              ))}
            </SelectContent>
          </Select>
        )}

        <input
          type="month"
          value={currentFilters.month || ''}
          onChange={e => updateFilter('month', e.target.value)}
          className="border rounded-md px-3 py-2 text-sm"
        />
      </div>

      {/* Tabla */}
      <div className="bg-white rounded-xl border overflow-hidden">
        <table className="w-full text-sm">
          <thead className="bg-gray-50 border-b">
            <tr>
              <th className="text-left px-4 py-3 font-medium text-gray-500 cursor-pointer select-none" onClick={() => toggleSort('number')}>N° <SortIcon k="number" /></th>
              <th className="text-left px-4 py-3 font-medium text-gray-500">Cliente</th>
              {isAdmin && <th className="text-left px-4 py-3 font-medium text-gray-500">Vendedor</th>}
              <th className="text-left px-4 py-3 font-medium text-gray-500">Estado</th>
              <th className="text-left px-4 py-3 font-medium text-gray-500 cursor-pointer select-none" onClick={() => toggleSort('fecha_salida')}>Fecha Servicio <SortIcon k="fecha_salida" /></th>
              <th className="text-left px-4 py-3 font-medium text-gray-500 cursor-pointer select-none" onClick={() => toggleSort('issue_date')}>Emisión <SortIcon k="issue_date" /></th>
              <th className="text-right px-4 py-3 font-medium text-gray-500 cursor-pointer select-none" onClick={() => toggleSort('total')}>Total <SortIcon k="total" /></th>
              <th className="px-4 py-3"></th>
            </tr>
          </thead>
          <tbody>
            {sorted.length === 0 ? (
              <tr>
                <td colSpan={isAdmin ? 8 : 7} className="text-center py-12 text-gray-400">
                  No se encontraron cotizaciones
                </td>
              </tr>
            ) : (
              sorted.map(q => {
                const { label, color } = getStatusLabel(q.status)
                return (
                  <tr key={q.id} className="border-b last:border-0" style={q.status === 'won' ? { background: '#f0fdf4' } : undefined}>
                    <td className="px-4 py-3 font-mono text-xs font-medium text-gray-700">{q.number}</td>
                    <td className="px-4 py-3 font-medium text-gray-900">{q.client_name ?? '—'}</td>
                    {isAdmin && <td className="px-4 py-3 text-gray-600">{q.vendedor_name ?? '—'}</td>}
                    <td className="px-4 py-3">
                      <div className="flex flex-col gap-0.5">
                        <span className={`inline-flex px-2 py-0.5 rounded-full text-xs font-medium ${color}`}>
                          {label}
                        </span>
                        {q.payment_status === 'paid' && (
                          <span className="text-[10px] font-bold text-green-700">💳 PAGADO</span>
                        )}
                      </div>
                    </td>
                    <td className="px-4 py-3 text-gray-500 font-medium">{q.fecha_salida ? formatDate(q.fecha_salida) : '—'}</td>
                    <td className="px-4 py-3 text-gray-500">{formatDate(q.issue_date)}</td>
                    <td className="px-4 py-3 text-right font-medium text-gray-900">{formatCLP(q.total)}</td>
                    <td className="px-4 py-3">
                      <Link href={`/cotizaciones/${q.id}`} className="text-blue-600 hover:text-blue-800">
                        <Eye className="w-4 h-4" />
                      </Link>
                    </td>
                  </tr>
                )
              })
            )}
          </tbody>
        </table>
      </div>
    </div>
  )
}
