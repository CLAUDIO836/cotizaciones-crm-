'use client'

import { useState, useEffect, useRef, useCallback } from 'react'
import { X, Send, MessageCircle, ExternalLink } from 'lucide-react'

// Rutas Next.js (mismo origen = sin CORS)
const API_CONV = '/api/wa/conv'
const API_SEND = '/api/wa/send'

type Msg = {
  id: string
  direction: 'in' | 'out'
  content: string
  msg_type?: string
  sender_type?: string
  created_at: string
}

type Conv = {
  id: string
  contact_name: string | null
  bot_active: boolean
  stage: string | null
}

interface Props {
  phone: string
  contactName: string
  convId?: string   // si ya se conoce, saltea el lookup por teléfono
  onClose: () => void
  onConvLoaded?: (convId: string) => void
}

function normalizePhone(raw: string): string {
  const digits = raw.replace(/\D/g, '')
  if (digits.startsWith('56') && digits.length >= 10) return digits
  if (digits.length === 8 || digits.length === 9) return `56${digits}`
  return digits
}

function formatTime(iso: string) {
  try {
    return new Date(iso).toLocaleString('es-CL', {
      hour: '2-digit', minute: '2-digit', day: '2-digit', month: '2-digit',
    })
  } catch { return '' }
}

export default function PanelChatWA({ phone, contactName, convId: initialConvId, onClose, onConvLoaded }: Props) {
  const [conv, setConv]       = useState<Conv | null | 'not_found'>('not_found')
  const [msgs, setMsgs]       = useState<Msg[]>([])
  const [text, setText]       = useState('')
  const [sending, setSending] = useState(false)
  const [loading, setLoading] = useState(true)
  const [error, setError]     = useState<string | null>(null)
  const bottomRef = useRef<HTMLDivElement>(null)
  const pollRef   = useRef<ReturnType<typeof setInterval> | null>(null)
  const normalized = normalizePhone(phone)

  async function fetchConv() {
    try {
      const r = await fetch(`${API_CONV}?phone=${encodeURIComponent(normalized)}`)
      const j = await r.json()
      setConv(j.data ?? 'not_found')
      return j.data as Conv | null
    } catch { return null }
  }

  async function fetchMsgs(convId: string) {
    try {
      const r = await fetch(`${API_CONV}?conv_id=${encodeURIComponent(convId)}`)
      const j = await r.json()
      const list: Msg[] = j.data?.messages ?? []
      setMsgs(list)
    } catch {}
  }

  const load = useCallback(async () => {
    setLoading(true)
    if (initialConvId) {
      setConv({ id: initialConvId, contact_name: contactName, bot_active: false, stage: null })
      await fetchMsgs(initialConvId)
      onConvLoaded?.(initialConvId)
    } else {
      const c = await fetchConv()
      if (c?.id) {
        await fetchMsgs(c.id)
        onConvLoaded?.(c.id)
      }
    }
    setLoading(false)
  }, [normalized, initialConvId])

  useEffect(() => {
    load()
    return () => { if (pollRef.current) clearInterval(pollRef.current) }
  }, [load])

  // Poll mensajes cada 6s si hay conversación
  useEffect(() => {
    if (!conv || conv === 'not_found') return
    pollRef.current = setInterval(async () => {
      await fetchMsgs((conv as Conv).id)
    }, 6000)
    return () => { if (pollRef.current) clearInterval(pollRef.current) }
  }, [conv])

  // Scroll al último mensaje
  useEffect(() => {
    bottomRef.current?.scrollIntoView({ behavior: 'smooth' })
  }, [msgs])

  async function sendMsg() {
    if (!text.trim() || sending) return
    setSending(true)
    setError(null)
    try {
      const r = await fetch(API_SEND, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ phone: normalized, text: text.trim() }),
      })
      // Parsear JSON de forma segura
      let j: Record<string, unknown> = {}
      try { j = await r.json() } catch { /* respuesta no-JSON */ }

      if (!r.ok) {
        const msg = (j.error ?? j.message ?? `Error ${r.status}`) as string
        // Error 24h WhatsApp: ventana de conversación cerrada
        if (r.status === 400 && String(msg).includes('131047')) {
          setError('Ventana de 24h cerrada — el cliente debe escribir primero')
        } else {
          setError(msg)
        }
        return
      }
      setText('')
      // Preferir conv_id retornado por el servidor (disponible incluso si era conversación nueva)
      const serverConvId = (j as Record<string, unknown>).data
        ? ((j as Record<string, unknown>).data as Record<string, unknown>)?.conv_id as string | null
        : null
      const knownId = serverConvId ?? (conv && conv !== 'not_found' ? (conv as Conv).id : null)
      if (knownId) {
        if (conv === 'not_found') {
          setConv({ id: knownId, contact_name: contactName, bot_active: false, stage: null })
          onConvLoaded?.(knownId)
        }
        await fetchMsgs(knownId)
      } else {
        const c = await fetchConv()
        if (c?.id) await fetchMsgs(c.id)
      }
    } catch (e) {
      setError(`Sin conexión: ${e instanceof Error ? e.message : 'intenta de nuevo'}`)
    } finally {
      setSending(false)
    }
  }

  return (
    <div className="fixed inset-0 z-50 flex justify-end" onClick={e => { if (e.target === e.currentTarget) onClose() }}>
      {/* Fondo semiopaco */}
      <div className="absolute inset-0 bg-black/30" onClick={onClose} />

      {/* Panel */}
      <div className="relative z-10 w-full max-w-sm h-full bg-white shadow-2xl flex flex-col">

        {/* Header */}
        <div className="flex items-center gap-3 px-4 py-3 border-b" style={{ background: '#25D366' }}>
          <MessageCircle className="w-5 h-5 text-white flex-shrink-0" />
          <div className="flex-1 min-w-0">
            <div className="text-white font-semibold text-sm truncate">{contactName}</div>
            <div className="text-green-100 text-xs">{phone}</div>
          </div>
          {conv && conv !== 'not_found' && (
            <a
              href={`/bandeja?conv=${(conv as Conv).id}`}
              target="_blank"
              rel="noopener noreferrer"
              className="text-white hover:text-green-100 flex-shrink-0"
              title="Abrir en Bandeja WA"
            >
              <ExternalLink className="w-4 h-4" />
            </a>
          )}
          <button onClick={onClose} className="text-white hover:text-green-100 flex-shrink-0">
            <X className="w-5 h-5" />
          </button>
        </div>

        {/* Body: mensajes */}
        <div className="flex-1 overflow-y-auto p-3 space-y-2" style={{ background: '#ece5dd' }}>
          {loading && (
            <div className="flex items-center justify-center h-32 text-sm text-gray-500">
              Cargando conversación…
            </div>
          )}

          {!loading && conv === 'not_found' && msgs.length === 0 && (
            <div className="flex flex-col items-center justify-center h-32 gap-2 text-center">
              <MessageCircle className="w-8 h-8 text-gray-300" />
              <p className="text-sm text-gray-500">Sin conversación WA previa</p>
              <p className="text-xs text-gray-400">Escribe un mensaje para iniciar el chat</p>
            </div>
          )}

          {!loading && msgs.map((m) => (
            <div key={m.id} className={`flex ${m.direction === 'out' ? 'justify-end' : 'justify-start'}`}>
              <div className={`max-w-[80%] rounded-xl px-3 py-2 text-sm shadow-sm ${
                m.direction === 'out'
                  ? 'bg-[#dcf8c6] text-gray-900 rounded-br-sm'
                  : 'bg-white text-gray-900 rounded-bl-sm'
              }`}>
                <p className="whitespace-pre-wrap break-words leading-snug">{m.content}</p>
                <p className="text-[10px] text-gray-400 mt-0.5 text-right">{formatTime(m.created_at)}</p>
              </div>
            </div>
          ))}

          <div ref={bottomRef} />
        </div>

        {/* Error */}
        {error && (
          <div className="px-4 py-2 bg-red-50 border-t border-red-100 text-xs text-red-600">
            ⚠ {error}
          </div>
        )}

        {/* Input */}
        <div className="border-t bg-white px-3 py-2 flex items-end gap-2">
          <textarea
            value={text}
            onChange={e => setText(e.target.value)}
            onKeyDown={e => { if (e.key === 'Enter' && !e.shiftKey) { e.preventDefault(); sendMsg() } }}
            placeholder="Escribe un mensaje…"
            rows={2}
            className="flex-1 resize-none rounded-2xl border border-gray-200 px-3 py-2 text-sm focus:outline-none focus:border-green-400 leading-snug"
          />
          <button
            onClick={sendMsg}
            disabled={!text.trim() || sending}
            className="w-9 h-9 flex items-center justify-center rounded-full text-white transition-colors disabled:opacity-40 flex-shrink-0"
            style={{ background: '#25D366' }}
            title="Enviar"
          >
            <Send className="w-4 h-4" />
          </button>
        </div>
      </div>
    </div>
  )
}
