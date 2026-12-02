'use client'

import { useState, useEffect, useRef } from 'react'
import { useRouter } from 'next/navigation'
import {
  Phone, Mail, MapPin, Users, Calendar, ChevronDown, ChevronUp,
  ExternalLink, Bot, Clock, AlertTriangle, Globe, Truck, UserCheck,
  CheckSquare, Square, X, FileText, Trash2,
} from 'lucide-react'
import { Button } from '@/components/ui/button'
import BotonLlamada from '@/components/prospectos/BotonLlamada'
import PanelChatWA from '@/components/leads/PanelChatWA'

type LeadEvent = {
  id: string
  lead_id: string
  type: 'status_change' | 'assigned' | 'created'
  from_status?: string | null
  to_status?: string | null
  user_name?: string | null
  note?: string | null
  created_at: string
}

type Lead = {
  id: string
  created_at?: string
  target_company?: string
  tipo_servicio?: string
  tipo_cliente?: string
  utm_source?: string
  empresa_nombre?: string
  empresa_rut?: string
  contacto_nombre?: string
  contacto_cargo?: string
  contacto_email?: string
  contacto_telefono?: string
  desde?: string
  hasta?: string
  fecha_inicio?: string
  service_hour?: string
  service_date_return?: string
  service_hour_return?: string
  service_vehicle?: string
  service_km?: number | string
  frecuencia?: string
  dias_semana?: string[]
  pasajeros_aprox?: string | number
  vehiculo_preferido?: string
  establecimiento_nombre?: string
  cantidad_alumnos?: number
  motivo_viaje?: string
  requiere_factura?: boolean
  factura_razon_social?: string
  factura_rut?: string
  observaciones?: string
  fecha_implementacion?: string
  status: string
  crm_notes?: string
  assigned_user_id?: string
  assigned_name?: string
  updated_by_name?: string
  updated_by_email?: string
  status_changed_at?: string
  profiles?: { name: string } | null
  events?: LeadEvent[]
  quotation_number?: string | null
  quotation_id?: string | null
  quotation_status?: string | null
  wa_conv_phone?: string | null
}

type Seller = { id: string; name: string }

const COMPANY_COLORS: Record<string, string> = {
  transccl:   '#1B8A4B',
  tks:        '#C8102E',
  trackingccl:'#0ea5e9',
}
const COMPANY_LABELS: Record<string, string> = {
  transccl:   'Transccl',
  tks:        'TKS',
  trackingccl:'TrackingCCL',
}
const TIPO_LABELS: Record<string, string> = {
  traslado_diario:    'Traslado Diario',
  traslado_educativo: 'Traslado Educativo',
  salida_educativa:   'Salida Educativa',
  viaje_especial:     'Viaje Especial',
  otro:               'Otro',
}
const CLIENTE_LABELS: Record<string, string> = {
  empresa: 'Empresa',
  natural: 'Persona Natural',
  colegio: 'Colegio',
}
const UTM_LABELS: Record<string, { label: string; color: string }> = {
  google:    { label: 'Google',    color: '#4285F4' },
  facebook:  { label: 'Facebook',  color: '#1877F2' },
  instagram: { label: 'Instagram', color: '#E1306C' },
  web:       { label: 'Web',       color: '#6b7280' },
  sofia:     { label: 'Sofía WA',  color: '#1B8A4B' },
  whatsapp:  { label: 'WhatsApp', color: '#25D366' },
}
const STATUS_STYLES: Record<string, { label: string; bg: string; color: string }> = {
  pendiente:   { label: 'Pendiente',   bg: '#fef9c3', color: '#854d0e' },
  en_revision: { label: 'En revisión', bg: '#dbeafe', color: '#1e40af' },
  convertido:  { label: 'Convertido',  bg: '#dcfce7', color: '#166534' },
  descartado:  { label: 'Descartado',  bg: '#f3f4f6', color: '#6b7280' },
}
const STATUS_OPTIONS = ['pendiente', 'en_revision', 'convertido', 'descartado']

function formatDate(d: string) {
  return new Date(d).toLocaleDateString('es-CL', {
    day: '2-digit', month: '2-digit', year: 'numeric', hour: '2-digit', minute: '2-digit',
  })
}

function formatShortDate(d: string) {
  // "2026-11-23" → "23/11/2026"
  const parts = d.split('-')
  if (parts.length === 3) return `${parts[2]}/${parts[1]}/${parts[0]}`
  return d
}

function formatHour(h: string) {
  // "14:30:00" → "14:30"
  return h?.slice(0, 5) ?? h
}

/** Tiempo transcurrido legible */
function elapsed(from: string, to?: string): string {
  const ms  = new Date(to ?? Date.now()).getTime() - new Date(from).getTime()
  const min = Math.floor(ms / 60000)
  if (min < 60)   return `${min} min`
  const hrs = Math.floor(min / 60)
  if (hrs < 24)   return `${hrs} h`
  const days = Math.floor(hrs / 24)
  return `${days} día${days !== 1 ? 's' : ''}`
}

/** Badge de tiempo en etapa actual */
function ElapsedBadge({ lead }: { lead: Lead }) {
  const ref  = lead.status_changed_at ?? lead.created_at
  if (!ref) return null
  const ms   = Date.now() - new Date(ref).getTime()
  const days = ms / 86400000
  const color = days < 1
    ? { bg: '#f0fdf4', text: '#166534' }
    : days < 3
    ? { bg: '#fefce8', text: '#854d0e' }
    : { bg: '#fef2f2', text: '#991b1b' }
  return (
    <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full whitespace-nowrap"
      style={{ background: color.bg, color: color.text }}>
      {elapsed(ref)} en {STATUS_STYLES[lead.status]?.label ?? lead.status}
    </span>
  )
}

/** Mini-timeline de eventos */
function LeadTimeline({ lead }: { lead: Lead }) {
  if (!lead.created_at) return null
  const events = lead.events ?? []
  const all = [
    { label: 'Ingresó', date: lead.created_at, detail: null },
    ...events.map(e => ({
      label: e.type === 'status_change'
        ? `→ ${STATUS_STYLES[e.to_status ?? '']?.label ?? e.to_status}`
        : e.type === 'assigned' && e.note
        ? `Asignado a ${e.note}`
        : 'Gestión',
      date: e.created_at,
      detail: e.user_name,
    })),
  ]
  return (
    <div className="mt-2 space-y-1">
      <p className="text-[10px] font-semibold uppercase tracking-wide text-gray-400 mb-1">Historial</p>
      {all.map((ev, i) => {
        const prev = i > 0 ? all[i - 1].date : null
        return (
          <div key={i} className="flex items-start gap-2 text-xs">
            <div className="flex flex-col items-center mt-0.5">
              <div className="w-1.5 h-1.5 rounded-full bg-gray-400 flex-shrink-0" />
              {i < all.length - 1 && <div className="w-px flex-1 bg-gray-200 my-0.5" style={{ minHeight: 10 }} />}
            </div>
            <div className="flex-1 pb-1">
              <span className="font-medium text-gray-700">{ev.label}</span>
              {ev.detail && <span className="text-gray-400"> · {ev.detail}</span>}
              <span className="text-gray-400 ml-2">
                {new Date(ev.date).toLocaleString('es-CL', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })}
              </span>
              {prev && (
                <span className="ml-2 text-[10px] rounded-full px-1.5 py-px"
                  style={{ background: '#f1f5f9', color: '#64748b' }}>
                  {elapsed(prev, ev.date)} después
                </span>
              )}
            </div>
          </div>
        )
      })}
    </div>
  )
}

/** Chips amarillos de campos críticos faltantes */
function MissingChips({ lead }: { lead: Lead }) {
  const isTraslado = lead.tipo_servicio === 'traslado_diario'
  const missing: string[] = []

  if (!isTraslado) {
    if (!lead.desde)           missing.push('Sin origen')
    if (!lead.hasta)           missing.push('Sin destino')
    if (!lead.fecha_inicio)    missing.push('Sin fecha')
    if (!lead.service_hour)    missing.push('Sin hora salida')
    if (!lead.pasajeros_aprox) missing.push('Sin pasajeros')
  } else {
    if (!lead.observaciones && !lead.empresa_nombre) missing.push('Sin descripción')
    if (!lead.fecha_implementacion) missing.push('Sin fecha impl.')
  }
  if (!lead.contacto_email && !lead.contacto_telefono) missing.push('Sin contacto')

  if (missing.length === 0) return null
  return (
    <div className="flex flex-wrap gap-1.5 mt-2">
      {missing.map(m => (
        <span key={m} className="flex items-center gap-1 text-[10px] font-semibold px-2 py-0.5 rounded-full"
          style={{ background: '#fff7ed', color: '#c2410c', border: '1px solid #fed7aa' }}>
          <AlertTriangle className="w-2.5 h-2.5" />{m}
        </span>
      ))}
    </div>
  )
}

function LeadCard({
  lead, sellers, isSelected, onToggleSelect,
}: {
  lead: Lead
  sellers: Seller[]
  isSelected: boolean
  onToggleSelect: (id: string) => void
}) {
  const [expanded, setExpanded] = useState(false)
  const [status, setStatus]     = useState(lead.status)
  const [assignedId, setAssignedId] = useState(lead.assigned_user_id ?? '')
  const [notes, setNotes]       = useState(lead.crm_notes ?? '')
  const [saving, setSaving]     = useState(false)
  const [startingAgent, setStartingAgent] = useState(false)
  const [deletingLead, setDeletingLead] = useState(false)
  const [deleting, setDeleting] = useState(false)
  const [waOpen, setWaOpen]     = useState(false)
  const [unreadCount, setUnreadCount] = useState(0)
  const lastOpenedAt = useRef<string | null>(null)
  const unreadPollRef = useRef<ReturnType<typeof setInterval> | null>(null)
  const convIdRef = useRef<string | null>(null)

  useEffect(() => {
    if (waOpen) {
      if (unreadPollRef.current) clearInterval(unreadPollRef.current)
      unreadPollRef.current = null
      setUnreadCount(0)
      lastOpenedAt.current = new Date().toISOString()
      return
    }
    if (!lastOpenedAt.current || !convIdRef.current) return
    const checkUnread = async () => {
      try {
        const r = await fetch(`/api/wa/conv?conv_id=${encodeURIComponent(convIdRef.current!)}`)
        const j = await r.json()
        const msgs = (j.data?.messages ?? []) as Array<{ direction: string; created_at: string }>
        const since = lastOpenedAt.current!
        const count = msgs.filter(m => m.direction === 'in' && m.created_at > since).length
        setUnreadCount(count)
      } catch {}
    }
    unreadPollRef.current = setInterval(checkUnread, 20000)
    return () => { if (unreadPollRef.current) clearInterval(unreadPollRef.current) }
  }, [waOpen])

  const [linkedQuotation, setLinkedQuotation] = useState<{ id: string; number: string; status?: string | null } | null>(
    lead.quotation_id && lead.quotation_number ? { id: lead.quotation_id, number: lead.quotation_number, status: lead.quotation_status } : null
  )
  const [linkInput, setLinkInput] = useState('')
  const [linking, setLinking]    = useState(false)
  const router = useRouter()

  const accent      = COMPANY_COLORS[lead.target_company ?? ''] ?? '#6b7280'
  const statusStyle = STATUS_STYLES[status] ?? STATUS_STYLES.pendiente
  const isTraslado  = lead.tipo_servicio === 'traslado_diario'
  const utmInfo     = UTM_LABELS[lead.utm_source ?? '']

  async function handleStartAgent() {
    setStartingAgent(true)
    try {
      const res = await fetch('/api/ai/conversations', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          lead_id: lead.id,
          channel: 'crm',
          priority: 'medium',
          subject: lead.empresa_nombre ?? lead.contacto_nombre ?? 'Lead',
        }),
      })
      const data = await res.json()
      if (data?.id) router.push(`/agente/conversaciones/${data.id}`)
    } finally {
      setStartingAgent(false)
    }
  }

  async function save() {
    setSaving(true)
    await fetch(`/api/lead-requests/${lead.id}`, {
      method: 'PATCH',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ status, assigned_user_id: assignedId || null, crm_notes: notes }),
    })
    setSaving(false)
    router.refresh()
  }

  async function deleteLeadAndReturnToWa() {
    if (!confirm('¿Eliminar este lead y devolver el contacto a la cola WA?')) return
    setDeletingLead(true)
    try {
      await fetch('https://www.transccl.cl/crm-api.php?action=leads_delete', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'include',
        body: JSON.stringify({ lead_id: lead.id }),
      })
      router.refresh()
    } finally {
      setDeletingLead(false)
    }
  }

  async function handleDelete() {
    if (!confirm('¿Eliminar esta consulta? Esta acción no se puede deshacer.')) return
    setDeleting(true)
    try {
      await fetch(`/api/lead-requests/${lead.id}`, { method: 'DELETE' })
      router.refresh()
    } finally {
      setDeleting(false)
    }
  }

  async function linkQuotation() {
    if (!linkInput.trim()) return
    setLinking(true)
    try {
      const res = await fetch('/api/lead-requests/link-quotation', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ lead_id: lead.id, quotation_number: linkInput.trim() }),
      })
      const data = await res.json()
      if (!res.ok) { alert(data.error ?? 'Error al vincular'); return }
      setLinkedQuotation({ id: data.quotation_id, number: data.quotation_number, status: data.quotation_status ?? null })
      setLinkInput('')
    } finally {
      setLinking(false)
    }
  }

  return (
    <div className={`bg-white rounded-xl border overflow-hidden transition-all ${isSelected ? 'ring-2 ring-blue-500' : ''}`}>
      <div className="h-1" style={{ background: accent }} />

      <div className="p-4 space-y-3">
        {/* ── Fila header ── */}
        <div className="flex items-start justify-between gap-3">
          <div className="flex flex-wrap items-center gap-1.5">
            {/* Checkbox de selección */}
            <button
              onClick={e => { e.stopPropagation(); onToggleSelect(lead.id) }}
              className="flex-shrink-0 text-gray-300 hover:text-blue-500 transition-colors mr-0.5"
              aria-label={isSelected ? 'Deseleccionar' : 'Seleccionar'}
            >
              {isSelected
                ? <CheckSquare className="w-4 h-4 text-blue-500" />
                : <Square className="w-4 h-4" />}
            </button>
            <span className="text-xs font-bold px-2 py-0.5 rounded-full text-white" style={{ background: accent }}>
              {COMPANY_LABELS[lead.target_company ?? '']}
            </span>
            <span className="text-xs px-2 py-0.5 rounded-full font-medium" style={statusStyle}>
              {statusStyle.label}
            </span>
            {linkedQuotation && (
              <>
                <a href={`/cotizaciones/${linkedQuotation.id}/editar`} target="_blank"
                  className="text-xs px-2 py-0.5 rounded-full font-bold flex items-center gap-1 hover:opacity-80"
                  style={{ background: '#dcfce7', color: '#166534', border: '1px solid #86efac' }}
                  onClick={e => e.stopPropagation()}>
                  <FileText className="w-3 h-3" />#{linkedQuotation.number}
                </a>
                {linkedQuotation.status === 'won' && (
                  <span className="text-xs px-2 py-0.5 rounded-full font-semibold" style={{ background: '#dcfce7', color: '#166534' }}>Ganada</span>
                )}
                {linkedQuotation.status === 'open' && (
                  <span className="text-xs px-2 py-0.5 rounded-full font-semibold" style={{ background: '#dbeafe', color: '#1e40af' }}>Abierta</span>
                )}
                {linkedQuotation.status === 'lost' && (
                  <span className="text-xs px-2 py-0.5 rounded-full font-semibold" style={{ background: '#f3f4f6', color: '#6b7280' }}>Perdida</span>
                )}
              </>
            )}
            {lead.tipo_servicio && (
              <span className="text-xs px-2 py-0.5 rounded-full font-medium"
                style={{ background: '#f0fdf4', color: '#166534', border: '1px solid #bbf7d0' }}>
                {TIPO_LABELS[lead.tipo_servicio] ?? lead.tipo_servicio}
              </span>
            )}
            {lead.tipo_cliente && (
              <span className="text-xs px-2 py-0.5 rounded-full"
                style={{ background: '#f8fafc', color: '#475569', border: '1px solid #e2e8f0' }}>
                {CLIENTE_LABELS[lead.tipo_cliente] ?? lead.tipo_cliente}
              </span>
            )}
            {utmInfo && (
              <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full text-white flex items-center gap-1"
                style={{ background: utmInfo.color }}>
                <Globe className="w-2.5 h-2.5" />{utmInfo.label}
              </span>
            )}
            <ElapsedBadge lead={lead} />
          </div>
          <div className="text-right flex-shrink-0 space-y-1">
            <p className="text-xs text-gray-400 whitespace-nowrap">
              {lead.created_at ? formatDate(lead.created_at) : ''}
            </p>
            {lead.assigned_name && (
              <span className="inline-flex items-center gap-1 text-xs font-medium px-2 py-0.5 rounded-full"
                style={{ background: '#f0fdf4', color: '#166534', border: '1px solid #bbf7d0' }}>
                <UserCheck className="w-3 h-3" />{lead.assigned_name}
              </span>
            )}
            {lead.updated_by_name && (
              <p className="text-[10px] text-gray-400 leading-tight">
                Editado por {lead.updated_by_name}
                {lead.status_changed_at && (
                  <span className="ml-1">· {formatDate(lead.status_changed_at)}</span>
                )}
              </p>
            )}
          </div>
        </div>

        {/* ── Empresa / Nombre ── */}
        <div>
          <p className="font-bold text-gray-900 text-base leading-tight">
            {lead.empresa_nombre || lead.contacto_nombre}
          </p>
          {lead.empresa_rut && <p className="text-xs text-gray-400 mt-0.5">RUT: {lead.empresa_rut}</p>}
        </div>

        {/* ── Contacto ── */}
        <div className="flex flex-wrap gap-x-4 gap-y-1 text-sm">
          {lead.contacto_nombre && lead.empresa_nombre && (
            <span className="flex items-center gap-1 text-gray-700">
              <Users className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
              <strong>{lead.contacto_nombre}</strong>
              {lead.contacto_cargo && <span className="text-gray-400">· {lead.contacto_cargo}</span>}
            </span>
          )}
          {lead.contacto_email && (
            <a href={`mailto:${lead.contacto_email}`}
              className="flex items-center gap-1 text-blue-600 hover:underline">
              <Mail className="w-3.5 h-3.5 flex-shrink-0" />{lead.contacto_email}
            </a>
          )}
          {lead.contacto_telefono && (
            <span className="flex items-center gap-1.5">
              <BotonLlamada
                phoneNumber={lead.contacto_telefono}
                contactName={lead.contacto_nombre ?? lead.contacto_telefono}
                leadId={lead.id}
              />
              <div className="relative">
                <button
                  onClick={() => { lastOpenedAt.current = new Date().toISOString(); setUnreadCount(0); setWaOpen(true) }}
                  title={`WhatsApp a ${lead.contacto_nombre ?? lead.contacto_telefono}`}
                  className="w-8 h-8 flex items-center justify-center rounded border border-gray-200 hover:bg-green-50 hover:border-green-400 transition-all"
                >
                  <svg viewBox="0 0 24 24" className="w-4 h-4 fill-[#25D366]" xmlns="http://www.w3.org/2000/svg">
                    <path d="M17.472 14.382c-.297-.149-1.758-.867-2.03-.967-.273-.099-.471-.148-.67.15-.197.297-.767.966-.94 1.164-.173.199-.347.223-.644.075-.297-.15-1.255-.463-2.39-1.475-.883-.788-1.48-1.761-1.653-2.059-.173-.297-.018-.458.13-.606.134-.133.298-.347.446-.52.149-.174.198-.298.298-.497.099-.198.05-.371-.025-.52-.075-.149-.669-1.612-.916-2.207-.242-.579-.487-.5-.669-.51-.173-.008-.371-.01-.57-.01-.198 0-.52.074-.792.372-.272.297-1.04 1.016-1.04 2.479 0 1.462 1.065 2.875 1.213 3.074.149.198 2.096 3.2 5.077 4.487.709.306 1.262.489 1.694.625.712.227 1.36.195 1.871.118.571-.085 1.758-.719 2.006-1.413.248-.694.248-1.289.173-1.413-.074-.124-.272-.198-.57-.347m-5.421 7.403h-.004a9.87 9.87 0 01-5.031-1.378l-.361-.214-3.741.982.998-3.648-.235-.374a9.86 9.86 0 01-1.51-5.26c.001-5.45 4.436-9.884 9.888-9.884 2.64 0 5.122 1.03 6.988 2.898a9.825 9.825 0 012.893 6.994c-.003 5.45-4.437 9.884-9.885 9.884m8.413-18.297A11.815 11.815 0 0012.05 0C5.495 0 .16 5.335.157 11.892c0 2.096.547 4.142 1.588 5.945L.057 24l6.305-1.654a11.882 11.882 0 005.683 1.448h.005c6.554 0 11.89-5.335 11.893-11.893a11.821 11.821 0 00-3.48-8.413z"/>
                  </svg>
                </button>
                {unreadCount > 0 && (
                  <span className="absolute -top-1.5 -right-1.5 min-w-[18px] h-[18px] bg-red-500 text-white text-[10px] font-bold rounded-full flex items-center justify-center px-0.5 leading-none pointer-events-none">
                    {unreadCount > 9 ? '9+' : unreadCount}
                  </span>
                )}
              </div>
              <span className="text-sm text-green-700">{lead.contacto_telefono}</span>
              {waOpen && (
                <PanelChatWA
                  phone={lead.contacto_telefono}
                  contactName={lead.contacto_nombre ?? lead.contacto_telefono}
                  onClose={() => setWaOpen(false)}
                  onConvLoaded={(id) => { convIdRef.current = id }}
                />
              )}
            </span>
          )}
        </div>

        {/* ── Caja de servicio (siempre visible) ── */}
        <div className="rounded-lg border p-3 space-y-2 text-sm"
          style={{ background: '#f8fafc', borderColor: '#e2e8f0' }}>

          {!isTraslado ? (
            <>
              {/* Ruta */}
              {(lead.desde || lead.hasta) && (
                <div className="flex items-start gap-2 text-gray-700">
                  <MapPin className="w-3.5 h-3.5 mt-0.5 text-gray-400 flex-shrink-0" />
                  <span>
                    <span className="font-medium">{lead.desde || '—'}</span>
                    {lead.hasta && (
                      <> → <span className="font-medium">{lead.hasta}</span></>
                    )}
                    {lead.service_km && (
                      <span className="ml-1.5 text-xs text-gray-400">({Number(lead.service_km).toFixed(0)} km)</span>
                    )}
                  </span>
                </div>
              )}

              {/* Fecha + hora salida / retorno */}
              <div className="flex flex-wrap gap-x-4 gap-y-1 text-gray-600">
                <span className="flex items-center gap-1">
                  <Calendar className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  {lead.fecha_inicio
                    ? <strong>{formatShortDate(lead.fecha_inicio)}</strong>
                    : <span className="text-gray-400 italic">Sin fecha</span>}
                </span>
                <span className="flex items-center gap-1">
                  <Clock className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  {lead.service_hour
                    ? <strong>{formatHour(lead.service_hour)}</strong>
                    : <span className="text-gray-400 italic">Sin hora salida</span>}
                </span>
                {lead.service_date_return && lead.service_date_return !== lead.fecha_inicio ? (
                  <>
                    <span className="text-gray-400">↩</span>
                    <span className="flex items-center gap-1">
                      <Calendar className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                      <strong>{formatShortDate(lead.service_date_return)}</strong>
                    </span>
                    {lead.service_hour_return && (
                      <span className="flex items-center gap-1">
                        <Clock className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                        <strong>{formatHour(lead.service_hour_return)}</strong>
                      </span>
                    )}
                  </>
                ) : lead.service_date_return === lead.fecha_inicio ? (
                  <span className="text-xs font-medium self-center"
                    style={{ color: '#1B8A4B', background: '#f0fdf4', padding: '1px 8px', borderRadius: 20 }}>
                    Por el día
                  </span>
                ) : (
                  <span className="text-xs text-gray-400 italic self-center">Solo ida</span>
                )}
              </div>

              {/* Pasajeros + vehículo */}
              <div className="flex flex-wrap gap-x-4 gap-y-1 text-gray-600">
                <span className="flex items-center gap-1">
                  <Users className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  {lead.pasajeros_aprox
                    ? <><strong>{lead.pasajeros_aprox}</strong> pasajeros</>
                    : <span className="text-gray-400 italic">Sin pasajeros</span>}
                </span>
                <span className="flex items-center gap-1">
                  <Truck className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  {lead.service_vehicle || lead.vehiculo_preferido
                    ? <strong>{lead.service_vehicle || lead.vehiculo_preferido}</strong>
                    : <span className="text-gray-400 italic">Vehículo no definido</span>}
                </span>
              </div>
            </>
          ) : (
            /* Traslado diario */
            <>
              {lead.fecha_implementacion && (
                <div className="flex items-center gap-2 text-gray-700">
                  <Calendar className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  <span>Implementación: <strong>{formatShortDate(lead.fecha_implementacion)}</strong></span>
                </div>
              )}
              {(lead.desde || lead.hasta) && (
                <div className="flex items-start gap-2 text-gray-700">
                  <MapPin className="w-3.5 h-3.5 mt-0.5 text-gray-400 flex-shrink-0" />
                  <span>
                    <span className="font-medium">{lead.desde || '—'}</span>
                    {lead.hasta && <> → <span className="font-medium">{lead.hasta}</span></>}
                  </span>
                </div>
              )}
              {lead.frecuencia && (
                <div className="flex items-center gap-2 text-gray-600 text-xs">
                  <Clock className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  {lead.frecuencia}
                  {lead.dias_semana?.length ? ` · ${lead.dias_semana.join(', ')}` : ''}
                </div>
              )}
            </>
          )}

          {/* Observaciones del cliente (siempre visible) */}
          {lead.observaciones && (
            <div className="pt-1 border-t" style={{ borderColor: '#e2e8f0' }}>
              <p className="text-xs text-gray-400 mb-0.5">Dice el cliente:</p>
              <p className="text-sm text-gray-700 leading-snug">{lead.observaciones}</p>
            </div>
          )}
        </div>

        {/* Chips de campos faltantes */}
        <MissingChips lead={lead} />

        {/* Toggle gestión interna */}
        <button
          onClick={() => setExpanded(!expanded)}
          className="flex items-center gap-1 text-xs text-gray-400 hover:text-gray-600"
        >
          {expanded ? <ChevronUp className="w-3.5 h-3.5" /> : <ChevronDown className="w-3.5 h-3.5" />}
          {expanded ? 'Ocultar gestión interna' : 'Gestión interna'}
        </button>
      </div>

      {/* Panel gestión interna */}
      {expanded && (
        <div className="border-t px-4 pb-4 pt-4 space-y-3 bg-gray-50">
          {/* Datos extra (factura, establecimiento, etc.) */}
          {(lead.establecimiento_nombre || lead.cantidad_alumnos || lead.motivo_viaje || lead.requiere_factura) && (
            <div className="grid grid-cols-2 gap-3 text-sm mb-1">
              {lead.establecimiento_nombre && (
                <div><span className="text-gray-400 text-xs">Establecimiento</span><p className="font-medium">{lead.establecimiento_nombre}</p></div>
              )}
              {lead.cantidad_alumnos && (
                <div><span className="text-gray-400 text-xs">Alumnos</span><p className="font-medium">{lead.cantidad_alumnos}</p></div>
              )}
              {lead.motivo_viaje && (
                <div><span className="text-gray-400 text-xs">Motivo</span><p className="font-medium">{lead.motivo_viaje}</p></div>
              )}
              {lead.requiere_factura && (
                <div><span className="text-gray-400 text-xs">Factura</span><p className="font-medium">{lead.factura_razon_social} · {lead.factura_rut}</p></div>
              )}
            </div>
          )}

          <p className="text-xs font-semibold text-gray-500 uppercase tracking-wide">Gestión interna</p>
          <div className="grid grid-cols-2 gap-3">
            <div>
              <label className="text-xs text-gray-400 block mb-1">Estado</label>
              <select className="w-full border rounded-lg px-2.5 py-1.5 text-sm bg-white"
                value={status} onChange={e => setStatus(e.target.value)}>
                {STATUS_OPTIONS.map(s => <option key={s} value={s}>{STATUS_STYLES[s].label}</option>)}
              </select>
            </div>
            <div>
              <label className="text-xs text-gray-400 block mb-1">Asignar vendedor</label>
              <select className="w-full border rounded-lg px-2.5 py-1.5 text-sm bg-white"
                value={assignedId} onChange={e => setAssignedId(e.target.value)}>
                <option value="">Sin asignar</option>
                {sellers.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
              </select>
            </div>
          </div>
          <div>
            <label className="text-xs text-gray-400 block mb-1">Notas internas</label>
            <textarea className="w-full border rounded-lg px-2.5 py-1.5 text-sm bg-white resize-none"
              rows={2} value={notes} onChange={e => setNotes(e.target.value)}
              placeholder="Comentarios internos sobre este lead..." />
          </div>
          <div className="flex gap-2">
            <Button size="sm" onClick={save} disabled={saving}
              style={{ background: accent }} className="text-white">
              {saving ? 'Guardando...' : 'Guardar'}
            </Button>
            <a href={`/cotizaciones/nueva?lead_id=${lead.id}`} target="_blank">
              <Button size="sm" variant="outline">
                <ExternalLink className="w-3.5 h-3.5 mr-1.5" />Crear cotización
              </Button>
            </a>
            <Button size="sm" variant="outline" onClick={handleStartAgent} disabled={startingAgent}
              style={{ borderColor: '#BBF7D0', color: '#1B8A4B' }}>
              <Bot className="w-3.5 h-3.5 mr-1.5" />
              {startingAgent ? 'Iniciando…' : 'Agente IA'}
            </Button>
            {lead.wa_conv_phone && (
              <Button size="sm" variant="outline" onClick={deleteLeadAndReturnToWa} disabled={deletingLead}
                style={{ borderColor: '#fca5a5', color: '#dc2626' }}>
                <X className="w-3.5 h-3.5 mr-1.5" />
                {deletingLead ? 'Eliminando…' : 'Devolver a WA'}
              </Button>
            )}
            <Button size="sm" variant="outline" onClick={handleDelete} disabled={deleting}
              style={{ borderColor: '#fca5a5', color: '#dc2626' }}>
              <Trash2 className="w-3.5 h-3.5 mr-1.5" />
              {deleting ? 'Eliminando…' : 'Eliminar'}
            </Button>
          </div>
          {status === 'convertido' && !linkedQuotation && (
            <div className="rounded-lg border p-3 space-y-2" style={{ background: '#f0fdf4', borderColor: '#86efac' }}>
              <p className="text-xs font-semibold text-green-800">Vincular cotización existente</p>
              <div className="flex gap-2">
                <input
                  type="text"
                  className="flex-1 border rounded-lg px-2.5 py-1.5 text-sm bg-white"
                  placeholder="Número de cotización (ej: 47406)"
                  value={linkInput}
                  onChange={e => setLinkInput(e.target.value)}
                  onKeyDown={e => e.key === 'Enter' && linkQuotation()}
                />
                <Button size="sm" onClick={linkQuotation} disabled={linking || !linkInput.trim()}
                  style={{ background: '#1B8A4B' }} className="text-white">
                  {linking ? '...' : 'Vincular'}
                </Button>
              </div>
            </div>
          )}
          <div className="pt-2 border-t" style={{ borderColor: '#e5e7eb' }}>
            <LeadTimeline lead={lead} />
          </div>
        </div>
      )}
    </div>
  )
}

export default function LeadRequestsPanel({
  leads, sellers,
}: {
  leads: Lead[]
  sellers: Seller[]
}) {
  const router = useRouter()
  const [filterStatus,   setFilterStatus]   = useState('pendiente')
  const [filterCompany,  setFilterCompany]  = useState('')
  const [filterEjecutivo, setFilterEjecutivo] = useState('')
  const [selectedIds, setSelectedIds] = useState<Set<string>>(new Set())
  const [bulkStatus, setBulkStatus]   = useState('')
  const [bulkExec,   setBulkExec]     = useState('')
  const [bulkSaving, setBulkSaving]   = useState(false)
  const [sortAsc,    setSortAsc]      = useState(false)

  function toggleSelect(id: string) {
    setSelectedIds(prev => {
      const next = new Set(prev)
      next.has(id) ? next.delete(id) : next.add(id)
      return next
    })
  }

  function toggleSelectAll(filteredLeads: Lead[]) {
    if (selectedIds.size === filteredLeads.length) {
      setSelectedIds(new Set())
    } else {
      setSelectedIds(new Set(filteredLeads.map(l => l.id)))
    }
  }

  function clearSelection() {
    setSelectedIds(new Set())
    setBulkStatus('')
    setBulkExec('')
  }

  async function applyBulk() {
    if (!bulkStatus && !bulkExec) return
    setBulkSaving(true)
    const patch: Record<string, string | null> = {}
    if (bulkStatus) patch.status = bulkStatus
    if (bulkExec)   patch.assigned_user_id = bulkExec
    await Promise.all(
      Array.from(selectedIds).map(id =>
        fetch(`/api/lead-requests/${id}`, {
          method: 'PATCH',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify(patch),
        })
      )
    )
    setBulkSaving(false)
    clearSelection()
    router.refresh()
  }

  const baseFiltered = leads.filter(l =>
    (filterCompany   === '' || l.target_company === filterCompany) &&
    (filterEjecutivo === '' || l.assigned_user_id === filterEjecutivo)
  )

  const countByStatus: Record<string, number> = {
    '':           baseFiltered.length,
    pendiente:    baseFiltered.filter(l => l.status === 'pendiente').length,
    en_revision:  baseFiltered.filter(l => l.status === 'en_revision').length,
    convertido:   baseFiltered.filter(l => l.status === 'convertido').length,
    descartado:   baseFiltered.filter(l => l.status === 'descartado').length,
  }

  // Ejecutivos que tienen al menos 1 lead asignado (con nombre disponible)
  const ejecutivosConLeads = sellers.filter(s =>
    leads.some(l => l.assigned_user_id === s.id)
  )

  // Etapas del pipeline — sin "Todos" mezclado; "Ver todo" al final
  const STAGE_TABS = [
    'pendiente', 'en_revision', 'convertido', 'descartado',
  ] as const

  const filtered = baseFiltered
    .filter(l => filterStatus === '' || l.status === filterStatus)
    .sort((a, b) => {
      const diff = new Date(a.created_at ?? 0).getTime() - new Date(b.created_at ?? 0).getTime()
      return sortAsc ? diff : -diff
    })

  return (
    <div className="space-y-4">
      {/* Filtro por ejecutivo — fila superior */}
      {ejecutivosConLeads.length > 0 && (
        <div className="flex gap-2 flex-wrap items-center">
          <span className="text-xs text-gray-400 font-medium">Ejecutivo:</span>
          <button
            onClick={() => setFilterEjecutivo('')}
            className="px-3 py-1 rounded-full text-xs font-medium border transition-all"
            style={filterEjecutivo === ''
              ? { background: '#1B8A4B', color: 'white', borderColor: '#1B8A4B' }
              : { background: 'white', color: '#6b7280', borderColor: '#e5e7eb' }}
          >
            Todos
          </button>
          {ejecutivosConLeads.map(s => {
            const count = leads.filter(l => l.assigned_user_id === s.id).length
            const isActive = filterEjecutivo === s.id
            const firstName = s.name.split(' ')[0]
            return (
              <button key={s.id}
                onClick={() => setFilterEjecutivo(isActive ? '' : s.id)}
                className="px-3 py-1 rounded-full text-xs font-medium border transition-all"
                style={isActive
                  ? { background: '#1e40af', color: 'white', borderColor: '#1e40af' }
                  : { background: '#eff6ff', color: '#1e40af', borderColor: '#bfdbfe' }}
              >
                {firstName}
                <span className={`ml-1.5 text-xs rounded-full px-1.5 ${
                  isActive ? 'bg-white/25 text-white' : 'bg-blue-100 text-blue-600'
                }`}>{count}</span>
              </button>
            )
          })}
        </div>
      )}

      {/* Filtros — pipeline por etapa */}
      <div className="flex gap-2 flex-wrap items-center">
        {STAGE_TABS.map(s => {
          const count = countByStatus[s] ?? 0
          const isActive = filterStatus === s
          return (
            <button key={s} onClick={() => setFilterStatus(s)}
              className="px-3 py-1.5 rounded-lg text-sm font-medium border transition-all"
              style={isActive
                ? { background: '#1B8A4B', color: 'white', borderColor: '#1B8A4B' }
                : { background: 'white', color: '#6b7280', borderColor: '#e5e7eb' }}
            >
              {STATUS_STYLES[s].label}
              <span className={`ml-1.5 text-xs rounded-full px-1.5 ${
                isActive
                  ? 'bg-white/25 text-white'
                  : s === 'pendiente' && count > 0
                    ? 'bg-red-500 text-white'
                    : 'bg-gray-100 text-gray-500'
              }`}>{count}</span>
            </button>
          )
        })}
        {/* Ver todo — separado para que no confunda el pipeline */}
        <button onClick={() => setFilterStatus('')}
          className="px-3 py-1.5 rounded-lg text-xs font-medium border transition-all"
          style={filterStatus === ''
            ? { background: '#374151', color: 'white', borderColor: '#374151' }
            : { background: 'white', color: '#9ca3af', borderColor: '#e5e7eb' }}
        >
          Ver todo
          <span className={`ml-1.5 text-xs rounded-full px-1.5 ${
            filterStatus === '' ? 'bg-white/20 text-white' : 'bg-gray-100 text-gray-400'
          }`}>{countByStatus['']}</span>
        </button>
        <div className="ml-auto flex gap-2 items-center">
          <button
            onClick={() => setSortAsc(v => !v)}
            title={sortAsc ? 'Más antiguos primero' : 'Más recientes primero'}
            className="px-2.5 py-1.5 rounded-lg text-xs font-medium border transition-all flex items-center gap-1"
            style={{ background: 'white', color: '#6b7280', borderColor: '#e5e7eb' }}
          >
            {sortAsc ? '↑ Más antiguos' : '↓ Más recientes'}
          </button>
          {(['', 'transccl', 'tks', 'trackingccl'] as const).map(c => (
            <button key={c} onClick={() => setFilterCompany(c)}
              className="px-3 py-1.5 rounded-lg text-xs font-medium border transition-all"
              style={filterCompany === c
                ? { background: COMPANY_COLORS[c] ?? '#374151', color: 'white', borderColor: COMPANY_COLORS[c] ?? '#374151' }
                : { background: 'white', color: '#6b7280', borderColor: '#e5e7eb' }}
            >
              {c === '' ? 'Todas' : COMPANY_LABELS[c]}
            </button>
          ))}
        </div>
      </div>

      {/* ── Barra de acciones bulk (aparece al seleccionar) ── */}
      {selectedIds.size > 0 && (
        <div className="flex flex-wrap items-center gap-2 px-4 py-3 rounded-xl border-2 border-blue-300 bg-blue-50 sticky top-2 z-10">
          <span className="text-sm font-semibold text-blue-700">
            {selectedIds.size} seleccionada{selectedIds.size !== 1 ? 's' : ''}
          </span>
          <div className="flex items-center gap-2 flex-1 flex-wrap">
            <select
              value={bulkStatus}
              onChange={e => setBulkStatus(e.target.value)}
              className="border rounded-lg px-2.5 py-1.5 text-sm bg-white"
            >
              <option value="">Mover a etapa...</option>
              {STATUS_OPTIONS.map(s => (
                <option key={s} value={s}>{STATUS_STYLES[s].label}</option>
              ))}
            </select>
            <select
              value={bulkExec}
              onChange={e => setBulkExec(e.target.value)}
              className="border rounded-lg px-2.5 py-1.5 text-sm bg-white"
            >
              <option value="">Asignar ejecutivo...</option>
              {sellers.map(s => <option key={s.id} value={s.id}>{s.name}</option>)}
            </select>
            <button
              onClick={applyBulk}
              disabled={bulkSaving || (!bulkStatus && !bulkExec)}
              className="px-4 py-1.5 rounded-lg text-sm font-semibold text-white transition-all disabled:opacity-40"
              style={{ background: '#1B8A4B' }}
            >
              {bulkSaving ? 'Aplicando...' : 'Aplicar'}
            </button>
          </div>
          <button onClick={clearSelection} className="ml-auto text-blue-400 hover:text-blue-700">
            <X className="w-4 h-4" />
          </button>
        </div>
      )}

      {/* Lista */}
      {filtered.length === 0 ? (
        <div className="text-center py-16 text-gray-400">
          <p className="text-lg font-medium">
            {filterStatus === 'pendiente' ? '¡Todo al día!' : 'Sin solicitudes en este estado'}
          </p>
          <p className="text-sm mt-1">
            {filterStatus === 'pendiente'
              ? 'No hay solicitudes pendientes por atender.'
              : 'Sin registros en esta etapa.'}
          </p>
        </div>
      ) : (
        <div className="space-y-3">
          {/* Select all */}
          <div className="flex items-center gap-2 px-1">
            <button
              onClick={() => toggleSelectAll(filtered)}
              className="flex items-center gap-1.5 text-xs text-gray-400 hover:text-blue-600 transition-colors"
            >
              {selectedIds.size === filtered.length && filtered.length > 0
                ? <CheckSquare className="w-3.5 h-3.5 text-blue-500" />
                : <Square className="w-3.5 h-3.5" />}
              {selectedIds.size === filtered.length && filtered.length > 0
                ? 'Deseleccionar todas'
                : `Seleccionar todas (${filtered.length})`}
            </button>
          </div>
          {filtered.map(lead => (
            <LeadCard
              key={lead.id}
              lead={lead}
              sellers={sellers}
              isSelected={selectedIds.has(lead.id)}
              onToggleSelect={toggleSelect}
            />
          ))}
        </div>
      )}
    </div>
  )
}
