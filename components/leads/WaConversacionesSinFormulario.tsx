'use client'

import { useState, useEffect, useRef } from 'react'
import { Phone, MapPin, Users, Calendar, Clock, MessageCircle, Timer, UserCheck, ArrowRightCircle, X, PhoneCall, Mic, Trash2, CheckSquare, Square } from 'lucide-react'
import { useRouter } from 'next/navigation'
import BotonLlamada from '@/components/prospectos/BotonLlamada'
import PanelChatWA from '@/components/leads/PanelChatWA'
import type { WaSolicitud, UserSession } from '@/lib/api'

const CRM_API = 'https://www.transccl.cl/crm-api.php'

type WaMsg = { body: string; direction: 'in' | 'out'; sender_type: string; sender_name: string | null; created_at: string }
type CallRow = { id: string; called_at: string; duration_sec: number | null; recording_url: string | null; direction: string; executive_name: string | null }

function classifyCall(sec: number | null) {
  if (!sec || sec <= 0) return { label: 'Sin respuesta', color: '#9ca3af' }
  if (sec >= 91)        return { label: 'Con intención',  color: '#16a34a' }
  if (sec >= 46)        return { label: 'Contactada',     color: '#3b82f6' }
  if (sec >= 31)        return { label: 'Fría',           color: '#f97316' }
  return                       { label: 'Sin respuesta',  color: '#9ca3af' }
}

function formatDuration(sec: number | null) {
  if (!sec) return null
  return `${Math.floor(sec / 60)}:${String(sec % 60).padStart(2, '0')}`
}

function formatHour(dt: string) {
  return new Date(dt).toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit' })
}

/** Popup con últimos mensajes WA */
function WaMsgPreview({ convId, contactName }: { convId: string; contactName: string }) {
  const [msgs, setMsgs]       = useState<WaMsg[] | null>(null)
  const [visible, setVisible] = useState(false)
  const [loading, setLoading] = useState(false)
  const timerRef = useRef<ReturnType<typeof setTimeout> | null>(null)

  async function fetchMsgs() {
    if (msgs !== null) return
    setLoading(true)
    try {
      const r = await fetch(`${CRM_API}?action=wa_messages_preview&conv_id=${encodeURIComponent(convId)}`, {
        credentials: 'include',
      })
      const data = await r.json()
      setMsgs(data.data ?? [])
    } catch { setMsgs([]) }
    setLoading(false)
  }

  function onEnter() {
    timerRef.current = setTimeout(() => { setVisible(true); fetchMsgs() }, 300)
  }
  function onLeave() {
    if (timerRef.current) clearTimeout(timerRef.current)
    setVisible(false)
  }

  return (
    <div className="relative inline-block" onMouseEnter={onEnter} onMouseLeave={onLeave}>
      <a
        href={`/bandeja?exec=todos&conv=${convId}`}
        className="flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-lg text-white transition-opacity hover:opacity-90"
        style={{ background: '#25D366' }}
      >
        <MessageCircle className="w-3.5 h-3.5" />
        Abrir conversación
      </a>

      {visible && (
        <div className="absolute z-50 bottom-full mb-2 left-0 w-72 rounded-xl shadow-xl border overflow-hidden"
          style={{ background: '#fff', borderColor: '#e5e7eb' }}>
          <div className="px-3 py-2 text-xs font-bold flex items-center gap-1.5"
            style={{ background: '#f0fdf4', color: '#166534', borderBottom: '1px solid #bbf7d0' }}>
            <MessageCircle className="w-3 h-3" />
            Última conversación — {contactName}
          </div>
          <div className="p-2 space-y-1.5 max-h-56 overflow-y-auto">
            {loading && <p className="text-xs text-gray-400 text-center py-3">Cargando…</p>}
            {!loading && msgs?.length === 0 && <p className="text-xs text-gray-400 text-center py-3">Sin mensajes</p>}
            {msgs?.map((m, i) => (
              <div key={i} className={`flex gap-1.5 ${m.direction === 'out' ? 'flex-row-reverse' : ''}`}>
                <span className={`text-[10px] font-bold flex-shrink-0 ${m.direction === 'out' ? 'text-green-600' : 'text-blue-600'}`}>
                  {m.direction === 'out' ? (m.sender_name?.split(' ')[0] ?? 'Sofía') : '👤'}
                </span>
                <div className={`text-[11px] leading-snug px-2 py-1 rounded-lg max-w-[85%] break-words ${
                  m.direction === 'out' ? 'bg-green-50 text-green-900' : 'bg-gray-100 text-gray-800'
                }`}>
                  {m.body?.slice(0, 120)}{(m.body?.length ?? 0) > 120 ? '…' : ''}
                </div>
              </div>
            ))}
          </div>
          <div className="px-3 py-1.5 text-[10px] text-gray-400 text-right"
            style={{ borderTop: '1px solid #f3f4f6' }}>
            Haz clic para ver todo →
          </div>
        </div>
      )}
    </div>
  )
}

/** Historial de llamadas para un número */
function CallHistory({ phone }: { phone: string }) {
  const [calls, setCalls] = useState<CallRow[] | null>(null)

  useEffect(() => {
    if (!phone) return
    fetch(`${CRM_API}?action=calls_by_phone&phone=${encodeURIComponent(phone)}`, { credentials: 'include' })
      .then(r => r.json())
      .then(d => setCalls(d.data ?? []))
      .catch(() => setCalls([]))
  }, [phone])

  if (!calls || calls.length === 0) return null

  return (
    <div className="border-t pt-2 mt-1 space-y-1" style={{ borderColor: '#f3f4f6' }}>
      <p className="text-[10px] font-bold text-gray-400 uppercase tracking-wide flex items-center gap-1">
        <PhoneCall className="w-3 h-3" />Llamadas ({calls.length})
      </p>
      {calls.map(c => {
        const cat = classifyCall(c.duration_sec)
        const dur = formatDuration(c.duration_sec)
        return (
          <div key={c.id} className="flex items-center gap-2 text-xs flex-wrap">
            <span className="font-medium text-gray-700">{c.executive_name?.split(' ')[0] ?? '—'}</span>
            <span className="text-gray-400">{formatHour(c.called_at)}</span>
            {dur && <span className="font-mono text-gray-600">{dur}</span>}
            <span className="text-[10px] font-semibold px-1.5 py-0.5 rounded-full" style={{ background: cat.color + '20', color: cat.color }}>
              {cat.label}
            </span>
            {c.recording_url && (
              <a href={c.recording_url} target="_blank" rel="noreferrer"
                className="flex items-center gap-0.5 text-[10px] text-blue-600 hover:underline">
                <Mic className="w-2.5 h-2.5" />grabación
              </a>
            )}
          </div>
        )
      })}
    </div>
  )
}

function formatDate(d: string) {
  return new Date(d).toLocaleDateString('es-CL', {
    day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit',
  })
}

/** Cronómetro en vivo con lógica de ventana 24h WhatsApp */
function WaCronometro({ desde }: { desde: string }) {
  const [elapsed, setElapsed] = useState(0)

  useEffect(() => {
    const base = new Date(desde).getTime()
    const tick = () => setElapsed(Math.floor((Date.now() - base) / 1000))
    tick()
    const id = setInterval(tick, 1000)
    return () => clearInterval(id)
  }, [desde])

  const h = Math.floor(elapsed / 3600)
  const m = Math.floor((elapsed % 3600) / 60)
  const s = elapsed % 60

  const pad = (n: number) => String(n).padStart(2, '0')

  // Colores por ventana: <12h verde, 12-20h amarillo, 20-24h naranja, >24h rojo (ventana cerrada)
  const hours = elapsed / 3600
  const { bg, color, label } = hours < 12
    ? { bg: '#f0fdf4', color: '#166534', label: 'En ventana' }
    : hours < 20
    ? { bg: '#fefce8', color: '#854d0e', label: 'Próximo a vencer' }
    : hours < 24
    ? { bg: '#fff7ed', color: '#c2410c', label: 'Vence pronto' }
    : { bg: '#fef2f2', color: '#991b1b', label: 'Ventana cerrada' }

  return (
    <span
      className="flex items-center gap-1.5 text-xs font-mono font-semibold px-2.5 py-1 rounded-full"
      style={{ background: bg, color }}
      title={`Última actividad: ${formatDate(desde)}`}
    >
      <Timer className="w-3 h-3 flex-shrink-0" />
      {h > 0 ? `${h}h ` : ''}{pad(m)}m {pad(s)}s
      <span className="font-sans font-medium text-[10px] opacity-80">· {label}</span>
    </span>
  )
}

function formatShortDate(d: string) {
  const parts = d.split('-')
  if (parts.length === 3) return `${parts[2]}/${parts[1]}/${parts[0]}`
  return d
}

/** Advertencia roja cuando la ventana de 24h está cerrada */
function VentanaCerradaWarning({ desde, convId, contactName }: { desde: string; convId: string; contactName: string }) {
  const [elapsed, setElapsed] = useState(0)
  const [sending, setSending] = useState(false)
  const [sent, setSent] = useState(false)
  const [sendError, setSendError] = useState('')

  useEffect(() => {
    const base = new Date(desde).getTime()
    const tick = () => setElapsed(Math.floor((Date.now() - base) / 1000))
    tick()
    const id = setInterval(tick, 10000)
    return () => clearInterval(id)
  }, [desde])

  const hours = elapsed / 3600
  if (hours < 24) return null

  const extraHours = Math.floor(hours - 24)
  const extraMins  = Math.floor(((hours - 24) % 1) * 60)

  async function handleSendTemplate() {
    setSending(true)
    setSendError('')
    try {
      const r = await fetch('/api/whatsapp/cloud/send-template', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ conv_id: convId }),
      })
      const data = await r.json()
      if (r.ok && data?.data?.message_id) {
        setSent(true)
      } else {
        setSendError(data?.error || data?.data?.error || 'Error al enviar')
      }
    } catch {
      setSendError('Error de red')
    } finally {
      setSending(false)
    }
  }

  if (sent) {
    return (
      <div className="rounded-lg border p-3" style={{ background: '#f0fdf4', borderColor: '#86efac' }}>
        <p className="text-xs font-bold" style={{ color: '#166534' }}>
          ✅ Plantilla de reactivación enviada a {contactName}. Cuando responda, la conversación se activará.
        </p>
      </div>
    )
  }

  return (
    <div className="rounded-lg border p-3 space-y-2"
      style={{ background: '#fef2f2', borderColor: '#fca5a5' }}>
      <div className="flex items-start gap-2">
        <span className="text-lg flex-shrink-0">🔴</span>
        <div className="flex-1 min-w-0">
          <p className="text-xs font-bold" style={{ color: '#991b1b' }}>
            Ventana WhatsApp cerrada
          </p>
          <p className="text-xs mt-0.5" style={{ color: '#b91c1c' }}>
            Hace {extraHours > 0 ? `${extraHours}h ` : ''}{extraMins}m que venció la ventana de 24h.
            Para retomar contacto debes enviar la plantilla <strong>ccl_reactivacion_formulario</strong>.
          </p>
        </div>
      </div>
      {sendError && (
        <p className="text-xs font-medium" style={{ color: '#dc2626' }}>⚠️ {sendError}</p>
      )}
      <button
        onClick={handleSendTemplate}
        disabled={sending}
        className="flex items-center justify-center gap-1.5 w-full text-xs font-bold py-2 rounded-lg text-white transition-opacity hover:opacity-90 disabled:opacity-60"
        style={{ background: '#dc2626' }}
      >
        <MessageCircle className="w-3.5 h-3.5" />
        {sending ? 'Enviando…' : 'Enviar mensaje de reactivación'}
      </button>
    </div>
  )
}

async function promoteToLead(convId: string): Promise<{ lead_id?: string; error?: string }> {
  try {
    const r = await fetch('/api/crm', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ action: 'wa_promote_to_lead', conv_id: convId }),
    })
    if (r.ok) return r.json()
    try { const d = await r.json(); return { error: d.error ?? 'Error del servidor' } } catch { return { error: 'Error del servidor' } }
  } catch { return { error: 'Error de red' } }
}

async function assignConv(convId: string, assignedTo: string | null): Promise<{ ok: boolean; error?: string }> {
  try {
    const r = await fetch('/api/whatsapp/cloud/assign', {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ conv_id: convId, assigned_to: assignedTo }),
    })
    return r.ok ? { ok: true } : { ok: false, error: 'Error del servidor' }
  } catch { return { ok: false, error: 'Error de red' } }
}

function WaConvCard({ conv, sellers, onPromoted, onAssigned, onDeleted, isSelected, onToggleSelect }: {
  conv: WaSolicitud
  sellers: UserSession[]
  onPromoted: (id: string) => void
  onAssigned: (id: string, userId: string | null, userName: string | null) => void
  onDeleted: (id: string) => void
  isSelected: boolean
  onToggleSelect: (id: string) => void
}) {
  const [expanded, setExpanded] = useState(false)
  const [promoting, setPromoting] = useState(false)
  const [promoteError, setPromoteError] = useState('')
  const [assigning, setAssigning] = useState(false)
  const [assignError, setAssignError] = useState('')
  const [deleting, setDeleting] = useState(false)
  const [waOpen, setWaOpen] = useState(false)
  const [unreadCount, setUnreadCount] = useState(0)
  const lastOpenedAt = useRef<string | null>(null)
  const unreadPollRef = useRef<ReturnType<typeof setInterval> | null>(null)
  const router = useRouter()

  useEffect(() => {
    if (waOpen) {
      if (unreadPollRef.current) clearInterval(unreadPollRef.current)
      unreadPollRef.current = null
      setUnreadCount(0)
      lastOpenedAt.current = new Date().toISOString()
      return
    }
    if (!lastOpenedAt.current) return
    const checkUnread = async () => {
      try {
        const r = await fetch(`/api/wa/conv?conv_id=${encodeURIComponent(conv.id)}`)
        const j = await r.json()
        const msgs = (j.data?.messages ?? []) as Array<{ direction: string; created_at: string }>
        const since = lastOpenedAt.current!
        const count = msgs.filter(m => m.direction === 'in' && m.created_at > since).length
        setUnreadCount(count)
      } catch {}
    }
    unreadPollRef.current = setInterval(checkUnread, 20000)
    return () => { if (unreadPollRef.current) clearInterval(unreadPollRef.current) }
  }, [waOpen, conv.id])

  const hasData = conv.service_origin || conv.service_destination || conv.service_date || conv.service_passengers
  const phone = conv.contact_phone || conv.phone

  async function handlePromote() {
    setPromoting(true)
    setPromoteError('')
    const res = await promoteToLead(conv.id)
    if (res.lead_id) {
      onPromoted(conv.id)
      router.refresh()
    } else {
      setPromoteError(res.error || 'Error desconocido')
      setPromoting(false)
    }
  }

  async function handleDelete() {
    if (!confirm('¿Eliminar esta conversación WA? Esta acción no se puede deshacer.')) return
    setDeleting(true)
    try {
      await fetch(`/api/wa/conv/${encodeURIComponent(conv.id)}`, { method: 'DELETE' })
      onDeleted(conv.id)
    } finally {
      setDeleting(false)
    }
  }

  async function handleAssign(e: React.ChangeEvent<HTMLSelectElement>) {
    const userId = e.target.value || null
    const seller = sellers.find(s => s.id === userId)
    setAssigning(true)
    setAssignError('')
    const res = await assignConv(conv.id, userId)
    if (res.ok) {
      onAssigned(conv.id, userId, seller?.name ?? null)
    } else {
      setAssignError(res.error || 'Error al asignar')
    }
    setAssigning(false)
  }

  return (
    <div className={`bg-white rounded-xl border overflow-hidden transition-all ${isSelected ? 'ring-2 ring-red-400' : ''}`}>
      <div className="h-1" style={{ background: '#25D366' }} />
      <div className="p-4 space-y-3">

        {/* Header */}
        <div className="flex items-start justify-between gap-3">
          <div className="flex flex-wrap items-center gap-1.5">
            <button
              onClick={e => { e.stopPropagation(); onToggleSelect(conv.id) }}
              className="flex-shrink-0 text-gray-300 hover:text-red-400 transition-colors mr-0.5"
              aria-label={isSelected ? 'Deseleccionar' : 'Seleccionar'}
            >
              {isSelected
                ? <CheckSquare className="w-4 h-4 text-red-400" />
                : <Square className="w-4 h-4" />}
            </button>
            <span className="text-[10px] font-bold px-2 py-0.5 rounded-full text-white flex items-center gap-1"
              style={{ background: '#25D366' }}>
              <MessageCircle className="w-2.5 h-2.5" />WhatsApp
            </span>
            <span className="text-[10px] font-semibold px-2 py-0.5 rounded-full"
              style={{ background: '#fff7ed', color: '#c2410c', border: '1px solid #fed7aa' }}>
              Sin formulario
            </span>
            {conv.client_type && (
              <span className="text-xs px-2 py-0.5 rounded-full"
                style={{ background: '#f8fafc', color: '#475569', border: '1px solid #e2e8f0' }}>
                {conv.client_type === 'empresa' ? 'Empresa' : conv.client_type === 'natural' ? 'Persona Natural' : conv.client_type}
              </span>
            )}
            {conv.bot_active === 0 && conv.handoff_requested_at
              ? <span className="text-[10px] font-bold px-2 py-0.5 rounded-full"
                  style={{ background: '#eff6ff', color: '#1e40af', border: '1px solid #bfdbfe' }}>
                  👤 Ejecutiva activa
                </span>
              : <span className="text-[10px] font-bold px-2 py-0.5 rounded-full"
                  style={{ background: '#f0fdf4', color: '#166534', border: '1px solid #bbf7d0' }}>
                  🤖 Sofía activa
                </span>
            }
          </div>
          <div className="flex-shrink-0">
            <select
              value={conv.assigned_name ? (sellers.find(s => s.name === conv.assigned_name)?.id ?? '') : ''}
              onChange={handleAssign}
              disabled={assigning}
              className="text-xs border rounded-lg px-2 py-1 transition-colors disabled:opacity-50"
              style={{ color: conv.assigned_name ? '#374151' : '#9ca3af', borderColor: '#e5e7eb', background: conv.assigned_name ? '#f9fafb' : '#fff7ed' }}
            >
              <option value="">Sin asignar</option>
              {sellers.map(s => (
                <option key={s.id} value={s.id}>{s.name.split(' ')[0]}</option>
              ))}
            </select>
          </div>
        </div>

        {/* Cronómetro ventana 24h */}
        <WaCronometro desde={conv.last_msg_at || conv.created_at} />

        {/* Nombre + empresa + teléfono + email + RUT */}
        <div className="space-y-0.5">
          <p className="font-bold text-gray-900 text-base leading-tight">
            {conv.contact_name || conv.phone}
          </p>
          {conv.company_name && (
            <p className="text-xs font-semibold text-gray-500">{conv.company_name}
              {conv.contact_rut && <span className="font-normal text-gray-400 ml-2">RUT {conv.contact_rut}</span>}
            </p>
          )}
          {!conv.company_name && conv.contact_rut && (
            <p className="text-xs text-gray-400">RUT {conv.contact_rut}</p>
          )}
          <div className="flex flex-wrap gap-x-3 gap-y-0.5">
            {conv.contact_name && (
              <a href={`tel:${phone}`}
                className="flex items-center gap-1 text-sm text-green-700 hover:underline">
                <Phone className="w-3.5 h-3.5 flex-shrink-0" />{phone}
              </a>
            )}
            {conv.contact_email && (
              <a href={`mailto:${conv.contact_email}`}
                className="text-xs text-blue-600 hover:underline truncate max-w-[180px]">
                {conv.contact_email}
              </a>
            )}
          </div>
        </div>

        {/* Datos bot (si existen) */}
        {hasData ? (
          <div className="rounded-lg border p-3 space-y-2 text-sm"
            style={{ background: '#f8fafc', borderColor: '#e2e8f0' }}>
            {(conv.service_origin || conv.service_destination) && (
              <div className="flex items-start gap-2 text-gray-700">
                <MapPin className="w-3.5 h-3.5 mt-0.5 text-gray-400 flex-shrink-0" />
                <span>
                  <span className="font-medium">{conv.service_origin || '—'}</span>
                  {conv.service_destination && (
                    <> → <span className="font-medium">{conv.service_destination}</span></>
                  )}
                </span>
              </div>
            )}
            <div className="flex flex-wrap gap-x-4 gap-y-1 text-gray-600">
              {conv.service_date && (
                <span className="flex items-center gap-1">
                  <Calendar className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  <strong>{formatShortDate(conv.service_date)}</strong>
                </span>
              )}
              {conv.service_hour && (
                <span className="flex items-center gap-1">
                  <Clock className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  <strong>{conv.service_hour.slice(0, 5)}</strong>
                </span>
              )}
              {conv.service_passengers && (
                <span className="flex items-center gap-1">
                  <Users className="w-3.5 h-3.5 text-gray-400 flex-shrink-0" />
                  <strong>{conv.service_passengers}</strong> pax
                </span>
              )}
              {conv.service_vehicle && (
                <span className="text-xs font-semibold px-2 py-0.5 rounded-full"
                  style={{ background: '#f0f9ff', color: '#0369a1', border: '1px solid #bae6fd' }}>
                  {conv.service_vehicle}
                </span>
              )}
              {conv.service_type && (
                <span className="text-xs px-2 py-0.5 rounded-full"
                  style={{ background: '#faf5ff', color: '#7e22ce', border: '1px solid #e9d5ff' }}>
                  {conv.service_type}
                </span>
              )}
            </div>
          </div>
        ) : (
          <p className="text-xs text-gray-400 italic">
            Sin datos de servicio — el bot no recopiló información aún.
          </p>
        )}

        {/* Advertencia ventana cerrada */}
        <VentanaCerradaWarning desde={conv.last_msg_at || conv.created_at} convId={conv.id} contactName={conv.contact_name || conv.phone} />

        {/* Error asignación */}
        {assignError && (
          <p className="text-xs font-medium flex items-center gap-1" style={{ color: '#dc2626' }}>
            <X className="w-3 h-3" />{assignError}
          </p>
        )}

        {/* Acciones */}
        <div className="flex items-center gap-3 flex-wrap">
          {phone && (
            <BotonLlamada phoneNumber={phone} contactName={conv.contact_name || phone} />
          )}
          {phone && (
            <div className="relative">
              <button
                onClick={() => { lastOpenedAt.current = new Date().toISOString(); setUnreadCount(0); setWaOpen(true) }}
                title={`Chat WA con ${conv.contact_name || phone}`}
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
          )}
          <WaMsgPreview convId={conv.id} contactName={conv.contact_name || conv.phone} />
          {waOpen && phone && (
            <PanelChatWA
              phone={phone}
              contactName={conv.contact_name || phone}
              convId={conv.id}
              onClose={() => setWaOpen(false)}
            />
          )}
          <button
            onClick={handlePromote}
            disabled={promoting}
            className="flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-lg border transition-colors disabled:opacity-50"
            style={{ background: '#eff6ff', color: '#1e40af', borderColor: '#bfdbfe' }}
            title="Crear solicitud formal en el pipeline para asignar ejecutivo"
          >
            <ArrowRightCircle className="w-3.5 h-3.5" />
            {promoting ? 'Moviendo…' : 'Mover al pipeline'}
          </button>
          <button
            onClick={handleDelete}
            disabled={deleting}
            className="flex items-center gap-1.5 text-xs font-semibold px-3 py-1.5 rounded-lg border transition-colors disabled:opacity-50"
            style={{ background: '#fff', color: '#dc2626', borderColor: '#fca5a5' }}
            title="Eliminar esta conversación"
          >
            <Trash2 className="w-3.5 h-3.5" />
            {deleting ? 'Eliminando…' : 'Eliminar'}
          </button>
        </div>

        {promoteError && (
          <p className="text-xs font-medium flex items-center gap-1" style={{ color: '#dc2626' }}>
            <X className="w-3 h-3" />{promoteError}
          </p>
        )}

        {/* Historial de llamadas */}
        {phone && <CallHistory phone={phone} />}
      </div>
    </div>
  )
}

type WaSubTab = 'espera' | 'pipeline' | 'todos'

const MONTH_NAMES = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic']

export default function WaConversacionesSinFormulario({ convs, sellers }: { convs: WaSolicitud[]; sellers: UserSession[] }) {
  const [filterEjecutivo, setFilterEjecutivo] = useState('')
  const [filterYear,    setFilterYear]    = useState('')
  const [filterMonth,   setFilterMonth]   = useState('')
  const [filterDay,     setFilterDay]     = useState('')
  const [filterSinFecha, setFilterSinFecha] = useState(false)
  const [subTab, setSubTab]   = useState<WaSubTab>('espera')
  const [showTodos, setShowTodos] = useState(false)
  const [promotedIds, setPromotedIds]   = useState<Map<string, string>>(new Map())
  const [assignOverrides, setAssignOverrides] = useState<Map<string, { userId: string | null; name: string | null }>>(new Map())
  const [deletedIds, setDeletedIds]     = useState<Set<string>>(new Set())
  const [selectedIds, setSelectedIds]   = useState<Set<string>>(new Set())
  const [bulkDeleting, setBulkDeleting] = useState(false)

  function handlePromoted(id: string) {
    setPromotedIds(prev => new Map([...prev, [id, 'promoted']]))
  }

  function handleAssigned(id: string, userId: string | null, userName: string | null) {
    setAssignOverrides(prev => new Map([...prev, [id, { userId, name: userName }]]))
  }

  function handleDeleted(id: string) {
    setDeletedIds(prev => new Set([...prev, id]))
    setSelectedIds(prev => { const s = new Set(prev); s.delete(id); return s })
  }

  function toggleSelect(id: string) {
    setSelectedIds(prev => {
      const s = new Set(prev)
      s.has(id) ? s.delete(id) : s.add(id)
      return s
    })
  }

  function toggleSelectAll(list: WaSolicitud[]) {
    if (selectedIds.size === list.length && list.length > 0) {
      setSelectedIds(new Set())
    } else {
      setSelectedIds(new Set(list.map(c => c.id)))
    }
  }

  async function handleBulkDelete() {
    const count = selectedIds.size
    if (!confirm(`¿Eliminar ${count} conversación${count !== 1 ? 'es' : ''}? Esta acción no se puede deshacer.`)) return
    setBulkDeleting(true)
    try {
      await Promise.all(
        Array.from(selectedIds).map(id =>
          fetch(`/api/wa/conv/${encodeURIComponent(id)}`, { method: 'DELETE' })
        )
      )
      setDeletedIds(prev => new Set([...prev, ...selectedIds]))
      setSelectedIds(new Set())
    } finally {
      setBulkDeleting(false)
    }
  }

  // Enriquecer convs con cambios locales
  const enriched = convs.filter(c => !deletedIds.has(c.id)).map(c => {
    const override = assignOverrides.get(c.id)
    return {
      ...c,
      has_lead: (Number(c.has_lead) === 1 || promotedIds.has(c.id)) ? 1 : 0,
      assigned_name: override !== undefined ? override.name : c.assigned_name,
    } as WaSolicitud
  })

  const sinLead = enriched.filter(c => Number(c.has_lead) !== 1)
  const conLead = enriched.filter(c => Number(c.has_lead) === 1)

  const baseList = subTab === 'espera' ? sinLead : subTab === 'pipeline' ? conLead : enriched

  // Opciones de fecha en cascada (solo service_date)
  const datesInBase = baseList.map(c => c.service_date).filter(Boolean) as string[]
  const availableYears  = Array.from(new Set(datesInBase.map(d => d.slice(0, 4)))).sort()
  const availableMonths = Array.from(new Set(
    datesInBase.filter(d => !filterYear  || d.startsWith(filterYear)).map(d => d.slice(5, 7))
  )).sort()
  const availableDays   = Array.from(new Set(
    datesInBase
      .filter(d => (!filterYear  || d.startsWith(filterYear))
                && (!filterMonth || d.slice(5, 7) === filterMonth))
      .map(d => d.slice(8, 10))
  )).sort()

  function clearDateFilters() { setFilterYear(''); setFilterMonth(''); setFilterDay(''); setFilterSinFecha(false) }

  // Ejecutivos únicos
  const ejecutivosConConvs = Array.from(
    new Map(
      baseList.filter(c => c.assigned_name).map(c => [c.assigned_name!, c.assigned_name!])
    ).entries()
  ).map(([name]) => name).sort()
  const sinAsignarCount = baseList.filter(c => !c.assigned_name).length

  const filtered = baseList
    .filter(c => {
      if (filterEjecutivo === 'sin_asignar') { if (c.assigned_name) return false }
      else if (filterEjecutivo && c.assigned_name !== filterEjecutivo) return false
      const sd = c.service_date ?? ''
      if (filterSinFecha) { if (sd) return false }
      else {
        if (filterYear  && sd.slice(0, 4) !== filterYear)  return false
        if (filterMonth && sd.slice(5, 7) !== filterMonth)  return false
        if (filterDay   && sd.slice(8, 10) !== filterDay)   return false
      }
      return true
    })
    .sort((a, b) => new Date(b.last_msg_at || b.created_at).getTime() - new Date(a.last_msg_at || a.created_at).getTime())

  function SubTabBtn({ value, label, count, color }: { value: WaSubTab; label: string; count: number; color: string }) {
    const active = subTab === value
    return (
      <button
        onClick={() => { setSubTab(value); setFilterEjecutivo(''); clearDateFilters(); setSelectedIds(new Set()) }}
        className="flex items-center gap-1.5 px-3 py-1.5 rounded-lg text-sm font-semibold transition-all border"
        style={active
          ? { background: color, color: 'white', borderColor: color }
          : { background: 'transparent', color: '#6b7280', borderColor: '#e5e7eb' }}
      >
        {label}
        <span className="text-[11px] font-bold px-1.5 py-0.5 rounded-full leading-none"
          style={active ? { background: 'rgba(255,255,255,0.3)', color: 'white' } : { background: '#f3f4f6', color: '#374151' }}>
          {count}
        </span>
      </button>
    )
  }

  return (
    <div className="space-y-3">
      {/* Sub-tabs */}
      <div className="flex items-center gap-2 flex-wrap">
        <SubTabBtn value="espera" label="Espera de datos" count={sinLead.length} color="#25D366" />
        <SubTabBtn value="pipeline" label="Movidos al pipeline" count={conLead.length} color="#1e40af" />
        <button
          onClick={() => { setShowTodos(v => !v); if (!showTodos) setSubTab('todos'); else setSubTab('espera') }}
          className="text-xs font-medium px-2.5 py-1.5 rounded-lg border transition-colors ml-auto"
          style={{ color: '#9ca3af', borderColor: '#e5e7eb', background: 'transparent' }}
        >
          Ver todo {enriched.length}
        </button>
      </div>

      {/* Filtro por fecha de servicio: año / mes / día */}
      {availableYears.length > 0 && (
        <div className="flex gap-2 flex-wrap items-center">
          <span className="text-xs text-gray-400 font-medium flex items-center gap-1 flex-shrink-0">
            <Calendar className="w-3.5 h-3.5" />Fecha servicio:
          </span>
          {/* Año */}
          <select
            value={filterYear}
            onChange={e => { setFilterYear(e.target.value); setFilterMonth(''); setFilterDay('') }}
            disabled={filterSinFecha}
            className="text-xs border rounded-lg px-2.5 py-1.5 bg-white font-medium disabled:opacity-40"
            style={{ borderColor: filterYear ? '#7c3aed' : '#e5e7eb', color: filterYear ? '#7c3aed' : '#6b7280' }}
          >
            <option value="">Año</option>
            {availableYears.map(y => <option key={y} value={y}>{y}</option>)}
          </select>
          {/* Mes */}
          <select
            value={filterMonth}
            onChange={e => { setFilterMonth(e.target.value); setFilterDay('') }}
            disabled={filterSinFecha}
            className="text-xs border rounded-lg px-2.5 py-1.5 bg-white font-medium disabled:opacity-40"
            style={{ borderColor: filterMonth ? '#7c3aed' : '#e5e7eb', color: filterMonth ? '#7c3aed' : '#6b7280' }}
          >
            <option value="">Mes</option>
            {availableMonths.map(m => (
              <option key={m} value={m}>{MONTH_NAMES[parseInt(m) - 1]}</option>
            ))}
          </select>
          {/* Día */}
          <select
            value={filterDay}
            onChange={e => setFilterDay(e.target.value)}
            disabled={filterSinFecha}
            className="text-xs border rounded-lg px-2.5 py-1.5 bg-white font-medium disabled:opacity-40"
            style={{ borderColor: filterDay ? '#7c3aed' : '#e5e7eb', color: filterDay ? '#7c3aed' : '#6b7280' }}
          >
            <option value="">Día</option>
            {availableDays.map(d => <option key={d} value={d}>{parseInt(d)}</option>)}
          </select>
          {/* Sin fecha */}
          <button
            onClick={() => { setFilterSinFecha(v => !v); setFilterYear(''); setFilterMonth(''); setFilterDay('') }}
            className="text-xs font-semibold px-2.5 py-1.5 rounded-lg border transition-colors"
            style={filterSinFecha
              ? { background: '#374151', color: 'white', borderColor: '#374151' }
              : { background: '#f9fafb', color: '#6b7280', borderColor: '#e5e7eb' }}
          >
            Sin fecha
            <span className="ml-1 opacity-70">{baseList.filter(c => !c.service_date).length}</span>
          </button>
          {/* Limpiar si hay algo activo */}
          {(filterYear || filterMonth || filterDay || filterSinFecha) && (
            <button
              onClick={clearDateFilters}
              className="text-xs flex items-center gap-1 px-2 py-1.5 rounded-lg border transition-colors"
              style={{ color: '#7c3aed', borderColor: '#e9d5ff', background: '#faf5ff' }}
            >
              <X className="w-3 h-3" />Limpiar
            </button>
          )}
        </div>
      )}

      {/* Filtro por ejecutivo */}
      {ejecutivosConConvs.length > 1 && (
        <div className="flex gap-2 flex-wrap items-center pb-1">
          <span className="text-xs text-gray-400 font-medium flex items-center gap-1">
            <UserCheck className="w-3.5 h-3.5" />Ejecutivo:
          </span>
          <button
            onClick={() => setFilterEjecutivo('')}
            className="text-xs font-semibold px-2.5 py-1 rounded-full border transition-colors"
            style={filterEjecutivo === ''
              ? { background: '#374151', color: 'white', borderColor: '#374151' }
              : { background: '#f9fafb', color: '#6b7280', borderColor: '#e5e7eb' }}
          >
            Todos <span className="ml-1 opacity-80">{baseList.length}</span>
          </button>
          {ejecutivosConConvs.map(name => {
            const count = baseList.filter(c => c.assigned_name === name).length
            const isActive = filterEjecutivo === name
            const firstName = name.split(' ')[0]
            return (
              <button key={name}
                onClick={() => setFilterEjecutivo(isActive ? '' : name)}
                className="text-xs font-semibold px-2.5 py-1 rounded-full border transition-colors"
                style={isActive
                  ? { background: '#374151', color: 'white', borderColor: '#374151' }
                  : { background: '#f9fafb', color: '#6b7280', borderColor: '#e5e7eb' }}
              >
                {firstName} <span className="opacity-80">{count}</span>
              </button>
            )
          })}
          {sinAsignarCount > 0 && (
            <button
              onClick={() => setFilterEjecutivo(filterEjecutivo === 'sin_asignar' ? '' : 'sin_asignar')}
              className="text-xs font-semibold px-2.5 py-1 rounded-full border transition-colors"
              style={filterEjecutivo === 'sin_asignar'
                ? { background: '#6b7280', color: 'white', borderColor: '#6b7280' }
                : { background: '#f9fafb', color: '#9ca3af', borderColor: '#e5e7eb' }}
            >
              Sin asignar <span className="opacity-80">{sinAsignarCount}</span>
            </button>
          )}
        </div>
      )}

      {/* Barra selección + eliminar en lote */}
      {selectedIds.size > 0 && (
        <div className="flex items-center gap-3 px-4 py-3 rounded-xl border-2 sticky top-2 z-10"
          style={{ background: '#fff1f2', borderColor: '#fca5a5' }}>
          <span className="text-sm font-semibold" style={{ color: '#dc2626' }}>
            {selectedIds.size} seleccionada{selectedIds.size !== 1 ? 's' : ''}
          </span>
          <button
            onClick={handleBulkDelete}
            disabled={bulkDeleting}
            className="flex items-center gap-1.5 px-4 py-1.5 rounded-lg text-sm font-bold text-white transition-opacity disabled:opacity-50"
            style={{ background: '#dc2626' }}
          >
            <Trash2 className="w-3.5 h-3.5" />
            {bulkDeleting ? 'Eliminando…' : `Eliminar ${selectedIds.size}`}
          </button>
          <button onClick={() => setSelectedIds(new Set())} className="ml-auto" style={{ color: '#dc2626' }}>
            <X className="w-4 h-4" />
          </button>
        </div>
      )}

      {filtered.length === 0 ? (
        <div className="text-center py-16 text-gray-400">
          <p className="text-lg font-medium">
            {subTab === 'espera' ? 'Sin conversaciones en espera de datos' :
             subTab === 'pipeline' ? 'Ninguna conversación movida al pipeline aún' :
             'Sin conversaciones WA'}
          </p>
        </div>
      ) : (
        <div className="space-y-3">
          {/* Seleccionar todas */}
          <div className="flex items-center gap-2 px-1">
            <button
              onClick={() => toggleSelectAll(filtered)}
              className="flex items-center gap-1.5 text-xs text-gray-400 hover:text-red-500 transition-colors"
            >
              {selectedIds.size === filtered.length && filtered.length > 0
                ? <CheckSquare className="w-3.5 h-3.5 text-red-400" />
                : <Square className="w-3.5 h-3.5" />}
              {selectedIds.size === filtered.length && filtered.length > 0
                ? 'Deseleccionar todas'
                : `Seleccionar todas (${filtered.length})`}
            </button>
          </div>
          {filtered.map(conv => (
            <WaConvCard
              key={conv.id}
              conv={conv}
              sellers={sellers}
              onPromoted={handlePromoted}
              onAssigned={handleAssigned}
              onDeleted={handleDeleted}
              isSelected={selectedIds.has(conv.id)}
              onToggleSelect={toggleSelect}
            />
          ))}
        </div>
      )}
    </div>
  )
}
