'use client'
import React, { useState, useEffect, useRef, useCallback } from 'react'
import { useRouter, useSearchParams } from 'next/navigation'
import { UserSession } from '@/lib/api'

// ── Types ─────────────────────────────────────────────────────────────────────
type Stage  = 'nuevo' | 'formulario_enviado' | 'formulario_completo' | 'cotizando' | 'ganado' | 'perdido' | 'cerrado'
type Source = 'whatsapp' | 'facebook' | 'instagram' | 'google' | 'referido' | 'otro'

interface Conversation {
  id: string
  phone: string
  contact_name: string | null
  assigned_to: string | null
  assigned_name: string | null
  bot_active: boolean
  stage: Stage
  source: Source
  last_msg_at: string | null
  last_message: string | null
  last_customer_msg_at: string | null
  unread_count: number
  notes: string | null
  contact_rut: string | null
  service_date: string | null
  contact_email: string | null
  service_origin: string | null
  service_destination: string | null
  service_passengers: number | null
  service_type: string | null
  service_vehicle: string | null
  created_at: string | null
  wa_draft_quote_id: string | null
  quotation_number: string | null
  quotation_status: 'open' | 'won' | 'lost' | null
  last_msg_direction: 'in' | 'out' | null
  last_msg_status: string | null
}

interface WaApproval {
  id: string
  conv_id: string
  quotation_id: string
  status: 'pending' | 'approved' | 'rejected' | 'sent'
  quote_number: string
  quote_total_bd: string
  desde: string | null
  hasta: string | null
  distancia_km: number | null
  fecha_salida: string | null
  hora_salida: string | null
  vehicle_type: string | null
  pasajeros: string | null
  approved_by_name: string | null
  created_by_name: string | null
  approved_at: string | null
  sent_at: string | null
  sent_wamid: string | null
  dispatch_error: string | null
}

interface SofiaMetrics {
  prospectos_bot: number
  formularios_completados: number
  borradores_creados: number
  aprobadas_enviadas: number
  rechazadas: number
  intervenciones_humanas: number
  ganados_sofia: number
}

interface Message {
  id: string
  direction: 'in' | 'out'
  content: string
  msg_type: string
  status: string
  sender_type: string | null
  created_at: string
}

// ── Stage config ──────────────────────────────────────────────────────────────
const STAGES: { id: Stage; label: string; color: string; bg: string; dot: string }[] = [
  { id: 'nuevo',               label: 'Nuevo',              color: '#6b7280', bg: '#f3f4f6', dot: '#9ca3af' },
  { id: 'formulario_enviado',  label: 'Form. enviado',      color: '#b45309', bg: '#fffbeb', dot: '#f59e0b' },
  { id: 'formulario_completo', label: 'Listo p/ cotizar',   color: '#065f46', bg: '#ecfdf5', dot: '#10b981' },
  { id: 'cotizando',           label: 'Preparando cotiz.',  color: '#1d4ed8', bg: '#eff6ff', dot: '#3b82f6' },
  { id: 'ganado',              label: 'Ganado',             color: '#166534', bg: '#f0fdf4', dot: '#22c55e' },
  { id: 'perdido',             label: 'Perdido',            color: '#991b1b', bg: '#fef2f2', dot: '#ef4444' },
  { id: 'cerrado',             label: 'Cerrado',            color: '#4b5563', bg: '#f9fafb', dot: '#9ca3af' },
]
const stageMap = Object.fromEntries(STAGES.map(s => [s.id, s]))

const SOURCES: { id: Source; label: string; icon: string }[] = [
  { id: 'whatsapp',  label: 'WhatsApp',  icon: '💬' },
  { id: 'facebook',  label: 'Facebook',  icon: '📘' },
  { id: 'instagram', label: 'Instagram', icon: '📸' },
  { id: 'google',    label: 'Google',    icon: '🔍' },
  { id: 'referido',  label: 'Referido',  icon: '🤝' },
  { id: 'otro',      label: 'Otro',      icon: '📌' },
]
const sourceMap = Object.fromEntries(SOURCES.map(s => [s.id, s]))

// ── Helpers ───────────────────────────────────────────────────────────────────
function isBusinessHours(): boolean {
  const now   = new Date()
  const chile = new Date(now.getTime() - 3 * 60 * 60 * 1000)
  const day   = chile.getUTCDay()
  const mins  = chile.getUTCHours() * 60 + chile.getUTCMinutes()
  return day >= 1 && day <= 5 && mins >= 510 && mins < 1080
}

function semaphoreColor(lastCustomerMsgAt: string | null): 'green' | 'yellow' | 'red' | 'gray' {
  if (!lastCustomerMsgAt) return 'gray'
  const diffMs = Date.now() - new Date(lastCustomerMsgAt).getTime()
  if (diffMs > 24 * 3600000) return 'gray'   // ventana cerrada
  const diffMin = diffMs / 60000
  if (diffMin < 15) return 'green'
  if (diffMin < 60) return 'yellow'
  return 'red'
}

function fmtTime(dt: string | null): string {
  if (!dt) return ''
  const d   = new Date(dt)
  const now = new Date()
  if (d.toDateString() === now.toDateString())
    return d.toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit' })
  return d.toLocaleDateString('es-CL', { day: '2-digit', month: '2-digit' })
}

function fmtFull(dt: string): string {
  return new Date(dt).toLocaleTimeString('es-CL', { hour: '2-digit', minute: '2-digit' })
}

function fmtDateSep(dt: string): string {
  const d = new Date(dt)
  const today = new Date(); today.setHours(0,0,0,0)
  const yesterday = new Date(today); yesterday.setDate(today.getDate() - 1)
  d.setHours(0,0,0,0)
  if (d.getTime() === today.getTime()) return 'Hoy'
  if (d.getTime() === yesterday.getTime()) return 'Ayer'
  return new Date(dt).toLocaleDateString('es-CL', { day: 'numeric', month: 'short' })
}

function msgDateKey(dt: string): string {
  const d = new Date(dt)
  return `${d.getFullYear()}-${d.getMonth()}-${d.getDate()}`
}

function convCompleteness(c: Conversation): number {
  const fields = [
    c.contact_name, c.contact_email, c.contact_rut,
    c.service_origin, c.service_destination, c.service_date,
    c.service_passengers?.toString(), c.service_type,
  ]
  const filled = fields.filter(f => f?.toString().trim()).length
  return Math.round((filled / fields.length) * 100)
}

function get24hRemaining(lastCustomerMsgAt: string | null): string | null {
  if (!lastCustomerMsgAt) return null
  const expiry = new Date(lastCustomerMsgAt).getTime() + 24 * 60 * 60 * 1000
  const diff   = expiry - Date.now()
  if (diff <= 0) return 'Ventana cerrada'
  const h = Math.floor(diff / 3600000)
  const m = Math.floor((diff % 3600000) / 60000)
  return `${h}h ${m}m`
}

function SemDot({ color }: { color: ReturnType<typeof semaphoreColor> }) {
  const map = { green: '#22c55e', yellow: '#eab308', red: '#ef4444', gray: '#d1d5db' }
  return <span style={{ display: 'inline-block', width: 8, height: 8, borderRadius: '50%', background: map[color], flexShrink: 0 }} />
}

function StagePill({ stage }: { stage: Stage | null | undefined }) {
  const s = stageMap[stage as Stage] ?? stageMap['nuevo']
  return (
    <span style={{ fontSize: 10, fontWeight: 600, padding: '2px 6px', borderRadius: 4, background: s.bg, color: s.color }}>
      {s.label}
    </span>
  )
}

function StatusIcon({ status, direction }: { status: string; direction: 'in' | 'out' }) {
  if (direction !== 'out') return null
  if (status === 'read')      return <span style={{ color: '#34b7f1', fontSize: 11, marginLeft: 3 }}>✓✓</span>
  if (status === 'delivered') return <span style={{ color: '#aaa',    fontSize: 11, marginLeft: 3 }}>✓✓</span>
  // 'sent', 'received' (default DB), o cualquier otro = al menos un check
  return <span style={{ color: '#aaa', fontSize: 11, marginLeft: 3 }}>✓</span>
}

// ── Notification sound (WhatsApp-style two-note chime) ───────────────────────
function playNotifSound() {
  try {
    const ctx = new (window.AudioContext || (window as unknown as { webkitAudioContext: typeof AudioContext }).webkitAudioContext)()

    function playNote(freq: number, start: number, duration: number) {
      const osc  = ctx.createOscillator()
      const gain = ctx.createGain()
      osc.connect(gain)
      gain.connect(ctx.destination)
      osc.type = 'sine'
      osc.frequency.setValueAtTime(freq, ctx.currentTime + start)
      gain.gain.setValueAtTime(0, ctx.currentTime + start)
      gain.gain.linearRampToValueAtTime(0.35, ctx.currentTime + start + 0.01)
      gain.gain.exponentialRampToValueAtTime(0.001, ctx.currentTime + start + duration)
      osc.start(ctx.currentTime + start)
      osc.stop(ctx.currentTime + start + duration)
    }

    // Dos notas: Mi5 (659Hz) → Sol#5 (830Hz), parecido al ding de WhatsApp
    playNote(659, 0,    0.18)
    playNote(830, 0.18, 0.28)
  } catch { /* ignore if blocked */ }
}

// ── Main component ────────────────────────────────────────────────────────────
export default function Bandeja({ user }: { user: UserSession }) {
  const isAdmin     = user.role === 'admin'
  const router      = useRouter()
  const searchParams = useSearchParams()
  const initialExec  = searchParams.get('exec') ?? 'todos'

  const [view, setView]               = useState<'list' | 'kanban'>('list')
  const [filterAgent, setFilterAgent] = useState('')
  const [filterStage, setFilterStage] = useState('')
  const [searchQ, setSearchQ]         = useState('')
  const [agents, setAgents]           = useState<{ id: string; name: string }[]>([])
  const [allAgents, setAllAgents]     = useState<{ id: string; name: string }[]>([])

  const tabExec    = initialExec  // deriva directo de searchParams → siempre sincronizado
  const initialConv = searchParams.get('conv') ?? null
  const [conversations, setConversations] = useState<Conversation[]>([])
  const [loadError, setLoadError]         = useState<string | null>(null)
  const [activeId, setActiveId]           = useState<string | null>(null)
  const [deepLinkPending, setDeepLinkPending] = useState<string | null>(initialConv)
  const [messages, setMessages]           = useState<Message[]>([])
  const [activeConv, setActiveConv]       = useState<Conversation | null>(null)
  const [text, setText]                   = useState('')
  const [sending, setSending]             = useState(false)
  const [loadingMsgs, setLoadingMsgs]     = useState(false)

  // Modal completitud antes de cotizar
  const [showCotizarModal, setShowCotizarModal] = useState(false)

  // Right panel state (saved on blur)
  const [rightNotes, setRightNotes]         = useState('')
  const [rightRut, setRightRut]             = useState('')
  const [rightDate, setRightDate]           = useState('')
  const [rightEmail, setRightEmail]         = useState('')
  const [rightOrigin, setRightOrigin]       = useState('')
  const [rightDestino, setRightDestino]     = useState('')
  const [rightPax, setRightPax]             = useState('')
  const [rightTipo, setRightTipo]           = useState('')
  const [rightVehiculo, setRightVehiculo]   = useState('')
  const [now, setNow] = useState(Date.now())
  const [backfilling, setBackfilling] = useState(false)
  const [reactivating, setReactivating] = useState(false)

  // Sofía: aprobación de cotización pendiente
  const [approval, setApproval]           = useState<WaApproval | null>(null)
  const [loadingApproval, setLoadingApproval] = useState(false)
  const [decidingApproval, setDecidingApproval] = useState(false)
  const [retryingDispatch, setRetryingDispatch] = useState(false)
  // Sofía: métricas (solo admin)
  const [sofiaMetrics, setSofiaMetrics]   = useState<SofiaMetrics | null>(null)
  const [showMetrics, setShowMetrics]     = useState(false)


  // Sync right panel when activeConv updated by polling (bot fills fields)
  useEffect(() => {
    if (!activeConv) return
    setRightNotes(activeConv.notes ?? '')
    setRightRut(activeConv.contact_rut ?? '')
    setRightDate(activeConv.service_date ?? '')
    setRightEmail(activeConv.contact_email ?? '')
    setRightOrigin(activeConv.service_origin ?? '')
    setRightDestino(activeConv.service_destination ?? '')
    setRightPax(activeConv.service_passengers?.toString() ?? '')
    setRightTipo(activeConv.service_type ?? '')
    setRightVehiculo(activeConv.service_vehicle ?? '')
  }, [activeConv?.id]) // only when conversation changes, not on every update

  // Tick cada 30s para actualizar el cronómetro 24h en vivo
  useEffect(() => {
    const iv = setInterval(() => setNow(Date.now()), 30000)
    return () => clearInterval(iv)
  }, [])

  // Cargar aprobación pendiente cuando cambia la conversación activa
  useEffect(() => {
    if (!activeConv?.wa_draft_quote_id) { setApproval(null); return }
    setLoadingApproval(true)
    fetch(`/api/whatsapp/cloud/approvals?conv_id=${activeConv.id}`)
      .then(r => r.ok ? r.json() : null)
      .then(d => { setApproval(d?.approval ?? null); setLoadingApproval(false) })
      .catch(() => setLoadingApproval(false))
  }, [activeConv?.id, activeConv?.wa_draft_quote_id])

  // Cargar métricas de Sofía (solo admin, cuando se activa el panel)
  useEffect(() => {
    if (!isAdmin || !showMetrics) return
    fetch('/api/whatsapp/cloud/metrics')
      .then(r => r.ok ? r.json() : null)
      .then(d => { if (d?.metrics) setSofiaMetrics(d.metrics) })
      .catch(() => {})
  }, [isAdmin, showMetrics])

  async function decideApproval(decision: 'approved' | 'rejected', notes = '') {
    if (!activeConv || decidingApproval) return
    setDecidingApproval(true)
    try {
      const r = await fetch('/api/whatsapp/cloud/approvals', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ conv_id: activeConv.id, decision, notes }),
      })
      const d = await r.json()
      if (d.aprobado || d.rechazado) {
        setApproval(null)
        const refreshed = await fetch(`/api/whatsapp/cloud/approvals?conv_id=${activeConv.id}`)
        const rd = await refreshed.json()
        setApproval(rd?.approval ?? null)
        loadConversations()
      }
    } catch { /* silent */ }
    setDecidingApproval(false)
  }

  async function retryDispatch() {
    if (!activeConv || retryingDispatch) return
    setRetryingDispatch(true)
    try {
      const r = await fetch('/api/whatsapp/cloud/approvals/retry', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ conv_id: activeConv.id }),
      })
      const d = await r.json()
      if (d.reintentado) {
        const refreshed = await fetch(`/api/whatsapp/cloud/approvals?conv_id=${activeConv.id}`)
        const rd = await refreshed.json()
        setApproval(rd?.approval ?? null)
      }
    } catch { /* silent */ }
    setRetryingDispatch(false)
  }

  // Scroll refs
  const messagesContainerRef = useRef<HTMLDivElement>(null)
  const isAtBottomRef        = useRef(true)
  const hasLoadedRef         = useRef(false)

  const lastSeenAt = useRef<Record<string, string>>({})
  const notifPerm  = useRef<NotificationPermission>('default')

  function handleScroll() {
    const el = messagesContainerRef.current
    if (!el) return
    isAtBottomRef.current = el.scrollHeight - el.scrollTop - el.clientHeight < 80
  }

  // Scroll to bottom only if user was already at bottom (scrollTop avoids scrolling the document)
  useEffect(() => {
    if (isAtBottomRef.current && messagesContainerRef.current) {
      messagesContainerRef.current.scrollTop = messagesContainerRef.current.scrollHeight
    }
  }, [messages])

  // Request notifications permission
  useEffect(() => {
    if (typeof Notification === 'undefined') return
    notifPerm.current = Notification.permission
    if (Notification.permission === 'default') {
      Notification.requestPermission().then(p => { notifPerm.current = p })
    }
  }, [])

  // Load agents list (solo no-admin para los tabs)
  useEffect(() => {
    fetch('/api/admin/usuarios')
      .then(r => r.ok ? r.json() : [])
      .then((rows: { id: string; name: string; active: number; role?: string }[]) =>
        setAllAgents(rows.filter(r => r.active && r.role !== 'admin').map(r => ({ id: r.id, name: r.name })))
      )
      .catch(() => {})
  }, [])

  // ── Load conversations ────────────────────────────────────────────────────
  const loadConversations = useCallback(async () => {
    const params = new URLSearchParams()
    if (filterAgent) params.set('assigned_to', filterAgent)
    if (filterStage) params.set('stage', filterStage)
    try {
      const res = await fetch(`/api/whatsapp/cloud/list?${params}`)
      if (!res.ok) {
        const err = await res.json().catch(() => ({}))
        setLoadError(err?.error ?? `Error ${res.status}`)
        return
      }
      setLoadError(null)
      const data: Conversation[] = await res.json()

      // Browser notifications + sound for new INBOUND messages
      if (Object.keys(lastSeenAt.current).length > 0) {
        let hasNewInbound = false
        for (const conv of data) {
          const prev      = lastSeenAt.current[conv.id]
          const isNew     = !prev
          const hasNewMsg = prev && conv.last_msg_at && conv.last_msg_at > prev
          if ((isNew || hasNewMsg) && conv.id !== activeId) {
            // Only play sound/notify for inbound messages (client responding)
            if (conv.last_msg_direction === 'in') {
              hasNewInbound = true
              if (notifPerm.current === 'granted') {
                const name  = conv.contact_name || `+${conv.phone}`
                const notif = new Notification(`💬 ${name}`, {
                  body: conv.last_message || 'Nuevo mensaje',
                  icon: '/favicon.ico',
                  tag:  conv.id,
                })
                notif.onclick = () => { window.focus(); notif.close() }
              }
            }
          }
        }
        if (hasNewInbound) playNotifSound()
      }
      for (const conv of data) {
        if (conv.last_msg_at) lastSeenAt.current[conv.id] = conv.last_msg_at
      }

      setConversations(data)
      if (activeId) {
        const updated = data.find(c => c.id === activeId)
        if (updated) setActiveConv(updated)
      }
      const seen = new Set<string>()
      const list: { id: string; name: string }[] = []
      for (const c of data) {
        if (c.assigned_to && !seen.has(c.assigned_to)) {
          seen.add(c.assigned_to)
          list.push({ id: c.assigned_to, name: c.assigned_name ?? c.assigned_to })
        }
      }
      setAgents(list)
    } catch { /* ignore */ }
  }, [activeId, filterAgent, filterStage])

  useEffect(() => {
    loadConversations()
    const iv = setInterval(loadConversations, 4000)
    return () => clearInterval(iv)
  }, [loadConversations])

  // Auto-seleccionar conversación si llega por deep link (?conv=<id>)
  useEffect(() => {
    if (!deepLinkPending || conversations.length === 0) return
    const target = conversations.find(c => c.id === deepLinkPending)
    if (target) {
      selectConv(target)
      setDeepLinkPending(null)
    }
  }, [conversations, deepLinkPending]) // eslint-disable-line react-hooks/exhaustive-deps

  // ── Load messages ─────────────────────────────────────────────────────────
  const loadMessages = useCallback(async (convId: string) => {
    setLoadingMsgs(true)
    try {
      const res = await fetch(`/api/whatsapp/cloud/messages?conv_id=${convId}`)
      if (!res.ok) return
      const data = await res.json()
      // Only jump to bottom on first load — subsequent polls preserve scroll position
      const firstLoad = !hasLoadedRef.current
      setMessages(data.messages ?? [])
      setActiveConv(data.conversation ?? null)
      hasLoadedRef.current = true
      if (firstLoad) isAtBottomRef.current = true
    } catch { /* ignore */ } finally {
      setLoadingMsgs(false)
    }
  }, [])

  useEffect(() => {
    if (!activeId) return
    loadMessages(activeId)
    const iv = setInterval(() => loadMessages(activeId), 3000)
    return () => clearInterval(iv)
  }, [activeId]) // eslint-disable-line react-hooks/exhaustive-deps

  function selectConv(conv: Conversation) {
    setActiveId(conv.id)
    setActiveConv(conv)
    setMessages([])
    hasLoadedRef.current = false
    isAtBottomRef.current = true
    // Populate right panel
    setRightNotes(conv.notes ?? '')
    setRightRut(conv.contact_rut ?? '')
    setRightDate(conv.service_date ?? '')
    setRightEmail(conv.contact_email ?? '')
    setRightOrigin(conv.service_origin ?? '')
    setRightDestino(conv.service_destination ?? '')
    setRightPax(conv.service_passengers?.toString() ?? '')
    setRightTipo(conv.service_type ?? '')
    setRightVehiculo(conv.service_vehicle ?? '')
    // Mark as read
    if (conv.unread_count > 0) {
      fetch('/api/whatsapp/cloud/read', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ conv_id: conv.id }),
      }).catch(() => {})
      setConversations(prev => prev.map(c => c.id === conv.id ? { ...c, unread_count: 0 } : c))
    }
  }

  // ── Completitud antes de cotizar ─────────────────────────────────────────────
  const CAMPOS_REQUERIDOS = [
    { key: 'contact_name',        label: 'Nombre y apellido',   get: () => activeConv?.contact_name },
    { key: 'contact_email',       label: 'Email',               get: () => rightEmail },
    { key: 'contact_rut',         label: 'RUT',                 get: () => rightRut },
    { key: 'service_origin',      label: 'Origen',              get: () => rightOrigin },
    { key: 'service_destination', label: 'Destino',             get: () => rightDestino },
    { key: 'service_date',        label: 'Fecha del servicio',  get: () => rightDate },
    { key: 'service_passengers',  label: 'N° pasajeros',        get: () => rightPax },
    { key: 'service_type',        label: 'Tipo de servicio',    get: () => rightTipo },
  ]

  function camposFaltantes() {
    return CAMPOS_REQUERIDOS.filter(c => !c.get()?.toString().trim())
  }

  async function saveNoteAndGoCotizar() {
    // Guardar ficha actualizada antes de cotizar
    if (activeId) {
      await fetch('/api/whatsapp/cloud/note', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          conv_id: activeId,
          notes: rightNotes,
          contact_rut: rightRut,
          service_date: rightDate,
          contact_email: rightEmail || null,
          service_origin: rightOrigin || null,
          service_destination: rightDestino || null,
          service_passengers: rightPax ? parseInt(rightPax) : null,
          service_type: rightTipo || null,
          service_vehicle: rightVehiculo || null,
        }),
      }).catch(() => {})
    }
    if (!activeConv) return
    const p = new URLSearchParams({ phone: activeConv.phone })
    if (activeConv.contact_name) p.set('name', activeConv.contact_name)
    if (activeConv.id) p.set('conv_id', activeConv.id)
    router.push(`/cotizaciones/nueva?${p}`)
  }

  async function sendMsgFaltantes() {
    if (!activeConv) return
    const faltantes = camposFaltantes().map(c => c.label)
    const msg = `Hola! Para prepararte el presupuesto necesito los siguientes datos:\n${faltantes.map(l => `• ${l}`).join('\n')}\n\nPuedes enviármelos por este medio. ¡Gracias!`
    await fetch('/api/whatsapp/cloud/take', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ conv_id: activeConv.id, bot_active: false }),
    })
    await fetch('/api/whatsapp/cloud/send', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ phone: activeConv.phone, text: msg }),
    })
    setShowCotizarModal(false)
    await loadMessages(activeConv.id)
  }

  async function saveNote() {
    if (!activeId) return
    await fetch('/api/whatsapp/cloud/note', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({
        conv_id: activeId,
        notes: rightNotes,
        contact_rut: rightRut,
        service_date: rightDate,
        contact_email: rightEmail || null,
        service_origin: rightOrigin || null,
        service_destination: rightDestino || null,
        service_passengers: rightPax ? parseInt(rightPax) : null,
        service_type: rightTipo || null,
        service_vehicle: rightVehiculo || null,
      }),
    }).catch(() => {})
  }

  async function toggleBot(botActive: boolean) {
    if (!activeId) return
    if (botActive) {
      // Reactivar bot: lee contexto y envía mensaje proactivo
      setReactivating(true)
      try {
        await fetch('/api/whatsapp/cloud/reactivate', {
          method: 'POST', headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ conv_id: activeId }),
        })
      } finally {
        setReactivating(false)
      }
    } else {
      await fetch('/api/whatsapp/cloud/take', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ conv_id: activeId, bot_active: false }),
      })
    }
    await loadConversations()
    await loadMessages(activeId)
  }

  async function changeStage(stage: Stage) {
    if (!activeId) return
    await fetch('/api/whatsapp/cloud/stage', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ conv_id: activeId, stage }),
    })
    setActiveConv(prev => prev ? { ...prev, stage } : prev)
    await loadConversations()
  }

  async function changeSource(source: Source) {
    if (!activeId) return
    await fetch('/api/whatsapp/cloud/source', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ conv_id: activeId, source }),
    })
    setActiveConv(prev => prev ? { ...prev, source } : prev)
    await loadConversations()
  }

  async function assignConv(assignedTo: string | null) {
    if (!activeId) return
    await fetch('/api/whatsapp/cloud/assign', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ conv_id: activeId, assigned_to: assignedTo }),
    })
    const agent = allAgents.find(a => a.id === assignedTo)
    setActiveConv(prev => prev ? {
      ...prev, assigned_to: assignedTo, assigned_name: agent?.name ?? null,
    } : prev)
    await loadConversations()
  }

  async function sendMessage() {
    if (!activeConv || !text.trim() || sending) return
    setSending(true)
    try {
      await fetch('/api/whatsapp/cloud/take', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ conv_id: activeId, bot_active: false }),
      })
      const res = await fetch('/api/whatsapp/cloud/send', {
        method: 'POST', headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone: activeConv.phone, text: text.trim() }),
      })
      if (res.ok) {
        setText('')
        isAtBottomRef.current = true
        if (activeId) await loadMessages(activeId)
        await loadConversations()
      }
    } catch { /* ignore */ } finally {
      setSending(false)
    }
  }

  async function runBackfill() {
    if (backfilling) return
    setBackfilling(true)
    try {
      const r = await fetch('/api/whatsapp/cloud/backfill', { method: 'POST' })
      const d = await r.json()
      alert(`Backfill completado: ${d.updated ?? 0} fichas actualizadas de ${d.checked ?? 0} conversaciones revisadas.`)
      await loadConversations()
    } catch { alert('Error en backfill') }
    finally { setBackfilling(false) }
  }

  async function sendFormLink(phone: string) {
    const formUrl = `${window.location.origin}/form/${phone}`
    const msg = `Hola 👋 Para agilizar tu cotización, te pedimos que completes este breve formulario con los detalles de tu traslado:\n\n${formUrl}\n\nSolo toma 1 minuto y así te enviamos la cotización de inmediato 🚌`
    const res = await fetch('/api/whatsapp/cloud/send', {
      method: 'POST', headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify({ phone, text: msg }),
    })
    if (res.ok) {
      if (activeId) await loadMessages(activeId)
    }
  }

  function selectTab(id: string) {
    router.replace(`/bandeja?exec=${id}`, { scroll: false })
  }

  // ── Tab-filtered list ─────────────────────────────────────────────────────
  const tabFiltered = conversations.filter(c => {
    if (tabExec === 'todos')      return true
    if (tabExec === 'sinasignar') return !c.assigned_to
    return c.assigned_to === tabExec
  }).filter(c => {
    if (!searchQ) return true
    const q = searchQ.toLowerCase().replace(/\s+/g, '')
    const name  = (c.contact_name ?? '').toLowerCase().replace(/\s+/g, '')
    const phone = (c.phone ?? '').replace(/\s+/g, '')
    return name.includes(q) || phone.includes(q)
  })
  const unread = (id: string) =>
    conversations.filter(c => c.assigned_to === id && (c.unread_count ?? 0) > 0).length

  // ── Groups for list view — unread first (WhatsApp-style) ─────────────────
  const unreadFirst = (a: Conversation, b: Conversation) => {
    const au = (a.unread_count ?? 0) > 0 ? 1 : 0
    const bu = (b.unread_count ?? 0) > 0 ? 1 : 0
    if (au !== bu) return bu - au  // unread on top
    return 0  // preserve server order (last_msg_at DESC) for the rest
  }
  const unassigned = tabFiltered.filter(c => !c.assigned_to).sort(unreadFirst)
  const mine       = tabFiltered.filter(c => c.assigned_to === user.id).sort(unreadFirst)
  const others     = isAdmin ? tabFiltered.filter(c => c.assigned_to && c.assigned_to !== user.id).sort(unreadFirst) : []

  const sColor     = activeConv ? semaphoreColor(activeConv.last_customer_msg_at) : 'gray'
  const timer24h   = get24hRemaining(activeConv?.last_customer_msg_at ?? null)
  // Compute diff directly for accurate color (avoid parseInt string-parse bug)
  const _timerDiffMs = activeConv?.last_customer_msg_at
    ? Math.max(0, new Date(activeConv.last_customer_msg_at).getTime() + 24 * 3600000 - now)
    : -1
  const timerColor = _timerDiffMs < 0 ? '#9ca3af'
    : _timerDiffMs === 0 ? '#ef4444'
    : _timerDiffMs < 6 * 3600000 ? '#f59e0b'
    : '#16a34a'

  return (
    <div style={{ display: 'flex', height: '100vh', overflow: 'hidden', fontFamily: 'system-ui, sans-serif', fontSize: 14 }}>

      {/* ── Left panel ─────────────────────────────────────────────────────── */}
      <div style={{ width: 300, borderRight: '1px solid #e5e7eb', display: 'flex', flexDirection: 'column', background: '#fff', flexShrink: 0 }}>

        {/* Header */}
        <div style={{ padding: '14px 16px 10px', borderBottom: '1px solid #e5e7eb' }}>
          <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center', marginBottom: 8 }}>
            <div>
              <h2 style={{ margin: 0, fontSize: 15, fontWeight: 700, color: '#111' }}>
                {tabExec === 'todos'      ? 'Todos'
                 : tabExec === 'sinasignar' ? 'Sin asignar'
                 : allAgents.find(a => a.id === tabExec)?.name.split(' ')[0] ?? 'Bandeja'}
              </h2>
              <p style={{ margin: 0, color: '#6b7280', fontSize: 12 }}>{tabFiltered.length} conversaciones</p>
            </div>
            <div style={{ display: 'flex', gap: 4, alignItems: 'center' }}>
              {isAdmin && (
                <>
                  <button
                    onClick={runBackfill}
                    disabled={backfilling}
                    title="Rellenar fichas desde historial de chats"
                    style={{ fontSize: 11, padding: '3px 7px', borderRadius: 4, border: '1px solid #d1d5db', background: backfilling ? '#f3f4f6' : '#fff', color: '#6b7280', cursor: backfilling ? 'default' : 'pointer' }}
                  >
                    {backfilling ? '⏳' : '🔄'}
                  </button>
                  <button
                    onClick={() => setShowMetrics(v => !v)}
                    title="Métricas de Sofía"
                    style={{ fontSize: 11, padding: '3px 7px', borderRadius: 4, border: `1px solid ${showMetrics ? '#7c3aed' : '#d1d5db'}`, background: showMetrics ? '#f5f3ff' : '#fff', color: showMetrics ? '#7c3aed' : '#6b7280', cursor: 'pointer' }}
                  >
                    🤖
                  </button>
                </>
              )}
              <button onClick={() => setView('list')}   style={viewBtn(view === 'list')}>☰</button>
              <button onClick={() => setView('kanban')} style={viewBtn(view === 'kanban')}>⊞</button>
            </div>
          </div>
          <div style={{ position: 'relative', marginBottom: 6 }}>
            <span style={{ position: 'absolute', left: 8, top: '50%', transform: 'translateY(-50%)', color: '#9ca3af', fontSize: 13, pointerEvents: 'none' }}>🔍</span>
            <input
              type="text"
              value={searchQ}
              onChange={e => setSearchQ(e.target.value)}
              placeholder="Buscar nombre o teléfono…"
              style={{ width: '100%', boxSizing: 'border-box', paddingLeft: 26, paddingRight: searchQ ? 26 : 8, paddingTop: 6, paddingBottom: 6, fontSize: 13, border: '1px solid #d1d5db', borderRadius: 6, outline: 'none', background: '#f9fafb', color: '#111827' }}
            />
            {searchQ && (
              <button onClick={() => setSearchQ('')} style={{ position: 'absolute', right: 6, top: '50%', transform: 'translateY(-50%)', background: 'none', border: 'none', cursor: 'pointer', color: '#9ca3af', fontSize: 13, lineHeight: 1, padding: 0 }}>✕</button>
            )}
          </div>
          <select value={filterStage} onChange={e => setFilterStage(e.target.value)} style={selectStyle}>
            <option value="">Todas las etapas</option>
            {STAGES.map(s => <option key={s.id} value={s.id}>{s.label}</option>)}
          </select>
        </div>

        {/* Strip métricas Sofía (solo admin) */}
        {isAdmin && showMetrics && (
          <div style={{ padding: '10px 16px', borderBottom: '1px solid #e5e7eb', background: '#f5f3ff' }}>
            {!sofiaMetrics ? (
              <div style={{ fontSize: 12, color: '#9ca3af' }}>Cargando métricas...</div>
            ) : (
              <div style={{ display: 'grid', gridTemplateColumns: '1fr 1fr', gap: '6px 10px' }}>
                {[
                  { label: 'Prospectos',   v: sofiaMetrics.prospectos_bot },
                  { label: 'Formularios',  v: sofiaMetrics.formularios_completados },
                  { label: 'Borradores',   v: sofiaMetrics.borradores_creados },
                  { label: 'Enviadas',     v: sofiaMetrics.aprobadas_enviadas },
                  { label: 'Rechazadas',   v: sofiaMetrics.rechazadas },
                  { label: 'Intervenc.',   v: sofiaMetrics.intervenciones_humanas },
                  { label: 'Ganados',      v: sofiaMetrics.ganados_sofia },
                ].map(m => (
                  <div key={m.label}>
                    <div style={{ fontSize: 10, color: '#7c3aed', fontWeight: 600 }}>{m.label}</div>
                    <div style={{ fontSize: 16, fontWeight: 700, color: '#111', lineHeight: 1.1 }}>{m.v}</div>
                  </div>
                ))}
              </div>
            )}
          </div>
        )}

        {/* Error banner */}
        {loadError && (
          <div style={{ padding: '8px 16px', background: '#fef2f2', borderBottom: '1px solid #fecaca', fontSize: 12, color: '#dc2626', display: 'flex', alignItems: 'center', gap: 8 }}>
            <span>⚠️ Error cargando conversaciones: {loadError}</span>
            <button onClick={() => loadConversations()} style={{ marginLeft: 'auto', fontSize: 11, color: '#dc2626', background: 'none', border: '1px solid #fca5a5', borderRadius: 4, padding: '2px 8px', cursor: 'pointer' }}>Reintentar</button>
          </div>
        )}

        {/* List or Kanban */}
        <div style={{ flex: 1, overflowY: 'auto' }}>
          {view === 'list' ? (
            <>
              {tabExec === 'todos' ? (
                <>
                  <ConvSection title="Sin asignar" items={unassigned} activeId={activeId} onSelect={selectConv} userId={user.id} />
                  <ConvSection title="Mis chats"   items={mine}       activeId={activeId} onSelect={selectConv} userId={user.id} />
                  {isAdmin && <ConvSection title="Otros agentes" items={others} activeId={activeId} onSelect={selectConv} userId={user.id} />}
                </>
              ) : tabExec === 'sinasignar' ? (
                <ConvSection title="Sin asignar" items={unassigned} activeId={activeId} onSelect={selectConv} userId={user.id} />
              ) : (
                <ConvSection
                  title={allAgents.find(a => a.id === tabExec)?.name ?? 'Ejecutivo'}
                  items={tabFiltered}
                  activeId={activeId}
                  onSelect={selectConv}
                  userId={user.id}
                />
              )}
            </>
          ) : (
            <KanbanPanel conversations={tabFiltered} activeId={activeId} onSelect={selectConv} />
          )}
        </div>
      </div>

      {/* ── Chat panel ─────────────────────────────────────────────────────── */}
      <div style={{ flex: 1, display: 'flex', flexDirection: 'column', background: '#f9fafb', minWidth: 0 }}>
        {!activeConv ? (
          <div style={{ flex: 1, display: 'flex', alignItems: 'center', justifyContent: 'center', color: '#9ca3af' }}>
            Selecciona una conversación
          </div>
        ) : (
          <>
            {/* Chat header */}
            <div style={{ padding: '12px 20px', background: '#fff', borderBottom: '1px solid #e5e7eb' }}>
              <div style={{ display: 'flex', alignItems: 'flex-start', gap: 12 }}>
                <div style={{ flex: 1 }}>
                  <div style={{ display: 'flex', alignItems: 'center', gap: 8, flexWrap: 'wrap' }}>
                    <SemDot color={sColor} />
                    <span style={{ fontWeight: 700, color: '#111' }}>{activeConv.contact_name || activeConv.phone}</span>
                    <span style={{ color: '#6b7280', fontSize: 12 }}>+{activeConv.phone}</span>
                    <StagePill stage={activeConv.stage} />
                    {(() => {
                      const src = sourceMap[activeConv.source ?? 'whatsapp'] ?? sourceMap['whatsapp']
                      return (
                        <span style={{ fontSize: 11, padding: '2px 7px', borderRadius: 4, background: '#f3f4f6', color: '#374151', fontWeight: 600 }}>
                          {src.icon} {src.label}
                        </span>
                      )
                    })()}
                  </div>
                  <div style={{ display: 'flex', alignItems: 'center', gap: 6, marginTop: 3, flexWrap: 'wrap' }}>
                    <span style={{ fontSize: 12, color: '#9ca3af' }}>Ejecutivo:</span>
                    <select
                      value={activeConv.assigned_to ?? ''}
                      onChange={e => assignConv(e.target.value || null)}
                      style={{ fontSize: 12, padding: '2px 6px', border: '1px solid #e5e7eb', borderRadius: 4, background: '#fff', color: '#374151', cursor: 'pointer' }}
                    >
                      <option value="">Sin asignar</option>
                      {allAgents.map(a => <option key={a.id} value={a.id}>{a.name}</option>)}
                    </select>
                    <span style={{ fontSize: 12, color: '#9ca3af' }}>·</span>
                    <span style={{ fontSize: 12, color: '#9ca3af' }}>{activeConv.bot_active ? '🤖 Bot activo' : '👤 Humano'}</span>
                  </div>
                </div>

                <div style={{ display: 'flex', gap: 6, flexWrap: 'wrap', justifyContent: 'flex-end' }}>
                  <select
                    value={activeConv.source ?? 'whatsapp'}
                    onChange={e => changeSource(e.target.value as Source)}
                    style={{ ...selectStyle, width: 'auto', fontSize: 12, padding: '5px 8px' }}
                  >
                    {SOURCES.map(s => <option key={s.id} value={s.id}>{s.icon} {s.label}</option>)}
                  </select>
                  <select
                    value={activeConv.stage ?? 'nuevo'}
                    onChange={e => changeStage(e.target.value as Stage)}
                    style={{ ...selectStyle, width: 'auto', fontSize: 12, padding: '5px 8px' }}
                  >
                    {STAGES.map(s => <option key={s.id} value={s.id}>{s.label}</option>)}
                  </select>
                  {activeConv.bot_active
                    ? <button onClick={() => toggleBot(false)} style={btnStyle('#2563eb')}>Tomar chat</button>
                    : <button onClick={() => toggleBot(true)} disabled={reactivating} style={btnStyle('#6b7280', reactivating)} title="El bot lee la conversacion y envia mensaje proactivo">
                        {reactivating ? '⏳ Activando…' : 'Devolver al bot'}
                      </button>
                  }
                  <button
                    onClick={() => sendFormLink(activeConv.phone)}
                    title="Enviar link del formulario al cliente por WhatsApp"
                    style={btnStyle('#0ea5e9')}
                  >
                    📋 Formulario
                  </button>
                  <button
                    onClick={() => {
                      const faltantes = camposFaltantes()
                      if (faltantes.length === 0) {
                        void saveNoteAndGoCotizar()
                      } else {
                        setShowCotizarModal(true)
                      }
                    }}
                    style={btnStyle('#1B8A4B')}
                  >
                    Cotizar
                  </button>
                </div>
              </div>
            </div>

            {/* Messages */}
            <div
              ref={messagesContainerRef}
              onScroll={handleScroll}
              style={{ flex: 1, minHeight: 0, overflowY: 'auto', padding: '16px 20px', display: 'flex', flexDirection: 'column', gap: 8 }}
            >
              {loadingMsgs && messages.length === 0 && (
                <div style={{ textAlign: 'center', color: '#9ca3af', marginTop: 40 }}>Cargando...</div>
              )}
              {messages.map((msg, idx) => {
                const isBot = msg.direction === 'out' && msg.sender_type === 'bot'
                const isHuman = msg.direction === 'out' && msg.sender_type === 'human'
                const prevMsg = idx > 0 ? messages[idx - 1] : null
                const showDateSep = !prevMsg || msgDateKey(msg.created_at) !== msgDateKey(prevMsg.created_at)
                return (
                  <React.Fragment key={msg.id}>
                    {showDateSep && (
                      <div style={{ display: 'flex', alignItems: 'center', gap: 8, margin: '8px 0' }}>
                        <div style={{ flex: 1, height: 1, background: '#e5e7eb' }} />
                        <span style={{ fontSize: 11, color: '#9ca3af', background: '#f9fafb', padding: '2px 10px', borderRadius: 10, border: '1px solid #e5e7eb', flexShrink: 0 }}>
                          {fmtDateSep(msg.created_at)}
                        </span>
                        <div style={{ flex: 1, height: 1, background: '#e5e7eb' }} />
                      </div>
                    )}
                    <div style={{ display: 'flex', flexDirection: 'column', alignItems: msg.direction === 'out' ? 'flex-end' : 'flex-start' }}>
                      {msg.direction === 'out' && (
                        <span style={{ fontSize: 10, color: '#9ca3af', marginBottom: 2, marginRight: 4 }}>
                          {isBot ? '🤖 Bot' : isHuman ? '👤 Ejecutivo' : ''}
                        </span>
                      )}
                      <div style={{
                        maxWidth: '70%', padding: '8px 12px', borderRadius: 12,
                        background: msg.direction === 'out' ? (isBot ? '#7c3aed' : '#2563eb') : '#fff',
                        color: msg.direction === 'out' ? '#fff' : '#111',
                        boxShadow: '0 1px 2px rgba(0,0,0,0.08)',
                        borderBottomRightRadius: msg.direction === 'out' ? 2 : 12,
                        borderBottomLeftRadius:  msg.direction === 'in'  ? 2 : 12,
                      }}>
                        <div style={{ wordBreak: 'break-word' }}>{msg.content}</div>
                        <div style={{ fontSize: 10, marginTop: 4, opacity: 0.7, textAlign: msg.direction === 'out' ? 'right' : 'left', display: 'flex', justifyContent: msg.direction === 'out' ? 'flex-end' : 'flex-start', alignItems: 'center', gap: 2 }}>
                          {fmtFull(msg.created_at)}
                          <StatusIcon status={msg.status} direction={msg.direction} />
                        </div>
                      </div>
                    </div>
                  </React.Fragment>
                )
              })}
            </div>

            {/* Input */}
            <div style={{ padding: '12px 20px', background: '#fff', borderTop: '1px solid #e5e7eb', display: 'flex', gap: 8 }}>
              {activeConv.bot_active ? (
                <div style={{ flex: 1, padding: '10px 14px', background: '#f3f4f6', borderRadius: 8, color: '#9ca3af', fontSize: 13 }}>
                  Bot activo — haz clic en &ldquo;Tomar chat&rdquo; para escribir
                </div>
              ) : (
                <>
                  <textarea
                    value={text}
                    onChange={e => setText(e.target.value)}
                    onKeyDown={e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMessage() } }}
                    placeholder="Escribe un mensaje..."
                    rows={1}
                    style={{ flex: 1, padding: '10px 14px', border: '1px solid #d1d5db', borderRadius: 8, resize: 'none', fontSize: 14, outline: 'none', fontFamily: 'inherit' }}
                  />
                  <button onClick={sendMessage} disabled={sending || !text.trim()} style={btnStyle('#2563eb', sending || !text.trim())}>
                    {sending ? '...' : 'Enviar'}
                  </button>
                </>
              )}
            </div>
          </>
        )}
      </div>

      {/* ── Right panel ────────────────────────────────────────────────────── */}
      {activeConv && (
        <div style={{ width: 260, borderLeft: '1px solid #e5e7eb', background: '#fff', display: 'flex', flexDirection: 'column', flexShrink: 0, overflowY: 'auto' }}>

          {/* Panel aprobación Sofía */}
          {(activeConv.wa_draft_quote_id || loadingApproval || approval) && (
            <div style={{ padding: '12px 16px', borderBottom: '2px solid #7c3aed', background: '#f5f3ff' }}>
              <div style={{ display: 'flex', alignItems: 'center', gap: 6, marginBottom: 8 }}>
                <span style={{ fontSize: 13 }}>🤖</span>
                <span style={{ fontWeight: 700, fontSize: 12, color: '#7c3aed' }}>Sofía — Cotización pendiente</span>
              </div>
              {loadingApproval && <div style={{ fontSize: 12, color: '#9ca3af' }}>Cargando...</div>}
              {!loadingApproval && approval && (
                <>
                  <div style={{ fontSize: 12, color: '#374151', marginBottom: 6 }}>
                    <div><span style={{ color: '#9ca3af' }}>Cotización:</span> <strong>{approval.quote_number}</strong></div>
                    <div><span style={{ color: '#9ca3af' }}>Monto:</span> <strong style={{ color: '#1B8A4B' }}>${Number(approval.quote_total_bd).toLocaleString('es-CL')}</strong></div>
                    {approval.desde && <div><span style={{ color: '#9ca3af' }}>Desde:</span> {approval.desde}</div>}
                    {approval.hasta && <div><span style={{ color: '#9ca3af' }}>Hasta:</span> {approval.hasta}</div>}
                    {approval.distancia_km && <div><span style={{ color: '#9ca3af' }}>Distancia:</span> {approval.distancia_km} km</div>}
                    {approval.fecha_salida && <div><span style={{ color: '#9ca3af' }}>Fecha:</span> {approval.fecha_salida}{approval.hora_salida ? ` ${approval.hora_salida}` : ''}</div>}
                    {approval.vehicle_type && <div><span style={{ color: '#9ca3af' }}>Vehículo:</span> {approval.vehicle_type}</div>}
                    {approval.pasajeros && <div><span style={{ color: '#9ca3af' }}>Pasajeros:</span> {approval.pasajeros}</div>}
                  </div>
                  {approval.status === 'pending' && (
                    <div style={{ display: 'flex', gap: 6 }}>
                      <button
                        onClick={() => decideApproval('approved')}
                        disabled={decidingApproval}
                        style={{ flex: 1, padding: '6px 0', background: decidingApproval ? '#e5e7eb' : '#1B8A4B', color: decidingApproval ? '#9ca3af' : '#fff', border: 'none', borderRadius: 6, fontSize: 12, fontWeight: 600, cursor: decidingApproval ? 'not-allowed' : 'pointer' }}
                      >
                        {decidingApproval ? '...' : '✅ Aprobar y enviar'}
                      </button>
                      <button
                        onClick={() => decideApproval('rejected')}
                        disabled={decidingApproval}
                        style={{ flex: 1, padding: '6px 0', background: decidingApproval ? '#e5e7eb' : '#fef2f2', color: decidingApproval ? '#9ca3af' : '#dc2626', border: '1px solid #fca5a5', borderRadius: 6, fontSize: 12, fontWeight: 600, cursor: decidingApproval ? 'not-allowed' : 'pointer' }}
                      >
                        ❌ Rechazar
                      </button>
                    </div>
                  )}
                  {approval.status === 'approved' && !approval.dispatch_error && (
                    <div style={{ fontSize: 11, color: '#7c3aed', fontWeight: 600 }}>⏳ Enviando al cliente...</div>
                  )}
                  {approval.status === 'approved' && approval.dispatch_error && (
                    <div>
                      <div style={{ fontSize: 11, color: '#dc2626', fontWeight: 600, marginBottom: 4 }}>⚠️ Error de envío — cotización aprobada</div>
                      <div style={{ fontSize: 10, color: '#6b7280', marginBottom: 6, wordBreak: 'break-word' }}>{approval.dispatch_error}</div>
                      <button
                        onClick={retryDispatch}
                        disabled={retryingDispatch}
                        style={{ width: '100%', padding: '5px 0', background: retryingDispatch ? '#e5e7eb' : '#fff7ed', color: retryingDispatch ? '#9ca3af' : '#c2410c', border: '1px solid #fed7aa', borderRadius: 6, fontSize: 11, fontWeight: 600, cursor: retryingDispatch ? 'not-allowed' : 'pointer' }}
                      >
                        {retryingDispatch ? '...' : '🔄 Reintentar envío'}
                      </button>
                    </div>
                  )}
                  {approval.status === 'sent' && (
                    <div>
                      <div style={{ fontSize: 11, color: '#1B8A4B', fontWeight: 600 }}>✅ Enviada al cliente</div>
                      {approval.sent_at && (
                        <div style={{ fontSize: 10, color: '#9ca3af', marginTop: 2 }}>
                          {new Date(approval.sent_at).toLocaleString('es-CL', { day: '2-digit', month: '2-digit', hour: '2-digit', minute: '2-digit' })}
                        </div>
                      )}
                    </div>
                  )}
                  {approval.status === 'rejected' && (
                    <div style={{ fontSize: 11, color: '#dc2626', fontWeight: 600 }}>❌ Rechazada{approval.approved_by_name ? ` por ${approval.approved_by_name}` : ''}</div>
                  )}
                </>
              )}
              {!loadingApproval && !approval && activeConv.wa_draft_quote_id && (
                <div style={{ fontSize: 12, color: '#9ca3af' }}>Cotización borrador (sin registro de aprobación aún)</div>
              )}
            </div>
          )}

          <div style={{ padding: '14px 16px', borderBottom: '1px solid #e5e7eb' }}>
            <div style={{ fontWeight: 700, fontSize: 13, color: '#111', marginBottom: 12 }}>Ficha del cliente</div>

            {/* Nombre */}
            <RightField label="Nombre" value={activeConv.contact_name || '—'} />

            {/* Teléfono con click-to-call */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Teléfono</div>
              <a href={`tel:+${activeConv.phone}`} style={{ fontSize: 13, color: '#2563eb', textDecoration: 'none', fontWeight: 500 }}>
                📞 +{activeConv.phone}
              </a>
            </div>

            {/* RUT */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>RUT</div>
              <input
                value={rightRut}
                onChange={e => setRightRut(e.target.value)}
                onBlur={saveNote}
                placeholder="12.345.678-9"
                style={rightInputStyle}
              />
            </div>

            {/* Fecha servicio */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Fecha de servicio</div>
              <input
                type="date"
                value={rightDate}
                onChange={e => setRightDate(e.target.value)}
                onBlur={saveNote}
                style={rightInputStyle}
              />
            </div>

            {/* Email */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Email</div>
              <input
                value={rightEmail}
                onChange={e => setRightEmail(e.target.value)}
                onBlur={saveNote}
                placeholder="correo@ejemplo.com"
                style={rightInputStyle}
              />
            </div>

            {/* Origen */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Origen</div>
              <input
                value={rightOrigin}
                onChange={e => setRightOrigin(e.target.value)}
                onBlur={saveNote}
                placeholder="Dirección de salida"
                style={rightInputStyle}
              />
            </div>

            {/* Destino */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Destino</div>
              <input
                value={rightDestino}
                onChange={e => setRightDestino(e.target.value)}
                onBlur={saveNote}
                placeholder="Destino del servicio"
                style={rightInputStyle}
              />
            </div>

            {/* N° pasajeros */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>N° pasajeros</div>
              <input
                type="number"
                value={rightPax}
                onChange={e => setRightPax(e.target.value)}
                onBlur={saveNote}
                placeholder="45"
                style={rightInputStyle}
              />
            </div>

            {/* Tipo servicio */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Tipo servicio</div>
              <input
                value={rightTipo}
                onChange={e => setRightTipo(e.target.value)}
                onBlur={saveNote}
                placeholder="Ej: salida educativa"
                style={rightInputStyle}
              />
            </div>

            {/* Vehículo */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Vehículo</div>
              <select
                value={rightVehiculo}
                onChange={e => { setRightVehiculo(e.target.value); }}
                onBlur={saveNote}
                style={rightInputStyle}
              >
                <option value="">Sin especificar</option>
                <option value="bus">🚌 Bus (hasta 45 pax)</option>
                <option value="minibusd">🚐 Minibús (hasta 25 pax)</option>
                <option value="taxibus">🚎 Taxi-bus (hasta 12 pax)</option>
                <option value="notengo">🤷 Sin preferencia</option>
              </select>
            </div>

            {/* Ventana 24h */}
            <div style={{ marginBottom: 10 }}>
              <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>Ventana WA (24h)</div>
              <div style={{ fontSize: 13, fontWeight: 600, color: timerColor }}>
                {timer24h ?? 'Sin mensajes del cliente'}
              </div>
            </div>
          </div>

          {/* Notas */}
          <div style={{ padding: '12px 16px', flex: 1, display: 'flex', flexDirection: 'column' }}>
            <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 6 }}>Notas internas</div>
            <textarea
              value={rightNotes}
              onChange={e => setRightNotes(e.target.value)}
              onBlur={saveNote}
              placeholder="Escribe notas sobre este cliente…"
              style={{
                flex: 1, minHeight: 120, padding: '8px 10px', border: '1px solid #e5e7eb',
                borderRadius: 6, fontSize: 13, fontFamily: 'inherit', resize: 'vertical',
                outline: 'none', color: '#374151', lineHeight: 1.5,
              }}
            />
            <div style={{ fontSize: 11, color: '#d1d5db', marginTop: 4 }}>Se guarda al perder foco</div>
          </div>
        </div>
      )}

      {/* ── Modal: completar ficha antes de cotizar ── */}
      {showCotizarModal && activeConv && (() => {
        const faltantes = camposFaltantes()
        const pct = Math.round(((CAMPOS_REQUERIDOS.length - faltantes.length) / CAMPOS_REQUERIDOS.length) * 100)
        return (
          <div style={{ position: 'fixed', inset: 0, background: 'rgba(0,0,0,0.45)', zIndex: 1000, display: 'flex', alignItems: 'center', justifyContent: 'center' }}>
            <div style={{ background: '#fff', borderRadius: 16, padding: 28, maxWidth: 500, width: '90%', boxShadow: '0 20px 60px rgba(0,0,0,0.3)' }}>
              <h2 style={{ margin: '0 0 4px', fontSize: 18, fontWeight: 700, color: '#111' }}>Ficha incompleta</h2>
              <p style={{ margin: '0 0 16px', fontSize: 13, color: '#6b7280' }}>
                La ficha del cliente tiene un {pct}% de completitud. Para cotizar bien necesitamos al menos un 90%.
              </p>

              {/* Campos faltantes editables */}
              {faltantes.length > 0 && (
                <div style={{ background: '#fef3c7', border: '1px solid #fcd34d', borderRadius: 10, padding: 14, marginBottom: 16 }}>
                  <div style={{ fontSize: 12, fontWeight: 700, color: '#92400e', marginBottom: 10 }}>Faltan estos datos:</div>
                  <div style={{ display: 'flex', flexDirection: 'column', gap: 8 }}>
                    {faltantes.map(c => {
                      const setters: Record<string, (v: string) => void> = {
                        contact_email: setRightEmail,
                        contact_rut: setRightRut,
                        service_origin: setRightOrigin,
                        service_destination: setRightDestino,
                        service_date: setRightDate,
                        service_passengers: setRightPax,
                        service_type: setRightTipo,
                      }
                      const setter = setters[c.key]
                      if (!setter) return <div key={c.key} style={{ fontSize: 13, color: '#b45309' }}>• {c.label} (editar en ficha del cliente)</div>
                      return (
                        <div key={c.key} style={{ display: 'flex', alignItems: 'center', gap: 8 }}>
                          <label style={{ fontSize: 12, fontWeight: 600, color: '#92400e', width: 150, flexShrink: 0 }}>{c.label}</label>
                          {c.key === 'service_date' ? (
                            <input type="date" style={{ flex: 1, border: '1px solid #fcd34d', borderRadius: 6, padding: '4px 8px', fontSize: 13 }}
                              onChange={e => setter(e.target.value)} />
                          ) : c.key === 'service_passengers' ? (
                            <input type="number" min={1} placeholder="N°" style={{ flex: 1, border: '1px solid #fcd34d', borderRadius: 6, padding: '4px 8px', fontSize: 13 }}
                              onChange={e => setter(e.target.value)} />
                          ) : (
                            <input type={c.key === 'contact_email' ? 'email' : 'text'} placeholder={c.label} style={{ flex: 1, border: '1px solid #fcd34d', borderRadius: 6, padding: '4px 8px', fontSize: 13 }}
                              onChange={e => setter(e.target.value)} />
                          )}
                        </div>
                      )
                    })}
                  </div>
                </div>
              )}

              <div style={{ display: 'flex', gap: 8, flexWrap: 'wrap' }}>
                {/* Enviar WA solicitando los faltantes */}
                {faltantes.length > 0 && (
                  <button
                    onClick={() => void sendMsgFaltantes()}
                    style={{ background: '#0ea5e9', color: 'white', border: 'none', borderRadius: 8, padding: '8px 14px', fontSize: 13, fontWeight: 600, cursor: 'pointer' }}>
                    Pedir datos por WhatsApp
                  </button>
                )}
                {/* Guardar lo que se llenó y cotizar */}
                <button
                  onClick={() => { setShowCotizarModal(false); void saveNoteAndGoCotizar() }}
                  style={{ background: '#1B8A4B', color: 'white', border: 'none', borderRadius: 8, padding: '8px 14px', fontSize: 13, fontWeight: 600, cursor: 'pointer' }}>
                  Guardar y cotizar igual
                </button>
                <button
                  onClick={() => setShowCotizarModal(false)}
                  style={{ background: 'white', color: '#6b7280', border: '1px solid #e5e7eb', borderRadius: 8, padding: '8px 14px', fontSize: 13, cursor: 'pointer' }}>
                  Cancelar
                </button>
              </div>
            </div>
          </div>
        )
      })()}
    </div>
  )
}

function RightField({ label, value }: { label: string; value: string }) {
  return (
    <div style={{ marginBottom: 10 }}>
      <div style={{ fontSize: 11, color: '#9ca3af', fontWeight: 600, marginBottom: 2 }}>{label}</div>
      <div style={{ fontSize: 13, color: '#111' }}>{value}</div>
    </div>
  )
}

// ── Kanban view ───────────────────────────────────────────────────────────────
function KanbanPanel({ conversations, activeId, onSelect }: {
  conversations: Conversation[]
  activeId: string | null
  onSelect: (c: Conversation) => void
}) {
  return (
    <div style={{ display: 'flex', flexDirection: 'column', gap: 0 }}>
      {STAGES.map(stage => {
        const items = conversations.filter(c => (c.stage ?? 'nuevo') === stage.id)
        return (
          <div key={stage.id}>
            <div style={{
              padding: '8px 16px 4px', display: 'flex', alignItems: 'center', gap: 6,
              borderBottom: `2px solid ${stage.dot}`, background: stage.bg,
            }}>
              <span style={{ width: 8, height: 8, borderRadius: '50%', background: stage.dot, display: 'inline-block' }} />
              <span style={{ fontSize: 11, fontWeight: 700, color: stage.color, textTransform: 'uppercase', letterSpacing: '0.05em' }}>
                {stage.label}
              </span>
              <span style={{ fontSize: 11, color: stage.color, opacity: 0.7, marginLeft: 'auto' }}>{items.length}</span>
            </div>
            {items.length === 0 && (
              <div style={{ padding: '8px 16px', fontSize: 12, color: '#d1d5db', fontStyle: 'italic' }}>—</div>
            )}
            {items.map(c => {
              const color  = semaphoreColor(c.last_customer_msg_at)
              const active = c.id === activeId
              return (
                <div
                  key={c.id}
                  onClick={() => onSelect(c)}
                  style={{
                    padding: '9px 16px', cursor: 'pointer', display: 'flex', gap: 8, alignItems: 'flex-start',
                    background: active ? '#eff6ff' : c.unread_count > 0 ? '#dcfce7' : 'transparent',
                    borderLeft: active ? '3px solid #2563eb' : c.unread_count > 0 ? '3px solid #16a34a' : '3px solid transparent',
                  }}
                >
                  <div style={{ marginTop: 5 }}><SemDot color={color} /></div>
                  <div style={{ flex: 1, minWidth: 0 }}>
                    <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                      <span style={{ fontWeight: c.unread_count > 0 ? 700 : 500, fontSize: 13, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                        {c.contact_name || `+${c.phone}`}
                      </span>
                      <span style={{ fontSize: 11, color: '#9ca3af', flexShrink: 0, marginLeft: 8 }}>{fmtTime(c.last_msg_at)}</span>
                    </div>
                    <div style={{ display: 'flex', alignItems: 'center', gap: 4, marginTop: 2 }}>
                      {c.last_msg_direction === 'out' && c.last_msg_status && (
                        <StatusIcon status={c.last_msg_status} direction="out" />
                      )}
                      <span style={{ fontSize: 12, color: '#6b7280', overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', flex: 1 }}>
                        {c.assigned_name ? `→ ${c.assigned_name}` : ''}
                      </span>
                      {c.unread_count > 0 && (
                        <span style={{ fontSize: 10, fontWeight: 700, background: '#16a34a', color: '#fff', borderRadius: 10, padding: '1px 6px', flexShrink: 0 }}>
                          {c.unread_count}
                        </span>
                      )}
                    </div>
                  </div>
                </div>
              )
            })}
          </div>
        )
      })}
    </div>
  )
}

// ── Avatar helper ─────────────────────────────────────────────────────────────
const AVATAR_COLORS = [
  '#1a73e8','#0f9d58','#f4511e','#7627bb','#d93025',
  '#00897b','#e37400','#c2185b','#5e35b1','#039be5',
]
function avatarColor(name: string): string {
  let h = 0
  for (let i = 0; i < name.length; i++) h = ((h << 5) - h + name.charCodeAt(i)) | 0
  return AVATAR_COLORS[Math.abs(h) % AVATAR_COLORS.length]
}
function avatarInitials(name: string): string {
  const parts = name.trim().split(/\s+/)
  if (parts.length >= 2) return (parts[0][0] + parts[1][0]).toUpperCase()
  return name.slice(0, 2).toUpperCase()
}
function ConvAvatar({ name, semColor }: { name: string; semColor: ReturnType<typeof semaphoreColor> }) {
  const bg  = avatarColor(name)
  const ini = avatarInitials(name)
  const ringMap = { green: '#22c55e', yellow: '#eab308', red: '#ef4444', gray: '#d1d5db' }
  return (
    <div style={{ position: 'relative', flexShrink: 0, width: 44, height: 44 }}>
      <div style={{
        width: 44, height: 44, borderRadius: '50%', background: bg,
        display: 'flex', alignItems: 'center', justifyContent: 'center',
        color: '#fff', fontSize: 15, fontWeight: 700, letterSpacing: 0.5,
        border: `2.5px solid ${ringMap[semColor]}`,
        boxSizing: 'border-box',
      }}>
        {ini}
      </div>
    </div>
  )
}

// ── List section ──────────────────────────────────────────────────────────────
function ConvSection({ title, items, activeId, onSelect, userId }: {
  title: string; items: Conversation[]; activeId: string | null
  onSelect: (c: Conversation) => void; userId: string
}) {
  if (items.length === 0) return null
  return (
    <div>
      <div style={{ padding: '10px 16px 4px', fontSize: 11, fontWeight: 600, color: '#9ca3af', textTransform: 'uppercase', letterSpacing: '0.05em' }}>
        {title} ({items.length})
      </div>
      {items.map(c => {
        const semColor   = semaphoreColor(c.last_customer_msg_at)
        const active     = c.id === activeId
        const unread     = c.unread_count > 0
        const pct        = convCompleteness(c)
        const incomplete = pct < 90
        const displayName = c.contact_name || `+${c.phone}`
        return (
          <div
            key={c.id}
            onClick={() => onSelect(c)}
            style={{
              padding: '8px 12px 8px 10px', cursor: 'pointer', display: 'flex', gap: 10, alignItems: 'center',
              background: active ? '#eff6ff' : 'transparent',
              borderLeft: active ? '3px solid #2563eb' : '3px solid transparent',
              borderBottom: '1px solid #f3f4f6',
            }}
          >
            {/* Avatar */}
            <ConvAvatar name={displayName} semColor={semColor} />

            {/* Content */}
            <div style={{ flex: 1, minWidth: 0 }}>
              {/* Row 1: name + timestamp */}
              <div style={{ display: 'flex', justifyContent: 'space-between', alignItems: 'center' }}>
                <div style={{ display: 'flex', alignItems: 'center', gap: 4, minWidth: 0 }}>
                  <span style={{ fontWeight: unread ? 700 : 500, color: '#111', fontSize: 13.5, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap' }}>
                    {displayName}
                  </span>
                  {incomplete && (
                    <span
                      title={`Ficha ${pct}% completa — faltan datos para cotizar`}
                      style={{ width: 6, height: 6, borderRadius: '50%', flexShrink: 0, background: pct < 50 ? '#ef4444' : '#f97316', display: 'inline-block' }}
                    />
                  )}
                  {c.wa_draft_quote_id && (
                    <span title="Cotización pendiente de aprobación" style={{ fontSize: 11, flexShrink: 0 }}>🤖</span>
                  )}
                </div>
                <span style={{ fontSize: 11, color: unread ? '#16a34a' : '#9ca3af', fontWeight: unread ? 600 : 400, flexShrink: 0, marginLeft: 8 }}>
                  {fmtTime(c.last_msg_at)}
                </span>
              </div>

              {/* Row 2: checkmarks + preview + badge */}
              <div style={{ display: 'flex', alignItems: 'center', gap: 3, marginTop: 2 }}>
                {c.last_msg_direction === 'out' && c.last_msg_status && (
                  <StatusIcon status={c.last_msg_status} direction="out" />
                )}
                <div style={{ fontSize: 12, color: unread ? '#111' : '#6b7280', fontWeight: unread ? 600 : 400, overflow: 'hidden', textOverflow: 'ellipsis', whiteSpace: 'nowrap', flex: 1 }}>
                  {c.assigned_to && c.assigned_to !== userId
                    ? <span style={{ color: '#9ca3af' }}>→ {c.assigned_name ?? 'Agente'}: </span>
                    : null}
                  {c.last_message || '—'}
                </div>
                {c.quotation_status === 'won' && (
                  <span style={{ fontSize: 10, fontWeight: 600, background: '#dcfce7', color: '#166534', borderRadius: 10, padding: '1px 6px', flexShrink: 0 }}>Ganada</span>
                )}
                {c.quotation_status === 'open' && (
                  <span style={{ fontSize: 10, fontWeight: 600, background: '#dbeafe', color: '#1e40af', borderRadius: 10, padding: '1px 6px', flexShrink: 0 }}>Abierta</span>
                )}
                {c.quotation_status === 'lost' && (
                  <span style={{ fontSize: 10, fontWeight: 600, background: '#f3f4f6', color: '#6b7280', borderRadius: 10, padding: '1px 6px', flexShrink: 0 }}>Perdida</span>
                )}
                {unread ? (
                  <span style={{
                    fontSize: 11, fontWeight: 700, background: '#16a34a', color: '#fff',
                    borderRadius: '50%', width: 20, height: 20, display: 'flex',
                    alignItems: 'center', justifyContent: 'center', flexShrink: 0,
                  }}>
                    {c.unread_count > 9 ? '9+' : c.unread_count}
                  </span>
                ) : (
                  <StagePill stage={c.stage ?? 'nuevo'} />
                )}
              </div>
            </div>
          </div>
        )
      })}
    </div>
  )
}

// ── Styles ────────────────────────────────────────────────────────────────────
function btnStyle(bg: string, disabled = false): React.CSSProperties {
  return {
    padding: '7px 14px', background: disabled ? '#e5e7eb' : bg, color: disabled ? '#9ca3af' : '#fff',
    border: 'none', borderRadius: 8, cursor: disabled ? 'not-allowed' : 'pointer',
    fontSize: 13, fontWeight: 500, whiteSpace: 'nowrap',
  }
}

function viewBtn(active: boolean): React.CSSProperties {
  return {
    padding: '4px 8px', border: '1px solid #e5e7eb', borderRadius: 6, cursor: 'pointer',
    background: active ? '#2563eb' : '#fff', color: active ? '#fff' : '#6b7280',
    fontSize: 14, lineHeight: 1,
  }
}

const selectStyle: React.CSSProperties = {
  width: '100%', padding: '6px 10px', border: '1px solid #e5e7eb', borderRadius: 6,
  fontSize: 12, color: '#374151', background: '#fff', outline: 'none', cursor: 'pointer',
}

const rightInputStyle: React.CSSProperties = {
  width: '100%', padding: '5px 8px', border: '1px solid #e5e7eb', borderRadius: 6,
  fontSize: 13, color: '#374151', background: '#fff', outline: 'none', fontFamily: 'inherit',
  boxSizing: 'border-box',
}
