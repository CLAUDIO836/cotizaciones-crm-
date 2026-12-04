'use client'

import { useState, useMemo, useRef, useEffect } from 'react'
import {
  ComposedChart, Bar, Line, XAxis, YAxis, CartesianGrid,
  Legend, ResponsiveContainer,
} from 'recharts'
import { formatCLP, getMonthName } from '@/lib/utils'
import type { QuotationSummary } from '@/lib/api'

interface Profile { id: string; name: string }

const MONTH_NAMES = ['Enero','Febrero','Marzo','Abril','Mayo','Junio',
                     'Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre']
const MONTH_SHORT = ['ENE','FEB','MAR','ABR','MAY','JUN','JUL','AGO','SEP','OCT','NOV','DIC']

function fmt2(n: number) { return String(n).padStart(2, '0') }
function dateStr(y: number, m: number, d: number) { return `${y}-${fmt2(m)}-${fmt2(d)}` }

// Convierte un timestamp UTC del servidor a fecha Chile (UTC-3)
function utcToChileDate(isoUtc: string): string {
  const d = new Date(new Date(isoUtc).getTime() - 3 * 60 * 60 * 1000)
  return d.toISOString().slice(0, 10)
}

// Fecha local del browser en formato YYYY-MM-DD (no toISOString — ese da UTC)
function localDateStr(d: Date): string {
  return `${d.getFullYear()}-${String(d.getMonth() + 1).padStart(2, '0')}-${String(d.getDate()).padStart(2, '0')}`
}
function toDateStr(d: Date) { return localDateStr(d) }

// Parsea "YYYY-MM-DD" como fecha local (new Date("YYYY-MM-DD") la trata como UTC)
function parseDateLocal(s: string): Date {
  const [y, m, d] = s.split('-').map(Number)
  return new Date(y, m - 1, d)
}

// Fecha de creación (para "abiertas" — cuándo se abrió la cotización)
function getCreatedDate(q: QuotationSummary): string {
  if (q.created_at) return utcToChileDate(q.created_at)
  if (q.issue_date) return q.issue_date.slice(0, 10)
  return ''
}

// Fecha de último cambio de estado (para "ganadas"/"perdidas" — cuándo cambió)
// Fallback a issue_date/created_at para históricos importados desde Pipedrive sin log de estado
function getStatusDate(q: QuotationSummary): string {
  if (q.updated_at) return utcToChileDate(q.updated_at)
  if (q.issue_date) return q.issue_date.slice(0, 10)
  if (q.created_at) return utcToChileDate(q.created_at)
  return ''
}

// Fecha de actividad por status:
// - abiertas  → cuándo se creó el negocio (created_at > issue_date)
// - ganadas/perdidas → cuándo cambió el estado (updated_at del log)
function getActivityDate(q: QuotationSummary): string {
  if (q.status === 'open') return getCreatedDate(q)
  return getStatusDate(q)
}

// Fecha del servicio: fecha_salida si existe, si no issue_date, si no created_at
function getServiceDate(q: QuotationSummary): string {
  if (q.fecha_salida) return q.fecha_salida.slice(0, 10)
  if (q.issue_date)   return q.issue_date.slice(0, 10)
  return getCreatedDate(q)
}

function getWeekStart(d: Date): Date {
  const day = d.getDay()
  const diff = day === 0 ? -6 : 1 - day
  const r = new Date(d)
  r.setDate(d.getDate() + diff)
  r.setHours(0, 0, 0, 0)
  return r
}

function daysBetween(from: string, to: string) {
  return Math.round((new Date(to).getTime() - new Date(from).getTime()) / 86400000) + 1
}

function sum(qs: QuotationSummary[]) {
  return qs.reduce((s, q) => s + Number(q.total ?? 0), 0)
}

function formatLabel(d: Date, gran: 'day' | 'week' | 'month') {
  if (gran === 'month') return getMonthName(d.getMonth() + 1).slice(0, 3) + ' ' + String(d.getFullYear()).slice(2)
  return `${d.getDate()}/${d.getMonth() + 1}`
}

// ── Custom Tooltip ─────────────────────────────────────────────────────────────
function CustomTooltip({ active, payload, label }: {
  active?: boolean
  payload?: Array<{ name: string; value: number; color: string }>
  label?: string
}) {
  if (!active || !payload?.length) return null
  return (
    <div style={{ background: '#fff', border: '1px solid #e5e7eb', borderRadius: 8, padding: '10px 14px', boxShadow: '0 2px 8px rgba(0,0,0,.1)', fontSize: 12 }}>
      <p style={{ margin: '0 0 6px', fontWeight: 700, color: '#111' }}>{label}</p>
      {payload.map(e => (
        <p key={e.name} style={{ margin: '2px 0', color: e.color }}>
          {e.name}: {e.name === 'Monto gan.' ? formatCLP(e.value) : e.value}
        </p>
      ))}
    </div>
  )
}

// ── KPI card ───────────────────────────────────────────────────────────────────
function KpiCard({ label, count, monto, color, bg }: {
  label: string; count: number; monto: number; color: string; bg: string
}) {
  return (
    <div className="bg-white rounded-xl border p-5 flex flex-col gap-2">
      <p className="text-xs text-gray-500 uppercase tracking-wide">{label}</p>
      <div className="flex items-end gap-2">
        <span className="text-4xl font-black" style={{ color }}>{count}</span>
        <span className="text-sm text-gray-400 mb-1">negocio{count !== 1 ? 's' : ''}</span>
      </div>
      <div className="rounded-lg px-3 py-2 text-sm font-bold" style={{ background: bg, color }}>
        {formatCLP(monto)}
      </div>
    </div>
  )
}

interface DrillItem { label: string; qs: QuotationSummary[]; status: 'won' | 'lost' | 'open' }

// ── Date Range Picker estilo Google Ads ────────────────────────────────────────
function DateRangePicker({
  calStart, calEnd, todayStr, quotations, onChange,
}: {
  calStart: string; calEnd: string; todayStr: string
  quotations: QuotationSummary[]
  onChange: (s: string, e: string) => void
}) {
  const [open, setOpen] = useState(false)
  const [inputStart, setInputStart] = useState(calStart)
  const [inputEnd,   setInputEnd]   = useState(calEnd)
  const ref = useRef<HTMLDivElement>(null)
  const now = new Date(todayStr + 'T12:00:00')
  const curY = now.getFullYear()
  const curM = now.getMonth() + 1

  useEffect(() => { setInputStart(calStart); setInputEnd(calEnd) }, [calStart, calEnd])

  useEffect(() => {
    function onOut(e: MouseEvent) {
      if (ref.current && !ref.current.contains(e.target as Node)) setOpen(false)
    }
    if (open) document.addEventListener('mousedown', onOut)
    return () => document.removeEventListener('mousedown', onOut)
  }, [open])

  // Años con datos + año actual, descendente
  const years = useMemo(() => {
    const ys = new Set<number>([curY])
    quotations.forEach(q => { if (q.year) ys.add(q.year) })
    return [...ys].sort((a, b) => b - a)
  }, [quotations, curY])

  // Meses con datos { "YYYY-MM": true }
  const monthsWithData = useMemo(() => {
    const s = new Set<string>()
    quotations.forEach(q => {
      const raw = q.created_at || q.issue_date
      if (raw) s.add(raw.slice(0, 7))
    })
    return s
  }, [quotations])

  // Etiqueta del botón disparador
  const label = useMemo(() => {
    if (calStart === calEnd) {
      if (calStart === todayStr) return 'Hoy'
      const y = new Date(now); y.setDate(now.getDate() - 1)
      if (calStart === dateStr(y.getFullYear(), y.getMonth()+1, y.getDate())) return 'Ayer'
      return calStart
    }
    if (calStart === '2020-01-01' && calEnd === todayStr) return 'Todo'
    const f30 = new Date(now); f30.setDate(now.getDate() - 29)
    if (calStart === dateStr(f30.getFullYear(), f30.getMonth()+1, f30.getDate()) && calEnd === todayStr)
      return 'Últimos 30 días'
    const sd = parseDateLocal(calStart)
    const y2 = sd.getFullYear(), m2 = sd.getMonth() + 1
    const first = `${y2}-${fmt2(m2)}-01`
    const lastD = new Date(y2, m2, 0)
    const last  = dateStr(lastD.getFullYear(), lastD.getMonth()+1, lastD.getDate())
    if (calStart === first && (calEnd === last || calEnd === todayStr))
      return MONTH_SHORT[m2 - 1] + ' ' + y2
    return `${calStart.slice(5)} → ${calEnd.slice(5)}`
  }, [calStart, calEnd, todayStr, now])

  function selectMonth(y: number, m: number) {
    const first = `${y}-${fmt2(m)}-01`
    const lastD = new Date(y, m, 0)
    const last  = dateStr(lastD.getFullYear(), lastD.getMonth()+1, lastD.getDate())
    onChange(first, last > todayStr ? todayStr : last)
    setOpen(false)
  }

  function quickSelect(type: string) {
    if (type === 'today') { onChange(todayStr, todayStr) }
    else if (type === 'yesterday') {
      const y = new Date(now); y.setDate(now.getDate() - 1)
      const s = dateStr(y.getFullYear(), y.getMonth()+1, y.getDate())
      onChange(s, s)
    } else if (type === 'week') {
      const dow = now.getDay(); const diff = dow === 0 ? -6 : 1 - dow
      const mon = new Date(now); mon.setDate(now.getDate() + diff)
      const sun = new Date(mon); sun.setDate(mon.getDate() + 6)
      const s = dateStr(mon.getFullYear(), mon.getMonth()+1, mon.getDate())
      const e = dateStr(sun.getFullYear(), sun.getMonth()+1, sun.getDate())
      onChange(s, e > todayStr ? todayStr : e)
    } else if (type === 'last30') {
      const f = new Date(now); f.setDate(now.getDate() - 29)
      onChange(dateStr(f.getFullYear(), f.getMonth()+1, f.getDate()), todayStr)
    } else if (type === 'all') {
      onChange('2020-01-01', todayStr)
    }
    setOpen(false)
  }

  function isMonthActive(y: number, m: number) {
    const first = `${y}-${fmt2(m)}-01`
    const lastD = new Date(y, m, 0)
    const last  = dateStr(lastD.getFullYear(), lastD.getMonth()+1, lastD.getDate())
    return calStart === first && (calEnd === last || calEnd === todayStr)
  }

  function isQuickActive(type: string) {
    if (type === 'today') return calStart === todayStr && calEnd === todayStr
    if (type === 'yesterday') {
      const y = new Date(now); y.setDate(now.getDate() - 1)
      const s = dateStr(y.getFullYear(), y.getMonth()+1, y.getDate())
      return calStart === s && calEnd === s
    }
    if (type === 'week') {
      const dow = now.getDay(); const diff = dow === 0 ? -6 : 1 - dow
      const mon = new Date(now); mon.setDate(now.getDate() + diff)
      return calStart === dateStr(mon.getFullYear(), mon.getMonth()+1, mon.getDate())
    }
    if (type === 'last30') {
      const f = new Date(now); f.setDate(now.getDate() - 29)
      return calStart === dateStr(f.getFullYear(), f.getMonth()+1, f.getDate()) && calEnd === todayStr
    }
    if (type === 'all') return calStart === '2020-01-01' && calEnd === todayStr
    return false
  }

  return (
    <div ref={ref} className="relative">
      {/* Botón disparador */}
      <button
        onClick={() => setOpen(v => !v)}
        className="flex items-center gap-2 px-3 py-1.5 rounded-lg border text-sm font-medium transition-colors"
        style={open
          ? { background: '#f0fdf4', borderColor: '#1B8A4B', color: '#1B8A4B' }
          : { background: '#fff', borderColor: '#e5e7eb', color: '#374151' }
        }>
        <span>📅</span>
        <span>{label}</span>
        <span className="text-gray-400" style={{ fontSize: 9 }}>▼</span>
      </button>

      {open && (
        <div className="absolute right-0 top-full mt-1 z-50 bg-white rounded-xl shadow-xl select-none"
          style={{ width: 540, border: '1px solid #e5e7eb' }}>

          {/* Fila inputs de fecha + Aplicar */}
          <div className="flex items-center gap-2 px-4 py-3 border-b border-gray-100">
            <div className="flex items-center gap-1.5 flex-1">
              <span className="text-xs text-gray-400 whitespace-nowrap">Inicio</span>
              <input type="date" value={inputStart} max={todayStr}
                onChange={e => setInputStart(e.target.value)}
                className="flex-1 text-sm border rounded-md px-2 py-1 text-gray-700 outline-none focus:border-green-500"
                style={{ borderColor: '#d1d5db' }} />
            </div>
            <span className="text-gray-400 text-sm">—</span>
            <div className="flex items-center gap-1.5 flex-1">
              <span className="text-xs text-gray-400 whitespace-nowrap">Fin</span>
              <input type="date" value={inputEnd} max={todayStr}
                onChange={e => setInputEnd(e.target.value)}
                className="flex-1 text-sm border rounded-md px-2 py-1 text-gray-700 outline-none focus:border-green-500"
                style={{ borderColor: '#d1d5db' }} />
            </div>
            <button
              onClick={() => { if (inputStart && inputEnd) { onChange(inputStart > inputEnd ? inputEnd : inputStart, inputStart > inputEnd ? inputStart : inputEnd); setOpen(false) } }}
              className="text-xs px-3 py-1.5 rounded-lg font-semibold text-white whitespace-nowrap"
              style={{ background: '#1B8A4B' }}>
              Aplicar
            </button>
            <button onClick={() => setOpen(false)}
              className="text-xs px-2 py-1.5 rounded-lg border text-gray-500"
              style={{ borderColor: '#e5e7eb' }}>
              ✕
            </button>
          </div>

          {/* Body: accesos rápidos | grilla meses */}
          <div className="flex">
            {/* Accesos rápidos */}
            <div className="border-r border-gray-100 py-2 flex-shrink-0" style={{ width: 158 }}>
              {([
                ['Hoy',             'today'],
                ['Ayer',            'yesterday'],
                ['Esta semana',     'week'],
                ['Últimos 30 días', 'last30'],
                ['Todo',            'all'],
              ] as [string, string][]).map(([lbl, key]) => (
                <button key={key} onClick={() => quickSelect(key)}
                  className="w-full text-left px-4 py-2.5 text-sm transition-colors"
                  style={isQuickActive(key)
                    ? { background: '#f0fdf4', color: '#1B8A4B', fontWeight: 600 }
                    : { color: '#374151' }
                  }>
                  {lbl}
                </button>
              ))}
            </div>

            {/* Grilla año / meses */}
            <div className="flex-1 p-4 overflow-y-auto" style={{ maxHeight: 300 }}>
              {years.map(y => (
                <div key={y} className="mb-5 last:mb-0">
                  <p className="text-xs font-bold text-gray-500 mb-2 tracking-wide">{y}</p>
                  <div className="grid grid-cols-4 gap-1.5">
                    {MONTH_SHORT.map((mn, mi) => {
                      const m      = mi + 1
                      const ym     = `${y}-${fmt2(m)}`
                      const active = isMonthActive(y, m)
                      const hasData = monthsWithData.has(ym)
                      const isFuture = y > curY || (y === curY && m > curM + 1)
                      return (
                        <button key={m}
                          onClick={() => !isFuture && selectMonth(y, m)}
                          className="py-2 rounded-lg text-xs font-semibold transition-colors"
                          style={active
                            ? { background: '#1B8A4B', color: '#fff' }
                            : isFuture
                              ? { color: '#d1d5db', cursor: 'default', background: 'transparent' }
                              : hasData
                                ? { background: '#f0fdf4', color: '#166534', border: '1px solid #bbf7d0' }
                                : { background: '#f9fafb', color: '#6b7280' }
                          }>
                          {mn}
                        </button>
                      )
                    })}
                  </div>
                </div>
              ))}
            </div>
          </div>
        </div>
      )}
    </div>
  )
}

export default function DashboardClient({
  quotations,
  profiles,
  companies,
}: {
  quotations: QuotationSummary[]
  profiles: Profile[]
  companies: string[]
}) {
  const now = new Date()
  const todayStr = toDateStr(now)

  const [calStart,  setCalStart]  = useState(todayStr)
  const [calEnd,    setCalEnd]    = useState(todayStr)
  const [ejecutiva, setEjecutiva] = useState('all')
  const [empresa,   setEmpresa]   = useState('all')
  const [drill,     setDrill]     = useState<DrillItem | null>(null)

  const range = useMemo((): { from: string; to: string } => (
    { from: calStart, to: calEnd }
  ), [calStart, calEnd])

  // Base filter (ejecutiva + empresa)
  const filtered = useMemo(() =>
    quotations.filter(q => {
      if (ejecutiva !== 'all' && q.vendedor_id !== ejecutiva) return false
      if (empresa   !== 'all' && q.company       !== empresa)   return false
      return true
    }),
    [quotations, ejecutiva, empresa],
  )

  // 1 día → actividad (qué pasó hoy); rango multi-día → fecha_salida (qué servicios hay)
  const isSingleDay = calStart === calEnd
  const getDateFn = isSingleDay ? getActivityDate : getServiceDate
  const inRange = useMemo(() => {
    const { from, to } = range
    return filtered.filter(q => { const ds = getDateFn(q); return ds >= from && ds <= to })
  }, [filtered, range, getDateFn])

  // En single day: won/lost = actividad del día; open = snapshot actual (total en progreso)
  // En rango multi-día: todos por fecha_salida
  const wonInRange  = inRange.filter(q => q.status === 'won')
  const lostInRange = inRange.filter(q => q.status === 'lost')
  // "Abiertas" en modo single day = todos los actualmente open (sin filtro de fecha)
  const openInRange = isSingleDay
    ? filtered.filter(q => q.status === 'open')
    : inRange.filter(q => q.status === 'open')

  // Creadas en el rango (por fecha de creación, independiente del estado actual)
  const createdInRange = useMemo(() => {
    const { from, to } = range
    return filtered.filter(q => { const ds = getCreatedDate(q); return ds >= from && ds <= to })
  }, [filtered, range])

  // Eficiencia del período seleccionado (no histórico global)
  const totalCotizado = sum(inRange)
  const totalGanado   = sum(wonInRange)
  const eficiencia    = totalCotizado > 0 ? Math.round((totalGanado / totalCotizado) * 100) : 0

  // Chart granularity (auto based on range)
  const days = daysBetween(range.from, range.to)
  const gran: 'day' | 'week' | 'month' = days <= 31 ? 'day' : days <= 93 ? 'week' : 'month'

  // Build chart series
  const chartData = useMemo(() => {
    const { from, to } = range
    const fromD = parseDateLocal(from)   // parse como fecha local, no UTC
    const toD   = parseDateLocal(to)

    if (gran === 'day') {
      const result = []
      const cur = new Date(fromD)
      while (cur <= toD) {
        const ds = toDateStr(cur)
        const dq = filtered.filter(q => getDateFn(q) === ds)
        const cq = filtered.filter(q => getCreatedDate(q) === ds)
        result.push({
          label: formatLabel(cur, 'day'),
          Creadas:  cq.length,
          Ganadas:  dq.filter(q => q.status === 'won').length,
          Abiertas: dq.filter(q => q.status === 'open').length,
          Perdidas: dq.filter(q => q.status === 'lost').length,
          'Monto gan.': sum(dq.filter(q => q.status === 'won')),
          _qs: dq,
          _cqs: cq,
        })
        cur.setDate(cur.getDate() + 1)
      }
      return result
    }

    if (gran === 'week') {
      const result = []
      const ws = getWeekStart(new Date(fromD))
      while (ws <= toD) {
        const we = new Date(ws); we.setDate(ws.getDate() + 6)
        const wq = filtered.filter(q => { const ds = getDateFn(q); return ds >= localDateStr(ws) && ds <= localDateStr(we) })
        const cq = filtered.filter(q => { const ds = getCreatedDate(q); return ds >= localDateStr(ws) && ds <= localDateStr(we) })
        result.push({
          label: formatLabel(ws, 'week'),
          Creadas:  cq.length,
          Ganadas:  wq.filter(q => q.status === 'won').length,
          Abiertas: wq.filter(q => q.status === 'open').length,
          Perdidas: wq.filter(q => q.status === 'lost').length,
          'Monto gan.': sum(wq.filter(q => q.status === 'won')),
          _qs: wq,
          _cqs: cq,
        })
        ws.setDate(ws.getDate() + 7)
      }
      return result
    }

    // month
    const result = []
    const cur = new Date(fromD.getFullYear(), fromD.getMonth(), 1)
    while (cur <= toD) {
      const dStr  = localDateStr(cur)
      const nextM = new Date(cur.getFullYear(), cur.getMonth() + 1, 1)
      const nStr  = localDateStr(nextM)
      const mq = filtered.filter(q => { const ds = getDateFn(q); return ds >= dStr && ds < nStr })
      const cq = filtered.filter(q => { const ds = getCreatedDate(q); return ds >= dStr && ds < nStr })
      result.push({
        label: formatLabel(cur, 'month'),
        Creadas:  cq.length,
        Ganadas:  mq.filter(q => q.status === 'won').length,
        Abiertas: mq.filter(q => q.status === 'open').length,
        Perdidas: mq.filter(q => q.status === 'lost').length,
        'Monto gan.': sum(mq.filter(q => q.status === 'won')),
        _qs: mq,
        _cqs: cq,
      })
      cur.setMonth(cur.getMonth() + 1)
    }
    return result
  }, [filtered, range, gran])

  function handleBarClick(data: { _qs: QuotationSummary[]; label: string } | null, status: 'won' | 'lost' | 'open') {
    if (!data) return
    const qs = data._qs.filter(q => q.status === status)
    if (!qs.length) return
    setDrill({ label: data.label, qs, status })
  }

  const statusColor = { won: '#1B8A4B', lost: '#ef4444', open: '#3b82f6' }
  const statusLabel = { won: 'Ganadas', lost: 'Perdidas', open: 'Abiertas' }

  const rangeDescription = calStart === calEnd
    ? (calStart === todayStr ? 'hoy' : calStart)
    : `${calStart} → ${calEnd}`

  return (
    <div className="p-6 space-y-6">

      {/* ── Header + filtros ── */}
      <div className="flex flex-wrap items-start justify-between gap-4">
        <div>
          <h1 className="text-2xl font-bold text-gray-900">Dashboard</h1>
          <p className="text-sm text-gray-500 mt-0.5 capitalize">
            {now.toLocaleDateString('es-CL', { weekday: 'long', day: 'numeric', month: 'long', year: 'numeric' })}
          </p>
        </div>

        <div className="flex flex-wrap gap-2 items-center">

          {/* ── Selector de período ── */}
          <DateRangePicker
            calStart={calStart} calEnd={calEnd}
            todayStr={todayStr}
            quotations={quotations}
            onChange={(s, e) => { setCalStart(s); setCalEnd(e); setDrill(null) }}
          />

          {/* Ejecutiva */}
          <select value={ejecutiva}
            onChange={e => { setEjecutiva(e.target.value); setDrill(null) }}
            className="rounded-lg border px-3 py-1.5 text-sm text-gray-700 bg-white">
            <option value="all">Todas las ejecutivas</option>
            {profiles.map(p => <option key={p.id} value={p.id}>{p.name}</option>)}
          </select>

          {/* Empresa */}
          {companies.length > 1 && (
            <select value={empresa}
              onChange={e => { setEmpresa(e.target.value); setDrill(null) }}
              className="rounded-lg border px-3 py-1.5 text-sm text-gray-700 bg-white">
              <option value="all">Todas las empresas</option>
              {companies.map(c => <option key={c} value={c}>{c}</option>)}
            </select>
          )}
        </div>
      </div>

      {/* ── KPIs del rango ── */}
      <div>
        <p className="text-xs text-gray-400 uppercase tracking-widest mb-3 font-medium">
          Gestión {rangeDescription}
        </p>
        <div className="grid grid-cols-2 sm:grid-cols-4 gap-4">
          <KpiCard label="Creadas" count={createdInRange.length} monto={sum(createdInRange)} color="#6b7280" bg="#f3f4f6" />
          <KpiCard label="Ganadas" count={wonInRange.length} monto={sum(wonInRange)} color="#1B8A4B" bg="#f0fdf4" />
          <KpiCard label={isSingleDay ? 'En progreso' : 'Abiertas'} count={openInRange.length} monto={sum(openInRange)} color="#3b82f6" bg="#eff6ff" />
          <KpiCard label="Perdidas" count={lostInRange.length} monto={sum(lostInRange)} color="#ef4444" bg="#fef2f2" />
        </div>
      </div>

      {/* ── Eficiencia ── */}
      <div className="bg-white rounded-xl border p-4 flex flex-wrap items-center justify-between gap-4">
        <div>
          <p className="text-xs text-gray-500 uppercase tracking-wide">Eficiencia del período</p>
          <p className="text-3xl font-black mt-1" style={{ color: eficiencia >= 50 ? '#1B8A4B' : '#f59e0b' }}>{eficiencia}%</p>
        </div>
        <div className="flex gap-8">
          <div className="text-right">
            <p className="text-xs text-gray-400">Total cotizado</p>
            <p className="text-lg font-bold text-gray-700">{formatCLP(totalCotizado)}</p>
          </div>
          <div className="text-right">
            <p className="text-xs text-gray-400">Total ganado</p>
            <p className="text-lg font-bold" style={{ color: '#1B8A4B' }}>{formatCLP(totalGanado)}</p>
          </div>
        </div>
      </div>

      {/* ── Gráfico + tabla ejecutivas ── */}
      <div className="grid grid-cols-1 lg:grid-cols-2 gap-6">

        {/* Gráfico */}
        <div className="bg-white rounded-xl border p-5">
          <h2 className="font-semibold text-gray-900 mb-1">
            Tendencia — vista {gran === 'day' ? 'diaria' : gran === 'week' ? 'semanal' : 'mensual'}
          </h2>
          <p className="text-xs text-gray-400 mb-4">
            Barras = cantidad de cotizaciones · Línea = monto ganado · Click en barra para ver detalle
          </p>
          <ResponsiveContainer width="100%" height={260}>
            <ComposedChart data={chartData} margin={{ top: 0, right: 12, left: -20, bottom: 0 }}>
              <CartesianGrid strokeDasharray="3 3" stroke="#f0f0f0" />
              <XAxis dataKey="label" tick={{ fontSize: 10 }} interval="preserveStartEnd" />
              <YAxis yAxisId="left" tick={{ fontSize: 10 }} allowDecimals={false} />
              <YAxis yAxisId="right" orientation="right" tick={{ fontSize: 9 }}
                tickFormatter={v => v >= 1_000_000 ? `${(v/1_000_000).toFixed(1)}M` : v >= 1_000 ? `${(v/1_000).toFixed(0)}K` : String(v)} />
              <CustomTooltip />
              <Legend wrapperStyle={{ fontSize: 11 }} />
              <Bar yAxisId="left" dataKey="Creadas"  fill="#f97316" radius={[3,3,0,0]} />
              <Bar yAxisId="left" dataKey="Ganadas"  fill="#22c55e" radius={[3,3,0,0]}
                onClick={(d) => handleBarClick(d as unknown as { _qs: QuotationSummary[]; label: string }, 'won')} style={{ cursor: 'pointer' }} />
              <Bar yAxisId="left" dataKey="Abiertas" fill="#3b82f6" radius={[3,3,0,0]}
                onClick={(d) => handleBarClick(d as unknown as { _qs: QuotationSummary[]; label: string }, 'open')} style={{ cursor: 'pointer' }} />
              <Bar yAxisId="left" dataKey="Perdidas" fill="#ef4444" radius={[3,3,0,0]}
                onClick={(d) => handleBarClick(d as unknown as { _qs: QuotationSummary[]; label: string }, 'lost')} style={{ cursor: 'pointer' }} />
              <Line yAxisId="right" type="monotone" dataKey="Monto gan." stroke="#1B8A4B" strokeWidth={2} dot={false} />
            </ComposedChart>
          </ResponsiveContainer>
        </div>

        {/* Tabla por ejecutiva */}
        <div className="bg-white rounded-xl border overflow-hidden">
          <div className="px-5 py-4 border-b">
            <h2 className="font-semibold text-gray-900">
              Por ejecutiva
              <span className="text-xs text-gray-400 font-normal ml-2">
                {isSingleDay ? `(${rangeDescription} · Ab. = total en progreso)` : `(${rangeDescription})`}
              </span>
            </h2>
          </div>
          <table className="w-full text-sm">
            <thead className="bg-gray-50 border-b">
              <tr>
                <th className="text-left px-4 py-2.5 font-medium text-gray-500">Ejecutiva</th>
                <th className="text-right px-3 py-2.5 font-medium text-blue-500">Ab.</th>
                <th className="text-right px-3 py-2.5 font-medium" style={{ color: '#1B8A4B' }}>Gan.</th>
                <th className="text-right px-3 py-2.5 font-medium text-red-500">Perd.</th>
                <th className="text-right px-3 py-2.5 font-medium text-blue-400">$ Ab.</th>
                <th className="text-right px-3 py-2.5 font-medium" style={{ color: '#1B8A4B' }}>$ Gan.</th>
                <th className="text-right px-3 py-2.5 font-medium text-red-400">$ Perd.</th>
              </tr>
            </thead>
            <tbody>
              {profiles
                .map(p => {
                  const pqs = inRange.filter(q => q.vendedor_id === p.id)
                  const wonQ  = pqs.filter(q => q.status === 'won')
                  const lostQ = pqs.filter(q => q.status === 'lost')
                  // En single day: open es snapshot de todos los activos del ejecutivo
                  const openQ = isSingleDay
                    ? filtered.filter(q => q.vendedor_id === p.id && q.status === 'open')
                    : pqs.filter(q => q.status === 'open')
                  return {
                    name:      p.name,
                    open:      openQ.length,
                    won:       wonQ.length,
                    lost:      lostQ.length,
                    montoGan:  sum(wonQ),
                    montoPerd: sum(lostQ),
                    montoAb:   sum(openQ),
                    total:     pqs.length,
                  }
                })
                .filter(v => v.total > 0)
                .sort((a, b) => b.won - a.won || b.montoGan - a.montoGan)
                .map(e => (
                  <tr key={e.name} className="border-b last:border-0 hover:bg-gray-50">
                    <td className="px-4 py-2.5">
                      <div className="flex items-center gap-2">
                        <div className="w-6 h-6 rounded-full flex items-center justify-center text-white text-xs font-bold" style={{ background: '#1B8A4B' }}>
                          {e.name[0]}
                        </div>
                        <span className="text-sm font-medium text-gray-900">{e.name.split(' ')[0]}</span>
                      </div>
                    </td>
                    <td className="px-3 py-2.5 text-right text-blue-600">{e.open}</td>
                    <td className="px-3 py-2.5 text-right font-bold" style={{ color: '#1B8A4B' }}>{e.won}</td>
                    <td className="px-3 py-2.5 text-right text-red-500">{e.lost}</td>
                    <td className="px-3 py-2.5 text-right text-xs text-blue-500">
                      {e.montoAb > 0 ? formatCLP(e.montoAb) : '—'}
                    </td>
                    <td className="px-3 py-2.5 text-right text-xs font-medium" style={{ color: '#1B8A4B' }}>
                      {e.montoGan > 0 ? formatCLP(e.montoGan) : '—'}
                    </td>
                    <td className="px-3 py-2.5 text-right text-xs text-red-500">
                      {e.montoPerd > 0 ? formatCLP(e.montoPerd) : '—'}
                    </td>
                  </tr>
                ))}
              {profiles.every(p => !inRange.find(q => q.vendedor_id === p.id)) && (
                <tr>
                  <td colSpan={7} className="px-4 py-6 text-center text-gray-400 text-sm">
                    Sin actividad en el período
                  </td>
                </tr>
              )}
            </tbody>
          </table>
        </div>

      </div>

      {/* ── Por cliente ── */}
      {(() => {
        // Agrupar por RUT (identificador único); si no hay RUT, por client_id
        const map = new Map<string, {
          key: string; name: string; rut: string | null
          won: number; lost: number; open: number
          montoGan: number; montoPerd: number; montoAb: number
          qs: QuotationSummary[]
        }>()
        inRange.forEach(q => {
          const rut  = q.client_rut?.trim() || null
          const key  = rut ?? q.client_id ?? q.client_name ?? 'Sin cliente'
          const name = q.client_name ?? 'Sin cliente'
          if (!map.has(key)) map.set(key, { key, name, rut, won:0, lost:0, open:0, montoGan:0, montoPerd:0, montoAb:0, qs:[] })
          const e = map.get(key)!
          e.qs.push(q)
          if (q.status === 'won')  { e.won++;  e.montoGan  += Number(q.total ?? 0) }
          if (q.status === 'lost') { e.lost++; e.montoPerd += Number(q.total ?? 0) }
          if (q.status === 'open') { e.open++; e.montoAb   += Number(q.total ?? 0) }
        })
        const rows = [...map.values()].sort((a, b) => b.montoGan - a.montoGan || b.won - a.won)
        if (!rows.length) return null
        const best = rows[0]
        // Solo mostrar "Mejor cliente" si hay al menos un negocio ganado
        const hayGanados = best.won > 0
        return (
          <>
            {/* Mejor cliente del período — solo si hay ganados */}
            {hayGanados && (
              <div className="bg-gradient-to-r from-green-50 to-emerald-50 border border-green-200 rounded-xl p-5 flex flex-wrap items-center gap-4">
                <div className="flex-1 min-w-0">
                  <p className="text-xs text-green-600 uppercase tracking-wide font-medium mb-1">🏆 Mejor cliente — {rangeDescription}</p>
                  <p className="text-xl font-black text-gray-900 truncate">{best.name}</p>
                  <p className="text-sm text-gray-500 mt-0.5">{best.won} negocio{best.won !== 1 ? 's' : ''} ganado{best.won !== 1 ? 's' : ''}</p>
                </div>
                <div className="text-right">
                  <p className="text-3xl font-black" style={{ color: '#1B8A4B' }}>{formatCLP(best.montoGan)}</p>
                  <p className="text-xs text-gray-400 mt-0.5">monto ganado</p>
                </div>
              </div>
            )}

            {/* Tabla clientes */}
            <div className="bg-white rounded-xl border overflow-hidden">
              <div className="px-5 py-4 border-b">
                <h2 className="font-semibold text-gray-900">
                  Por cliente
                  <span className="text-xs text-gray-400 font-normal ml-2">({rangeDescription})</span>
                </h2>
              </div>
              <div className="overflow-x-auto">
                <table className="w-full text-sm">
                  <thead className="bg-gray-50 border-b">
                    <tr>
                      <th className="text-left px-4 py-2.5 font-medium text-gray-500">Cliente</th>
                      <th className="text-right px-3 py-2.5 font-medium text-blue-500">Ab.</th>
                      <th className="text-right px-3 py-2.5 font-medium" style={{ color: '#1B8A4B' }}>Gan.</th>
                      <th className="text-right px-3 py-2.5 font-medium text-red-500">Perd.</th>
                      <th className="text-right px-3 py-2.5 font-medium text-blue-400">$ Ab.</th>
                      <th className="text-right px-3 py-2.5 font-medium" style={{ color: '#1B8A4B' }}>$ Gan.</th>
                      <th className="text-right px-3 py-2.5 font-medium text-red-400">$ Perd.</th>
                    </tr>
                  </thead>
                  <tbody>
                    {rows.map(e => (
                      <tr key={e.key} className="border-b last:border-0 hover:bg-gray-50">
                        <td className="px-4 py-2.5 max-w-[200px]">
                          <p className="font-medium text-gray-900 truncate">{e.name}</p>
                          {e.rut
                            ? <p className="text-xs text-gray-400">{e.rut}</p>
                            : <p className="text-xs text-amber-500 font-medium">Sin RUT</p>
                          }
                        </td>
                        <td className="px-3 py-2.5 text-right text-blue-600">{e.open || '—'}</td>
                        <td className="px-3 py-2.5 text-right font-bold" style={{ color: '#1B8A4B' }}>{e.won || '—'}</td>
                        <td className="px-3 py-2.5 text-right text-red-500">{e.lost || '—'}</td>
                        <td className="px-3 py-2.5 text-right text-xs text-blue-500">{e.montoAb > 0 ? formatCLP(e.montoAb) : '—'}</td>
                        <td className="px-3 py-2.5 text-right text-xs font-medium" style={{ color: '#1B8A4B' }}>{e.montoGan > 0 ? formatCLP(e.montoGan) : '—'}</td>
                        <td className="px-3 py-2.5 text-right text-xs text-red-500">{e.montoPerd > 0 ? formatCLP(e.montoPerd) : '—'}</td>
                      </tr>
                    ))}
                  </tbody>
                </table>
              </div>
            </div>
          </>
        )
      })()}

      {/* ── Drill-down ── */}
      {drill && (
        <div className="bg-white rounded-xl border overflow-hidden">
          <div className="px-5 py-4 border-b flex items-center justify-between flex-wrap gap-2">
            <div className="flex items-center gap-3">
              <span className="w-3 h-3 rounded-full" style={{ background: statusColor[drill.status] }} />
              <h2 className="font-semibold text-gray-900">
                {statusLabel[drill.status]} — {drill.label}
              </h2>
              <span className="text-sm text-gray-400">
                {drill.qs.length} negocio{drill.qs.length !== 1 ? 's' : ''} · {formatCLP(sum(drill.qs))}
              </span>
            </div>
            <button onClick={() => setDrill(null)} className="text-gray-400 hover:text-gray-700 text-2xl leading-none">×</button>
          </div>
          <div className="overflow-x-auto">
            <table className="w-full text-sm">
              <thead className="bg-gray-50 border-b">
                <tr>
                  <th className="text-left px-4 py-2.5 font-medium text-gray-500">Cliente</th>
                  <th className="text-left px-4 py-2.5 font-medium text-gray-500">Ejecutiva</th>
                  <th className="text-right px-4 py-2.5 font-medium text-gray-500">Monto</th>
                  <th className="text-left px-4 py-2.5 font-medium text-gray-500">Fecha</th>
                </tr>
              </thead>
              <tbody>
                {drill.qs
                  .sort((a, b) => Number(b.total ?? 0) - Number(a.total ?? 0))
                  .map(q => (
                    <tr key={q.id} className="border-b last:border-0 hover:bg-gray-50">
                      <td className="px-4 py-2.5 font-medium text-gray-900">{q.client_name ?? '—'}</td>
                      <td className="px-4 py-2.5 text-gray-600">{q.vendedor_name ?? '—'}</td>
                      <td className="px-4 py-2.5 text-right font-medium">{formatCLP(Number(q.total ?? 0))}</td>
                      <td className="px-4 py-2.5 text-gray-500 text-xs">
                        {q.issue_date ? new Date(q.issue_date).toLocaleDateString('es-CL') : '—'}
                      </td>
                    </tr>
                  ))}
              </tbody>
              <tfoot className="bg-gray-50 border-t">
                <tr>
                  <td colSpan={2} className="px-4 py-2.5 font-semibold text-gray-700 text-sm">Total</td>
                  <td className="px-4 py-2.5 text-right font-black" style={{ color: statusColor[drill.status] }}>
                    {formatCLP(sum(drill.qs))}
                  </td>
                  <td />
                </tr>
              </tfoot>
            </table>
          </div>
        </div>
      )}

    </div>
  )
}
