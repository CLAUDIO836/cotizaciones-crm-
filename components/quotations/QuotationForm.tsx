'use client'

import { useState, useEffect, useRef } from 'react'
import { useRouter } from 'next/navigation'
import { toast } from 'sonner'
import { Button } from '@/components/ui/button'
import { Input } from '@/components/ui/input'
import { Label } from '@/components/ui/label'
import { Textarea } from '@/components/ui/textarea'
import { Select, SelectContent, SelectItem, SelectTrigger, SelectValue } from '@/components/ui/select'
import { formatCLP } from '@/lib/utils'
import { Plus, Trash2 } from 'lucide-react'
import ClientRutSearch from '@/components/clients/ClientRutSearch'
import TarifaPanel from '@/components/quotations/TarifaPanel'
import { tomarHandoff, formatoPorCodigo, CODIGO_FORMATO, type TarifaRef } from '@/lib/cotizador-handoff'

const DIAS_ES = ['Domingo', 'Lunes', 'Martes', 'Miércoles', 'Jueves', 'Viernes', 'Sábado']

function diaSemana(isoDatetime: string): string {
  if (!isoDatetime) return ''
  const d = new Date(isoDatetime)
  if (isNaN(d.getTime())) return ''
  // parse local date without timezone shift
  const [datePart] = isoDatetime.split('T')
  const [y, m, day] = datePart.split('-').map(Number)
  const local = new Date(y, m - 1, day)
  return DIAS_ES[local.getDay()]
}

// ── Google Places autocomplete (via server proxy) ────────────────────────────
interface PlacePrediction { description: string; place_id: string }

function AddressInput({ value, onChange, placeholder }: {
  value: string
  onChange: (address: string, lat?: number, lng?: number, placeId?: string) => void
  placeholder?: string
}) {
  const [query, setQuery] = useState(value)
  const [suggestions, setSuggestions] = useState<PlacePrediction[]>([])
  const [open, setOpen] = useState(false)
  const timer = useRef<ReturnType<typeof setTimeout>>(undefined)

  useEffect(() => { setQuery(value) }, [value])

  function handleChange(e: React.ChangeEvent<HTMLInputElement>) {
    const v = e.target.value
    setQuery(v)
    onChange(v)
    clearTimeout(timer.current)
    if (v.length < 3) { setSuggestions([]); setOpen(false); return }
    timer.current = setTimeout(async () => {
      try {
        const res = await fetch(`/api/places?input=${encodeURIComponent(v)}`)
        const data = await res.json()
        if (data.predictions?.length > 0) {
          setSuggestions(data.predictions.map((p: { description: string; place_id: string }) => ({
            description: p.description,
            place_id: p.place_id,
          })))
          setOpen(true)
        } else {
          setSuggestions([]); setOpen(false)
        }
      } catch { setSuggestions([]); setOpen(false) }
    }, 350)
  }

  async function select(pred: PlacePrediction) {
    setQuery(pred.description)
    onChange(pred.description)
    setSuggestions([]); setOpen(false)
    try {
      const res = await fetch(`/api/places?place_id=${encodeURIComponent(pred.place_id)}`)
      const data = await res.json()
      const loc = data.result?.geometry?.location
      if (loc) onChange(pred.description, loc.lat, loc.lng, pred.place_id)
    } catch { /* lat/lng opcional */ }
  }

  return (
    <div className="relative">
      <Input
        value={query}
        onChange={handleChange}
        onBlur={() => setTimeout(() => setOpen(false), 150)}
        placeholder={placeholder}
      />
      {open && suggestions.length > 0 && (
        <div className="absolute z-50 w-full bg-white border rounded-lg shadow-lg mt-1 max-h-52 overflow-y-auto">
          {suggestions.map(p => (
            <button key={p.place_id} type="button"
              className="w-full text-left px-3 py-2 text-sm hover:bg-gray-50 border-b last:border-0"
              onMouseDown={() => select(p)}>
              {p.description}
            </button>
          ))}
        </div>
      )}
    </div>
  )
}


// ────────────────────────────────────────────────────────────────────────────

interface Client {
  id: string; name: string; rut?: string
  contacto?: string; telefono_fijo?: string; telefono_celular?: string; email?: string
}
interface Pipeline { id: string; name: string; color: string }
interface Item {
  codigo: string
  description: string
  pasajeros: number
  quantity: number
  unit_price: number
  // campos extra para Traslado Diario (UI-only, se serializan en description)
  ruta_nombre?: string
  desde_item?: string
  hasta_item?: string
  hora_salida_item?: string
  hora_retorno_item?: string
  tiene_paradas?: boolean
  obs_paradas?: string
  // cálculo del tarifario que respalda el precio (UI-only, no se envía al servidor)
  tarifa?: TarifaRef
}

// Parsear description si viene serializada como JSON para modo Diario
function parseItemDescription(item: Item): Item {
  try {
    const parsed = JSON.parse(item.description)
    if (parsed && typeof parsed === 'object' && parsed.__diario) {
      return {
        ...item,
        ruta_nombre: parsed.ruta ?? '',
        desde_item: parsed.desde ?? '',
        hasta_item: parsed.hasta ?? '',
        hora_salida_item: parsed.hora_salida ?? '',
        hora_retorno_item: parsed.hora_retorno ?? '',
        tiene_paradas: parsed.tiene_paradas ?? false,
        obs_paradas: parsed.obs_paradas ?? '',
        description: item.description, // mantener raw para el server
      }
    }
  } catch { /* description normal */ }
  return item
}

// Serializar campos diario a description JSON
function serializeItemDescription(item: Item): string {
  if (item.ruta_nombre !== undefined) {
    return JSON.stringify({
      __diario: true,
      ruta: item.ruta_nombre ?? '',
      desde: item.desde_item ?? '',
      hasta: item.hasta_item ?? '',
      hora_salida: item.hora_salida_item ?? '',
      hora_retorno: item.hora_retorno_item ?? '',
      tiene_paradas: item.tiene_paradas ?? false,
      obs_paradas: item.obs_paradas ?? '',
    })
  }
  return item.description
}

interface Seller { id: string; name: string; email?: string }
interface Company { id: string; name: string }

const SER_EDUCACIONALES_ID = '12'

interface Props {
  clients: Client[]
  pipelines?: Pipeline[]
  sellers?: Seller[]
  companies?: Company[]
  userId: string
  prefilledPhone?: string
  prefilledName?: string
  prefilledRUT?: string
  prefilledEmail?: string
  prefilledService?: string
  prefilledOrigin?: string
  prefilledOriginPlaceId?: string
  prefilledDestination?: string
  prefilledDestinationPlaceId?: string
  prefilledDestinationLat?: number
  prefilledDestinationLng?: number
  prefilledKm?: number
  prefilledDate?: string
  prefilledHoraSalida?: string
  prefilledHoraRetorno?: string
  prefilledPassengers?: number
  prefilledVehicle?: string
  prefilledLeadId?: string
  quotation?: {
    id: string
    number?: string
    client_id: string
    client_name?: string
    client_rut?: string
    contact_id?: string | null
    vendedor_id?: string
    company_id?: string
    pipeline_id?: string
    etapa?: string
    vehicle_type?: string
    issue_date: string
    expiry_date?: string
    desde?: string
    hasta?: string
    fecha_salida?: string
    fecha_destino?: string
    descuento_pct?: number
    observaciones?: string
    notes?: string
    terms?: string
    tax_pct: number
    total?: number
    subtotal?: number
    items: Item[]
    clients?: { email?: string; telefono_celular?: string }
    pipedrive_deal_id?: string | null
    periodo_label?: string | null
  }
  isStaging?: boolean
}

const VEHICLES_CCL = [
  { key: 'bus',     label: 'Bus (40–45 pax)',     img: '/vehicles/bus-real.png',     desc: 'Servicio de transporte en Bus (40–45 pasajeros)' },
  { key: 'taxibus', label: 'Taxibús (25–33 pax)', img: '/vehicles/taxibus-real.png', desc: 'Servicio de transporte en Taxibús (25–33 pasajeros)' },
  { key: 'minibus', label: 'Minibús (14–19 pax)', img: '/vehicles/minibus-real.png', desc: 'Servicio de transporte en Minibús (14–19 pasajeros)' },
  { key: 'minivan', label: 'Minivan (7–11 pax)',  img: '/vehicles/minivan-real.png', desc: 'Servicio de transporte en Minivan (7–11 pasajeros)' },
]

const VEHICLES_TKS = [
  { key: 'bus',     label: 'Bus (40–60 pax)',     img: '/vehicles/tks-bus-grande.jpg', desc: 'Servicio de transporte en Bus (40–60 pasajeros) – Flota 2009 al 2016' },
  { key: 'taxibus', label: 'Taxibús (25–33 pax)', img: '/vehicles/tks-bus.jpg',        desc: 'Servicio de transporte en Taxibús (25–33 pasajeros) – Flota 2014 al 2018' },
  { key: 'minibus', label: 'Minibús (14–19 pax)', img: '/vehicles/tks-taxibus.jpg',    desc: 'Servicio de transporte en Minibús (14–19 pasajeros) – Flota 2014 al 2026' },
  { key: 'minivan', label: 'Minivan (7–10 pax)',  img: '/vehicles/tks-minivan.jpg',    desc: 'Servicio de transporte en Minivan (7–10 pasajeros) – Flota 2014 al 2026' },
]

// Códigos de vehículo para Traslado Diario (selector por ítem)
const VEHICLE_CODES = [
  { code: 'B45', label: 'Bus 45 pax' },
  { code: 'T30', label: 'Taxibús 30 pax' },
  { code: 'T25', label: 'Taxibús 25 pax' },
  { code: 'B40', label: 'Bus 40 pax' },
  { code: 'B33', label: 'Bus 33 pax' },
  { code: 'B25', label: 'Bus 25 pax' },
  { code: 'M19', label: 'Minibús 19 pax' },
  { code: 'M17', label: 'Minibús 17 pax' },
  { code: 'M15', label: 'Minibús 15 pax' },
  { code: 'M10', label: 'Minibús 10 pax' },
  { code: 'V11', label: 'Van 11 pax' },
  { code: 'V10', label: 'Van 10 pax' },
  { code: 'V9',  label: 'Van 9 pax' },
  { code: 'V7',  label: 'Van 7 pax' },
]

const ETAPAS = [
  { key: 'lead',        label: 'Lead' },
  { key: 'contactado',  label: 'Contactado' },
  { key: 'cotizacion',  label: 'Cotización' },
  { key: 'negociacion', label: 'Negociación' },
  { key: 'cierre',      label: 'Cierre' },
]

const DEFAULT_ITEM: Item = { codigo: '', description: '', pasajeros: 0, quantity: 1, unit_price: 0 }
const DEFAULT_DIARIO_ITEM: Item = {
  codigo: '', description: '', pasajeros: 0, quantity: 21, unit_price: 0,
  ruta_nombre: '', desde_item: '', hasta_item: '', hora_salida_item: '', hora_retorno_item: '', tiene_paradas: false, obs_paradas: '',
}

export default function QuotationForm({ clients, pipelines = [], sellers = [], companies = [], userId, quotation, isStaging = false, prefilledPhone, prefilledName, prefilledRUT, prefilledEmail, prefilledService, prefilledOrigin, prefilledOriginPlaceId, prefilledDestination, prefilledDestinationPlaceId, prefilledDestinationLat, prefilledDestinationLng, prefilledKm, prefilledDate, prefilledHoraSalida, prefilledHoraRetorno, prefilledPassengers, prefilledVehicle, prefilledLeadId }: Props) {
  const router = useRouter()
  const [loading, setLoading] = useState(false)

  // Datos base
  const [clientId, setClientId] = useState(quotation?.client_id ?? '')
  const [pipelineId, setPipelineId] = useState(quotation?.pipeline_id ?? '')
  const [etapa, setEtapa] = useState(quotation?.etapa ?? 'lead')
  const [vehicleType, setVehicleType] = useState(quotation?.vehicle_type ?? '')
  const [issueDate, setIssueDate] = useState(quotation?.issue_date ?? new Date().toISOString().split('T')[0])
  const [expiryDate, setExpiryDate] = useState(quotation?.expiry_date ?? '')
  const [taxPct, setTaxPct] = useState(quotation?.tax_pct ?? 0)
  const [descuentoPct, setDescuentoPct] = useState(quotation?.descuento_pct ?? 0)
  const [descuentoAmtStr, setDescuentoAmtStr] = useState('')

  // Ruta / servicio
  const [desde, setDesde] = useState(quotation?.desde ?? '')
  const [hasta, setHasta] = useState(quotation?.hasta ?? '')
  const [desdePlaceId, setDesdePlaceId] = useState<string>()
  const [hastaPlaceId, setHastaPlaceId] = useState<string>()
  const [hastaLat, setHastaLat] = useState<number>()
  const [hastaLng, setHastaLng] = useState<number>()
  const [vespucio, setVespucio] = useState<boolean | null>(null)
  const [distanciaKm, setDistanciaKm] = useState<number | null>(null)
  const [duracionText, setDuracionText] = useState<string | null>(null)

  // Pre-fill desde WhatsApp
  useEffect(() => {
    const hasWaData = prefilledPhone || prefilledName || prefilledRUT || prefilledEmail
    if (hasWaData) setShowNewClient(true)
    if (prefilledPhone) setNewClientCelular(prefilledPhone)
    if (prefilledName) setNewClientName(prefilledName)
    if (prefilledRUT) setNewClientRut(prefilledRUT)
    if (prefilledEmail) setNewClientEmail(prefilledEmail)
    if (prefilledOrigin)              setDesde(prefilledOrigin)
    if (prefilledOriginPlaceId)       setDesdePlaceId(prefilledOriginPlaceId)
    if (prefilledDestination)         setHasta(prefilledDestination)
    if (prefilledDestinationPlaceId)  setHastaPlaceId(prefilledDestinationPlaceId)
    if (prefilledDestinationLat)      setHastaLat(prefilledDestinationLat)
    if (prefilledDestinationLng)      setHastaLng(prefilledDestinationLng)
    if (prefilledKm)                  setDistanciaKm(prefilledKm)
    // Si no hay place_ids pero sí texto de ruta, geocodificar desde aquí (evita race condition)
    if (!prefilledOriginPlaceId && !prefilledDestinationPlaceId
        && prefilledOrigin && prefilledDestination) {
      Promise.all([
        fetch(`/api/places?input=${encodeURIComponent(prefilledOrigin)}`).then(r => r.json()),
        fetch(`/api/places?input=${encodeURIComponent(prefilledDestination)}`).then(r => r.json()),
      ]).then(([resD, resH]) => {
        const pidD = resD.predictions?.[0]?.place_id
        const pidH = resH.predictions?.[0]?.place_id
        if (pidD) setDesdePlaceId(pidD)
        if (pidH) setHastaPlaceId(pidH)
      }).catch(() => {})
    }
    if (prefilledDate) setFechaSalida(prefilledDate + 'T08:00')
    if (prefilledVehicle) {
      // Normalizar: "Bus 45", "minibus", "taxibus", etc. → clave del selector
      const v = prefilledVehicle.toLowerCase().replace(/[^a-z]/g, '')
      if (v.startsWith('taxibus') || v.startsWith('taxib')) setVehicleType('taxibus')
      else if (v.startsWith('minibus') || v.startsWith('minib')) setVehicleType('minibus')
      else if (v.startsWith('minivan') || v.startsWith('van')) setVehicleType('minivan')
      else if (v.startsWith('bus') || v.startsWith('b4') || v.startsWith('b3')) setVehicleType('bus')
    }
    if (prefilledPassengers && prefilledPassengers > 0) {
      setItems(prev => prev.map((item, i) => i === 0 ? { ...item, pasajeros: prefilledPassengers! } : item))
    }
    if (prefilledHoraSalida || prefilledHoraRetorno) {
      setItems(prev => prev.map((item, i) => i === 0 ? {
        ...item,
        ...(prefilledHoraSalida  ? { hora_salida_item:  prefilledHoraSalida }  : {}),
        ...(prefilledHoraRetorno ? { hora_retorno_item: prefilledHoraRetorno } : {}),
      } : item))
    }
  }, []) // eslint-disable-line react-hooks/exhaustive-deps

  // Check Vespucio cuando pipeline = SER_EDUCACIONALES y hay coordenadas de destino
  useEffect(() => {
    if (pipelineId !== SER_EDUCACIONALES_ID || !hastaLat || !hastaLng) {
      setVespucio(null)
      return
    }
    fetch(`/api/geo/vespucio?lat=${hastaLat}&lng=${hastaLng}`)
      .then(r => r.json())
      .then(d => setVespucio(d.inside ?? null))
      .catch(() => setVespucio(null))
  }, [pipelineId, hastaLat, hastaLng])

  useEffect(() => {
    if (!desdePlaceId || !hastaPlaceId) { setDistanciaKm(null); setDuracionText(null); return }
    fetch(`/api/places?origin=${encodeURIComponent(desdePlaceId)}&destination=${encodeURIComponent(hastaPlaceId)}`)
      .then(r => r.json())
      .then(d => {
        if (d.distance_m) {
          setDistanciaKm(Math.round(d.distance_m / 1000))
          setDuracionText(d.duration_text ?? null)
        }
      })
      .catch(() => { setDistanciaKm(null); setDuracionText(null) })
  }, [desdePlaceId, hastaPlaceId])

  // Al editar: geocodificar desde/hasta si no tienen placeId (vienen como texto de la BD)
  useEffect(() => {
    if (desdePlaceId && hastaPlaceId) return   // ya tienen placeId, no hacer nada
    if (!desde || !hasta) return
    async function geocodificarRuta() {
      try {
        const [resD, resH] = await Promise.all([
          fetch(`/api/places?input=${encodeURIComponent(desde)}`).then(r => r.json()),
          fetch(`/api/places?input=${encodeURIComponent(hasta)}`).then(r => r.json()),
        ])
        const pidD = resD.predictions?.[0]?.place_id
        const pidH = resH.predictions?.[0]?.place_id
        if (pidD) setDesdePlaceId(pidD)
        if (pidH) setHastaPlaceId(pidH)
      } catch { /* silencioso */ }
    }
    geocodificarRuta()
  }, []) // eslint-disable-line react-hooks/exhaustive-deps
  const [fechaSalida, setFechaSalida] = useState(quotation?.fecha_salida?.slice(0, 16) ?? '')
  const [fechaDestino, setFechaDestino] = useState(quotation?.fecha_destino?.slice(0, 16) ?? '')

  // Textos
  const [observaciones, setObservaciones] = useState(quotation?.observaciones ?? '')
  const [notes, setNotes] = useState(quotation?.notes ?? '')
  const [terms, setTerms] = useState(quotation?.terms ?? '')

  // Detectar si el pipeline inicial ya es Diario (para el item por defecto)
  const initialIsDiario = pipelines.find(p => p.id === (quotation?.pipeline_id ?? ''))?.name?.toLowerCase().includes('diario') ?? false

  // Ítems (parsear description JSON si viene de modo Diario)
  const [items, setItems] = useState<Item[]>(() => {
    if (quotation?.items?.length) {
      return quotation.items.map(parseItemDescription)
    }
    // Cotización de backfill: tiene total pero sin items → preservar el monto
    if (quotation && Number(quotation.total) > 0) {
      const base = initialIsDiario ? { ...DEFAULT_DIARIO_ITEM } : { ...DEFAULT_ITEM }
      const subtotalBase = Number(quotation.subtotal) || Number(quotation.total)
      return [{ ...base, description: base.description || 'Servicio de transporte', unit_price: subtotalBase }]
    }
    return [initialIsDiario ? { ...DEFAULT_DIARIO_ITEM } : { ...DEFAULT_ITEM }]
  })

  const [companyId, setCompanyId] = useState(() => quotation?.company_id ?? (companies.length === 1 ? companies[0].id : ''))
  const [contactId, setContactId] = useState<string | null>(quotation?.contact_id ?? null)

  // Auto-calcular fecha de vencimiento según embudo
  useEffect(() => {
    if (!issueDate) return
    const pipeline = pipelines.find(p => p.id === pipelineId)
    const days = pipeline?.name?.toLowerCase().includes('traslado diario') ? 15 : 5
    const d = new Date(issueDate)
    d.setDate(d.getDate() + days)
    setExpiryDate(d.toISOString().split('T')[0])
  }, [pipelineId, issueDate]) // eslint-disable-line react-hooks/exhaustive-deps

  const [selectedUserId, setSelectedUserId] = useState(quotation?.vendedor_id ?? '')
  // Datos que vienen del Cotizador
  const [autorizacionId, setAutorizacionId] = useState<string | undefined>()
  const [clienteCotizador, setClienteCotizador] = useState<{ id: string; name: string; rut?: string; contactId: string | null } | null>(null)

  // Nuevo cliente inline
  const [newClientTipo, setNewClientTipo] = useState<'natural' | 'empresa' | 'colegio'>('natural')
  const [newClientName, setNewClientName] = useState('')        // persona natural: nombre + apellido / empresa: nombre del contacto
  const [newClientRut, setNewClientRut] = useState('')          // RUT persona natural
  const [newClientEmpresaNombre, setNewClientEmpresaNombre] = useState('') // nombre de la empresa
  const [newClientEmpresaRut, setNewClientEmpresaRut] = useState('')        // RUT de la empresa
  const [newClientContacto, setNewClientContacto] = useState('')
  const [newClientTelFijo, setNewClientTelFijo] = useState('')
  const [newClientCelular, setNewClientCelular] = useState('')
  const [newClientEmail, setNewClientEmail] = useState('')
  const [showNewClient, setShowNewClient] = useState(false)

  // Prellenado desde el Cotizador: todos los datos pasan tal cual a la cotización.
  // sessionStorage solo existe en el navegador, por eso se lee al montar.
  useEffect(() => {
    if (quotation) return
    const h = tomarHandoff()
    if (!h) return
    /* eslint-disable react-hooks/set-state-in-effect */
    if (h.companyId) setCompanyId(h.companyId)
    if (h.sellerId) setSelectedUserId(h.sellerId)
    setClientId(h.clientId)
    setContactId(h.contactId)
    setClienteCotizador({ id: h.clientId, name: h.clientName, rut: h.clientRut, contactId: h.contactId })
    setPipelineId(h.pipelineId)
    if (h.tarifa.servicio === 'salida') setVehicleType(h.vehicleType)
    setDesde(h.desde)
    setHasta(h.hasta)
    if (h.destinoLat !== undefined) setHastaLat(h.destinoLat)
    if (h.destinoLng !== undefined) setHastaLng(h.destinoLng)
    setDistanciaKm(h.km)
    setFechaSalida(h.fechaSalida)
    setFechaDestino(h.fechaRetorno)
    setTaxPct(0)
    setDescuentoPct(0)
    setObservaciones(h.observaciones)
    setItems([{ ...h.item, tarifa: h.tarifa }])
    setAutorizacionId(h.autorizacionId)
    /* eslint-enable react-hooks/set-state-in-effect */
    toast.success('Datos traídos desde el Cotizador')
  }, []) // eslint-disable-line react-hooks/exhaustive-deps

  // ¿Es embudo Traslado Diario?
  const isDiario = pipelines.find(p => p.id === pipelineId)?.name?.toLowerCase().includes('diario') ?? false

  // Servicio Mensual Fijo: período y deal existente en Pipedrive
  const [periodoLabel, setPeriodoLabel] = useState(quotation?.periodo_label ?? '')
  const [pipedriveDealIdState, setPipedriveDealIdState] = useState(quotation?.pipedrive_deal_id ?? '')

  const subtotalNeto = items.reduce((s, i) => s + i.quantity * i.unit_price, 0)
  const descuentoAmt = subtotalNeto * (descuentoPct / 100)
  const baseConDescuento = subtotalNeto - descuentoAmt
  const taxAmount = baseConDescuento * (taxPct / 100)
  const total = baseConDescuento + taxAmount
  const totalAnual = baseConDescuento * 12

  // Formato del tarifario para el panel: el del último ítem o el de la tarjeta de vehículo
  const ultimoItem = items[items.length - 1]
  const formatoPanel = ultimoItem?.tarifa?.formato ?? formatoPorCodigo(ultimoItem?.codigo)
    ?? ({ bus: 'bus45', taxibus: 'taxibus30', minibus: 'minibus19', minivan: 'van11' } as const)[vehicleType as 'bus'] ?? 'bus45'

  function updateItem(idx: number, field: keyof Item, value: string | number) {
    setItems(prev => prev.map((item, i) => i === idx ? { ...item, [field]: value } : item))
  }
  function updateItemStr(idx: number, field: keyof Item, value: string | boolean) {
    setItems(prev => prev.map((item, i) => i === idx ? { ...item, [field]: value } : item))
  }

  async function createNewClient(): Promise<{ id: string; contactId: string | null } | null> {
    if (newClientTipo === 'natural') {
      const palabras = newClientName.trim().split(/\s+/)
      if (palabras.length < 2) { toast.error('Escribe nombre Y apellido (mínimo dos palabras)'); return null }
      if (!newClientRut.trim()) { toast.error('El RUT del cliente es obligatorio'); return null }
      if (!newClientCelular.trim()) { toast.error('El celular del cliente es obligatorio'); return null }
      if (!newClientEmail.trim()) { toast.error('El email del cliente es obligatorio'); return null }
      const res = await fetch('/api/clients', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: newClientName.trim(),
          rut: newClientRut.trim(),
          telefono_celular: newClientCelular.trim(),
          email: newClientEmail.trim(),
          tipo: 'natural',
        }),
      })
      const json = await res.json()
      if (!res.ok) {
        if (res.status === 409 && json.existing_client?.id) {
          // Cliente ya existe: cargarlo directamente en vez de pedir que lo busquen
          toast.success(`Cliente ya registrado — cargando datos de "${json.existing_client.name}"`)
          const existingId = json.existing_client.id as string
          // Obtener contactos del cliente existente
          let contactId: string | null = null
          try {
            const rExist = await fetch(`/api/clients?id=${existingId}`)
            const jExist = await rExist.json()
            const contacts = jExist?.data?.contacts ?? []
            if (contacts.length === 1) contactId = contacts[0].id
            else if (contacts.length === 0) {
              // Sin contacto: crear uno con los datos del form
              const resC = await fetch('/api/clients', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify({
                  _action: 'create_contact',
                  client_id: existingId,
                  name: newClientName.trim(),
                  email: newClientEmail.trim() || null,
                  phone_mobile: newClientCelular.trim() || null,
                }),
              })
              const jC = await resC.json()
              contactId = jC.data?.id ?? null
            }
          } catch { /* no bloquear */ }
          return { id: existingId, contactId }
        }
        toast.error(json.message ?? json.error ?? 'Error al crear cliente')
        return null
      }
      const clientId = json.data?.id ?? null
      if (!clientId) return null
      // Para persona natural, la persona misma es el contacto — crearlo automáticamente
      let contactId: string | null = null
      try {
        const resC = await fetch('/api/clients', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({
            _action: 'create_contact',
            client_id: clientId,
            name: newClientName.trim(),
            email: newClientEmail.trim() || null,
            phone_mobile: newClientCelular.trim() || null,
          }),
        })
        const jsonC = await resC.json()
        contactId = jsonC.data?.id ?? null
      } catch { /* no bloquear si falla el contacto */ }
      return { id: clientId, contactId }
    } else {
      // Empresa o Colegio (mismo formulario)
      if (!newClientEmpresaNombre.trim()) { toast.error('Escribe el nombre de la organización'); return null }
      if (!newClientEmpresaRut.trim()) { toast.error('El RUT es obligatorio'); return null }
      if (!newClientName.trim()) { toast.error('Escribe el nombre del contacto'); return null }
      if (!newClientCelular.trim()) { toast.error('El celular del contacto es obligatorio'); return null }
      if (!newClientEmail.trim()) { toast.error('El email del contacto es obligatorio'); return null }
      const res = await fetch('/api/clients', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          name: newClientEmpresaNombre.trim(),
          rut: newClientEmpresaRut.trim(),
          contacto: newClientName.trim(),
          telefono_celular: newClientCelular.trim(),
          email: newClientEmail.trim(),
          tipo: newClientTipo,
        }),
      })
      const json = await res.json()
      if (!res.ok) {
        if (res.status === 409 && json.existing_client) {
          toast.error(`Este RUT ya está registrado para "${json.existing_client.name}". Búscalo por RUT en el campo de arriba.`)
        } else {
          toast.error(json.message ?? json.error ?? 'Error al crear cliente')
        }
        return null
      }
      return { id: json.data?.id ?? null, contactId: null }
    }
  }

  // Los precios calculados con el tarifario no pueden quedar bajo el mínimo sin aprobación
  async function revisarPrecios(): Promise<string | null> {
    let autz: { status: string; precio_solicitado: number | null } | null | undefined
    for (const [idx, item] of items.entries()) {
      if (!item.tarifa) continue
      let r
      try {
        const res = await fetch('/api/tarifa', {
          method: 'POST',
          headers: { 'Content-Type': 'application/json' },
          body: JSON.stringify({ ...item.tarifa, precioPropuesto: item.unit_price }),
        })
        r = (await res.json()).data
      } catch { return 'No se pudo revisar el precio con el tarifario. Intenta de nuevo.' }
      const p = r?.propuesta
      if (!p || !p.requiereAprobacion) continue
      const nombre = `Ítem ${idx + 1}`
      if (!p.permitido) return `${nombre}: el precio queda bajo el piso del tarifario y no se puede ofrecer.`
      if (autz === undefined) {
        autz = null
        if (autorizacionId) {
          try {
            const res = await fetch(`/api/autorizaciones?id=${autorizacionId}`, { cache: 'no-store' })
            if (res.ok) autz = (await res.json()).data
          } catch { /* sin autorización verificable */ }
        }
      }
      const cubre = autz?.status === 'aprobada' && (autz.precio_solicitado === null || item.unit_price >= autz.precio_solicitado)
      if (!cubre) {
        setErrorPrecio({
          msg: `${nombre}: el precio queda bajo el mínimo del tarifario.`,
          precioLista: r.precioLista ?? 0,
          precioMinimo: r.precioMinimo ?? 0,
          precioSolicitado: item.unit_price,
        })
        return `${nombre}: el precio queda bajo el mínimo del tarifario. Usa el botón "Solicitar aprobación" para pedirla.`
      }
    }
    setErrorPrecio(null)
    return null
  }

  const isEditing = !!quotation?.id
  const [loadingPdf, setLoadingPdf] = useState(false)
  const [loadingAprobar, setLoadingAprobar] = useState(false)
  const [motivo, setMotivo] = useState('')

  // Aprobación de precio bajo el mínimo
  const [errorPrecio, setErrorPrecio] = useState<{
    msg: string; precioLista: number; precioMinimo: number; precioSolicitado: number
  } | null>(null)
  const [solicitandoAprobacion, setSolicitandoAprobacion] = useState(false)

  async function solicitarAprobacion() {
    if (!errorPrecio) return
    setSolicitandoAprobacion(true)
    try {
      const clientName = quotation?.client_name ?? (newClientEmpresaNombre || newClientName || 'Cliente')
      const vehiculo = vehicleType ? vehicleType.charAt(0).toUpperCase() + vehicleType.slice(1) : 'Vehículo'
      const referencia = `${clientName} · ${vehiculo} · $${errorPrecio.precioSolicitado.toLocaleString('es-CL')}`
      const detalle = desde && hasta ? `Ruta: ${desde} → ${hasta}` : ''
      const res = await fetch('/api/autorizaciones', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          _action: 'create',
          tipo: 'descuento',
          referencia,
          detalle,
          precio_lista: errorPrecio.precioLista,
          precio_minimo: errorPrecio.precioMinimo,
          precio_solicitado: errorPrecio.precioSolicitado,
        }),
      })
      const json = await res.json()
      if (!res.ok) throw new Error(json.error ?? `HTTP ${res.status}`)
      setAutorizacionId(json.data?.id)
      setErrorPrecio(null)
      toast.success('✅ Solicitud enviada — espera la aprobación de Paola o Claudio.')
    } catch (e) {
      toast.error(e instanceof Error ? e.message : 'Error al solicitar aprobación')
    } finally {
      setSolicitandoAprobacion(false)
    }
  }

  const [loadingCarta, setLoadingCarta] = useState(false)
  const [cartaUrl, setCartaUrl] = useState<string | null>(null)

  async function generarCartaStaging() {
    if (!quotation?.id) return
    setLoadingCarta(true)
    try {
      const res = await fetch('/api/stg/approval-letters', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ quotation_id: quotation.id }),
      })
      const data = await res.json()
      if (!res.ok) throw new Error(data.error ?? `HTTP ${res.status}`)
      setCartaUrl(data.url)
      window.open(data.url, '_blank')
      toast.success('📝 Carta generada — abre en nueva pestaña para revisar y copiar el link al cliente')
    } catch (e: unknown) {
      toast.error(e instanceof Error ? e.message : 'Error al generar carta')
    } finally {
      setLoadingCarta(false)
    }
  }

  async function aprobarStaging() {
    if (!clientId) { toast.error('Busca y selecciona un cliente por RUT'); return }
    if (!selectedUserId) { toast.error('Selecciona un vendedor'); return }
    setLoadingAprobar(true)
    try {
      // Datos del cliente para email/WA
      const clientEmail = quotation?.clients?.email ?? newClientEmail ?? ''
      const clientPhone = quotation?.clients?.telefono_celular ?? newClientCelular ?? ''
      const clientName = quotation?.client_name ?? newClientEmpresaNombre ?? newClientName ?? ''

      const res = await fetch('/api/stg/approve', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          // datos del cliente para email/WA
          client_email: clientEmail || null,
          client_phone: clientPhone || null,
          client_name: clientName || null,
          // cotización
          id: quotation!.id,
          number: quotation!.number,
          client_id: clientId,
          contact_id: contactId || null,
          user_id: selectedUserId,
          company_id: companyId || null,
          pipeline_id: pipelineId || null,
          etapa: 'cotizacion',
          vehicle_type: vehicleType || null,
          issue_date: issueDate,
          expiry_date: expiryDate || null,
          desde: desde || null,
          hasta: hasta || null,
          distancia_km: distanciaKm ?? null,
          fecha_salida: fechaSalida ? fechaSalida.slice(0, 10) : null,
          hora_salida: fechaSalida ? fechaSalida.slice(11, 16) : null,
          fecha_retorno: fechaDestino ? fechaDestino.slice(0, 10) : null,
          hora_retorno: fechaDestino ? fechaDestino.slice(11, 16) : null,
          subtotal: Math.round(subtotalNeto - descuentoAmt),
          tax_pct: taxPct,
          descuento_pct: descuentoPct,
          total: Math.round(total),
          observaciones: observaciones || null,
          notes: notes || null,
          terms: terms || null,
          items: items.map((item, idx) => ({
            codigo: item.codigo || null,
            description: serializeItemDescription(item),
            pasajeros: item.pasajeros || null,
            quantity: item.quantity,
            unit_price: item.unit_price,
            sort_order: idx,
          })),
        }),
      })
      const data = await res.json()
      if (!res.ok) throw new Error(data.error ?? `HTTP ${res.status}`)

      setEtapa('cotizacion')
      if (data.cartaUrl) setCartaUrl(data.cartaUrl)

      // Abrir propuesta
      window.open(`/api/stg/cotizaciones/${quotation!.id}/propuesta`, '_blank')

      // Toast con resumen de lo que hizo Sofía
      if (data.waMessage) {
        toast.success(`✅ Aprobada · ${data.emailSent ? '📧 Email enviado' : '📧 Email (sin clave Resend)'} · 💬 WA que enviaría Sofía: "${data.waMessage}"`, { duration: 8000 })
      } else {
        toast.success(`✅ Cotización aprobada${data.emailSent ? ' · 📧 Email enviado a ventas' : ''}`)
      }
    } catch (e: unknown) {
      toast.error(e instanceof Error ? e.message : 'Error al aprobar')
    } finally {
      setLoadingAprobar(false)
    }
  }

  const [loadingConsulta, setLoadingConsulta] = useState(false)

  async function consultarValor() {
    if (!clientId) { toast.error('Busca y selecciona un cliente por RUT'); return }
    if (!selectedUserId) { toast.error('Selecciona un vendedor'); return }
    if (items.some(i => i.ruta_nombre !== undefined ? !i.ruta_nombre?.trim() : !i.description.trim())) { toast.error('Completa la descripción de todos los ítems'); return }
    if (!isDiario && items.some(i => !i.pasajeros || i.pasajeros <= 0)) { toast.error('Indica la cantidad de pasajeros en cada ítem'); return }

    setLoadingConsulta(true)
    try {
      // 1. Guardar la cotización (sin validar precio mínimo)
      const finalClientId = clientId
      const qRes = await fetch('/api/quotations', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          ...(isEditing ? { id: quotation.id } : {}),
          client_id: finalClientId,
          user_id: selectedUserId,
          pipeline_id: pipelineId || null,
          etapa,
          vehicle_type: vehicleType || null,
          issue_date: issueDate,
          expiry_date: expiryDate || null,
          company_id: companyId || null,
          company: companies.find(c => c.id === companyId)?.name ?? null,
          contact_id: contactId || null,
          desde: desde || null,
          hasta: hasta || null,
          ...(distanciaKm !== null ? { distancia_km: distanciaKm } : {}),
          fecha_salida: fechaSalida ? fechaSalida.slice(0, 10) : null,
          hora_salida: fechaSalida ? fechaSalida.slice(11, 16) : null,
          fecha_retorno: fechaDestino ? fechaDestino.slice(0, 10) : null,
          hora_retorno: fechaDestino ? fechaDestino.slice(11, 16) : null,
          descuento_pct: descuentoPct,
          observaciones: observaciones || null,
          subtotal: baseConDescuento,
          tax_pct: taxPct,
          total,
          notes: notes || null,
          terms: terms || null,
          ...(!isEditing && prefilledLeadId ? { lead_id: prefilledLeadId } : {}),
          items: items.map((item, idx) => ({
            codigo: item.codigo || null,
            description: serializeItemDescription(item),
            pasajeros: item.pasajeros || null,
            quantity: item.quantity,
            unit_price: item.unit_price,
            sort_order: idx,
          })),
        }),
      })
      if (!qRes.ok) {
        const errJson = await qRes.json().catch(() => ({}))
        throw new Error(errJson.error ?? `HTTP ${qRes.status}`)
      }
      const qData = await qRes.json()
      const quotationId = isEditing ? quotation.id : qData.id
      const quotationNumber = isEditing ? quotation.number : qData.number

      // 2. Obtener precios del tarifario para el primer ítem con tarifa
      let precioLista: number | null = null
      let precioMinimo: number | null = null
      const itemConTarifa = items.find(i => i.tarifa)
      if (itemConTarifa?.tarifa) {
        try {
          const tr = await fetch('/api/tarifa', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(itemConTarifa.tarifa),
          })
          if (tr.ok) {
            const td = (await tr.json()).data
            precioLista = td?.precioLista ?? null
            precioMinimo = td?.precioMinimo ?? null
          }
        } catch { /* sin datos de tarifa, se omiten */ }
      }

      // 3. Crear solicitud de aprobación con todos los detalles del servicio
      const clientName = quotation?.client_name ?? (newClientEmpresaNombre || newClientName || 'Cliente')
      const vehiculo = vehicleType ? vehicleType.charAt(0).toUpperCase() + vehicleType.slice(1) : 'Vehículo'
      const precioSolicitado = items.reduce((s, i) => s + i.unit_price, 0) / (items.length || 1)
      const detalle = JSON.stringify({
        quotation_id: quotationId,
        quotation_number: quotationNumber,
        desde: desde || null,
        hasta: hasta || null,
        fecha_salida: fechaSalida ? fechaSalida.slice(0, 10) : null,
        hora_salida: fechaSalida ? fechaSalida.slice(11, 16) : null,
        fecha_retorno: fechaDestino ? fechaDestino.slice(0, 10) : null,
        hora_retorno: fechaDestino ? fechaDestino.slice(11, 16) : null,
        vehiculo,
        pax: items[0]?.pasajeros ?? null,
        total,
      })

      await fetch('/api/autorizaciones', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          _action: 'create',
          tipo: 'a_medida',
          referencia: `${clientName} · #${quotationNumber ?? '?'} · ${vehiculo}`,
          detalle,
          precio_lista: precioLista,
          precio_minimo: precioMinimo,
          precio_solicitado: precioSolicitado,
        }),
      })

      toast.success(`✅ Cotización #${quotationNumber ?? ''} creada y enviada a Paola / Claudio para aprobación.`, { duration: 6000 })
      router.push(`/cotizaciones/${quotationId}`)
    } catch (e: unknown) {
      toast.error(e instanceof Error ? e.message : 'Error al enviar consulta')
    } finally {
      setLoadingConsulta(false)
    }
  }

  async function saveQuotation(withPdf: boolean) {
    if (!clientId) { toast.error('Busca y selecciona un cliente por RUT'); return }
    if (!selectedUserId) { toast.error('Selecciona un vendedor'); return }
    if (items.some(i => i.ruta_nombre !== undefined ? !i.ruta_nombre?.trim() : !i.description.trim())) { toast.error('Completa la descripción de todos los ítems'); return }
    if (!isDiario && items.some(i => !i.pasajeros || i.pasajeros <= 0)) { toast.error('Indica la cantidad de pasajeros en cada ídem'); return }

    const problemaPrecio = await revisarPrecios()
    if (problemaPrecio) { toast.error(problemaPrecio, { duration: 8000 }); return }

    withPdf ? setLoadingPdf(true) : setLoading(true)
    try {
      const finalClientId = clientId

      const qRes = await fetch(isStaging ? '/api/stg/quotations' : '/api/quotations', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({
          ...(isEditing ? { id: quotation.id } : {}),
          client_id: finalClientId,
          user_id: selectedUserId,
          pipeline_id: pipelineId || null,
          etapa,
          vehicle_type: vehicleType || null,
          issue_date: issueDate,
          expiry_date: expiryDate || null,
          company_id: companyId || null,
          company: companies.find(c => c.id === companyId)?.name ?? null,
          contact_id: contactId || null,
          desde: desde || null,
          hasta: hasta || null,
          ...(distanciaKm !== null ? { distancia_km: distanciaKm } : {}),
          fecha_salida: fechaSalida ? fechaSalida.slice(0, 10) : null,
          hora_salida: fechaSalida ? fechaSalida.slice(11, 16) : null,
          fecha_retorno: fechaDestino ? fechaDestino.slice(0, 10) : null,
          hora_retorno: fechaDestino ? fechaDestino.slice(11, 16) : null,
          descuento_pct: descuentoPct,
          observaciones: observaciones || null,
          subtotal: baseConDescuento,
          tax_pct: taxPct,
          total,
          notes: notes || null,
          terms: terms || null,
          ...(!isEditing && prefilledLeadId ? { lead_id: prefilledLeadId } : {}),
          ...(isDiario && periodoLabel ? { periodo_label: periodoLabel } : {}),
          ...(pipedriveDealIdState ? { pipedrive_deal_id: pipedriveDealIdState } : {}),
          items: items.map((item, idx) => ({
            codigo: item.codigo || null,
            description: serializeItemDescription(item),
            pasajeros: item.pasajeros || null,
            quantity: item.quantity,
            unit_price: item.unit_price,
            sort_order: idx,
          })),
        }),
      })
      if (!qRes.ok) {
        const errJson = await qRes.json().catch(() => ({}))
        throw new Error(errJson.error ?? `HTTP ${qRes.status}`)
      }
      const qData = await qRes.json()

      if (isEditing) {
        if (isStaging) {
          toast.success('Cotización staging actualizada')
          router.push(`/cotizaciones/${quotation.id}/editar?stg=1`)
        } else if (withPdf) {
          try {
            await fetch('/api/pipedrive/upload', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({ quotationId: quotation.id, resync: true, motivo: motivo || null }),
            })
            toast.success('Cotización actualizada — nuevo PDF subido a Pipedrive')
          } catch {
            toast.success('Cotización actualizada (PDF pendiente)')
          }
          router.push(`/cotizaciones/${quotation.id}`)
        } else {
          toast.success('Cotización actualizada')
          router.push(`/cotizaciones/${quotation.id}`)
        }
      } else {
        // Al crear: crear deal en Pipedrive y subir PDF
        // Si el usuario ingresó un deal ID existente, solo sincronizar valor (ya hecho en route.ts), no crear otro deal
        if (pipedriveDealIdState) {
          toast.success(`Cotización creada — vinculada al deal #${pipedriveDealIdState} en Pipedrive`)
        } else {
          try {
            const uploadRes = await fetch('/api/pipedrive/upload', {
              method: 'POST',
              headers: { 'Content-Type': 'application/json' },
              body: JSON.stringify({
                quotationId: qData.id,
                pipelineId: pipelineId || null,
                fechaSalida: fechaSalida || null,
                companyName: companies.find(c => c.id === companyId)?.name ?? null,
                desde: desde || null,
                hasta: hasta || null,
              }),
            })
            const uploadJson = await uploadRes.json()
            if (uploadJson.dealId) {
              toast.success(`Cotización creada — Negocio #${uploadJson.dealId} creado en Pipedrive`)
            } else {
              toast.success('Cotización creada')
            }
          } catch {
            toast.success('Cotización creada (sin conexión a Pipedrive)')
          }
        }
        router.push(`/cotizaciones/${qData.id}`)
      }
    } catch (e: unknown) {
      toast.error(e instanceof Error ? e.message : 'Error al guardar la cotización')
    } finally {
      setLoading(false)
      setLoadingPdf(false)
    }
  }

  function handleSubmit(e: React.FormEvent) {
    e.preventDefault()
    saveQuotation(false)
  }

  return (
    <form onSubmit={handleSubmit} className="space-y-5">

      {/* ── EMPRESA + VENDEDOR ── */}
      <div className="bg-blue-50 rounded-xl border border-blue-200 p-5">
        <div className="grid grid-cols-2 gap-4">
          {companies.length > 0 && (
            <div className="space-y-1.5">
              <Label className="text-blue-700 font-semibold">Empresa *</Label>
              <Select value={companyId || null} onValueChange={v => setCompanyId(v ?? '')}>
                <SelectTrigger>
                  <SelectValue placeholder="Seleccionar empresa...">
                    {companies.find(c => c.id === companyId)?.name}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {companies.map(c => (
                    <SelectItem key={c.id} value={c.id}>{c.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          {sellers.length > 0 && (
            <div className="space-y-1.5">
              <Label className="text-blue-700 font-semibold">Vendedor *</Label>
              <Select value={selectedUserId || null} onValueChange={v => setSelectedUserId(v ?? userId)}>
                <SelectTrigger>
                  <SelectValue placeholder="Seleccionar vendedor...">
                    {sellers.find(s => s.id === selectedUserId)?.name}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {sellers.map(s => (
                    <SelectItem key={s.id} value={s.id}>{s.name}</SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
        </div>
        <p className="text-xs text-blue-500 mt-2">Al crear la cotización se generará automáticamente un negocio en Pipedrive.</p>

        {/* Campos adicionales para Servicio Mensual Fijo (Traslado Diario) */}
        {isDiario && (
          <div className="grid grid-cols-2 gap-4 mt-4 pt-4 border-t border-blue-200">
            <div className="space-y-1.5">
              <Label className="text-blue-700 font-semibold">Período del servicio</Label>
              <Input
                placeholder="Ej: Diciembre 2026"
                value={periodoLabel}
                onChange={e => setPeriodoLabel(e.target.value)}
                className="bg-white"
              />
              <p className="text-xs text-blue-400">Aparece en la cotización (ej: &quot;Enero 2027&quot;)</p>
            </div>
            <div className="space-y-1.5">
              <Label className="text-blue-700 font-semibold">Nº Deal Pipedrive existente</Label>
              <Input
                placeholder="Ej: 123456 (opcional)"
                value={pipedriveDealIdState}
                onChange={e => setPipedriveDealIdState(e.target.value.replace(/\D/g, ''))}
                className="bg-white"
              />
              <p className="text-xs text-blue-400">Vincular a un negocio ya creado en Pipedrive</p>
            </div>
          </div>
        )}
      </div>

      {/* ── CLIENTE ── */}
      <div className="bg-white rounded-xl border p-5 space-y-4">
        <h2 className="font-semibold text-gray-900 text-sm uppercase tracking-wide text-gray-500">Cliente</h2>
        <ClientRutSearch
          key={clienteCotizador?.id ?? 'cliente'}
          onSelect={(cId, ctId) => { setClientId(cId); setContactId(ctId) }}
          defaultClientId={quotation?.client_id ?? clienteCotizador?.id}
          defaultClientName={quotation?.client_name ?? clienteCotizador?.name}
          defaultClientRut={quotation?.client_rut ?? clienteCotizador?.rut}
          defaultContactId={quotation?.contact_id ?? clienteCotizador?.contactId}
        />

        {/* Banner: crear cliente desde datos WhatsApp */}
        {showNewClient && !clientId && (
          <div className="rounded-xl border border-amber-200 bg-amber-50 p-4 space-y-3">
            <div className="flex items-center justify-between flex-wrap gap-2">
              <p className="text-sm font-semibold text-amber-800">📲 Crear cliente con datos de WhatsApp</p>
              <button type="button" className="text-xs text-amber-600 underline" onClick={() => setShowNewClient(false)}>Ocultar</button>
            </div>

            {/* Toggle persona natural / empresa / colegio */}
            <div className="flex gap-2 flex-wrap">
              {(['natural', 'empresa', 'colegio'] as const).map(t => (
                <button key={t} type="button"
                  onClick={() => setNewClientTipo(t)}
                  className="px-3 py-1 rounded-full text-xs font-semibold border transition-all"
                  style={newClientTipo === t
                    ? { background: '#1B8A4B', color: 'white', borderColor: '#1B8A4B' }
                    : { background: 'white', color: '#92400e', borderColor: '#fcd34d' }}>
                  {t === 'natural' ? 'Persona Natural' : t === 'empresa' ? 'Empresa' : 'Colegio / Institución'}
                </button>
              ))}
            </div>

            {newClientTipo === 'natural' ? (
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1 col-span-2">
                  <label className="text-xs text-amber-700 font-medium">Nombre y apellido * <span className="text-amber-500">(dos palabras mínimo)</span></label>
                  <input type="text" value={newClientName} onChange={e => setNewClientName(e.target.value)}
                    placeholder="Juan Perez" className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
                <div className="space-y-1">
                  <label className="text-xs text-amber-700 font-medium">RUT *</label>
                  <input type="text" value={newClientRut} onChange={e => setNewClientRut(e.target.value)}
                    placeholder="12.345.678-9" className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
                <div className="space-y-1">
                  <label className="text-xs text-amber-700 font-medium">Celular *</label>
                  <input type="text" value={newClientCelular} onChange={e => setNewClientCelular(e.target.value)}
                    placeholder="+56 9..." className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
                <div className="space-y-1 col-span-2">
                  <label className="text-xs text-amber-700 font-medium">Email *</label>
                  <input type="email" value={newClientEmail} onChange={e => setNewClientEmail(e.target.value)}
                    placeholder="email@..." className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
              </div>
            ) : (
              <div className="grid grid-cols-2 gap-3">
                <div className="space-y-1 col-span-2">
                  <label className="text-xs text-amber-700 font-medium">{newClientTipo === 'colegio' ? 'Nombre del colegio / institución *' : 'Nombre de la empresa *'}</label>
                  <input type="text" value={newClientEmpresaNombre} onChange={e => setNewClientEmpresaNombre(e.target.value)}
                    placeholder="Empresa XYZ SpA" className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
                <div className="space-y-1">
                  <label className="text-xs text-amber-700 font-medium">RUT empresa *</label>
                  <input type="text" value={newClientEmpresaRut} onChange={e => setNewClientEmpresaRut(e.target.value)}
                    placeholder="76.543.210-1" className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
                <div className="space-y-1">
                  <label className="text-xs text-amber-700 font-medium">Nombre del contacto *</label>
                  <input type="text" value={newClientName} onChange={e => setNewClientName(e.target.value)}
                    placeholder="Juan Perez" className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
                <div className="space-y-1">
                  <label className="text-xs text-amber-700 font-medium">Celular del contacto *</label>
                  <input type="text" value={newClientCelular} onChange={e => setNewClientCelular(e.target.value)}
                    placeholder="+56 9..." className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
                <div className="space-y-1">
                  <label className="text-xs text-amber-700 font-medium">Email del contacto *</label>
                  <input type="email" value={newClientEmail} onChange={e => setNewClientEmail(e.target.value)}
                    placeholder="email@..." className="w-full border border-amber-200 rounded-lg px-3 py-1.5 text-sm bg-white" />
                </div>
              </div>
            )}

            <button type="button"
              className="px-4 py-2 rounded-lg text-sm font-semibold text-white"
              style={{ background: '#1B8A4B' }}
              onClick={async () => {
                const result = await createNewClient()
                if (result) {
                  const rut  = newClientTipo === 'natural' ? newClientRut         : newClientEmpresaRut
                  const name = newClientTipo === 'natural' ? newClientName        : newClientEmpresaNombre
                  setClientId(result.id)
                  setContactId(result.contactId)
                  setClienteCotizador({ id: result.id, name, rut, contactId: result.contactId })
                  setShowNewClient(false)
                  toast.success(newClientTipo === 'empresa' ? 'Empresa creada' : 'Cliente creado')
                }
              }}>
              {newClientTipo === 'empresa' ? '+ Crear empresa' : '+ Crear persona natural'}
            </button>
          </div>
        )}

        {/* Pipeline + Etapa */}
        <div className="grid grid-cols-2 gap-4">
          {pipelines.length > 0 && (
            <div className="space-y-1.5">
              <Label>Embudo</Label>
              <Select value={pipelineId || null} onValueChange={v => setPipelineId(v ?? '')}>
                <SelectTrigger>
                  <SelectValue placeholder="Seleccionar embudo...">
                    {pipelines.find(p => p.id === pipelineId)?.name}
                  </SelectValue>
                </SelectTrigger>
                <SelectContent>
                  {pipelines.map(p => (
                    <SelectItem key={p.id} value={p.id}>
                      <span className="flex items-center gap-2">
                        <span className="w-2.5 h-2.5 rounded-full inline-block" style={{ background: p.color }} />
                        {p.name}
                      </span>
                    </SelectItem>
                  ))}
                </SelectContent>
              </Select>
            </div>
          )}
          <div className="space-y-1.5 col-span-2">
            <Label>Etapa</Label>
            <div className="flex gap-2 flex-wrap">
              {ETAPAS.map(e => (
                <button key={e.key} type="button" onClick={() => setEtapa(e.key)}
                  className="px-3 py-1.5 rounded-lg text-sm font-medium border transition-all"
                  style={etapa === e.key
                    ? { background: '#1B8A4B', color: 'white', borderColor: '#1B8A4B' }
                    : { background: 'white', color: '#6b7280', borderColor: '#e5e7eb' }
                  }
                >{e.label}</button>
              ))}
            </div>
          </div>
        </div>

        {/* Vehículo — solo para servicios especiales (en diario va por ítem) */}
        <div className="space-y-1.5" style={isDiario ? { display: 'none' } : {}}>
          <Label>Tipo de vehículo</Label>
          <div className="grid grid-cols-3 gap-2">
            {(() => {
              const isTKS = companies?.find(c => c.id === companyId)?.name === 'Transportes TKS'
              const vehicles = isTKS ? VEHICLES_TKS : VEHICLES_CCL
              const selectedColor = isTKS ? '#C8102E' : '#1B8A4B'
              return vehicles.map(v => (
                <button
                  key={v.key}
                  type="button"
                  onClick={() => {
                    setVehicleType(vehicleType === v.key ? '' : v.key)
                    if (vehicleType !== v.key) {
                      setItems(prev => {
                        const next = [...prev]
                        const last = next.length - 1
                        next[last] = { ...next[last], codigo: v.key.toUpperCase(), description: v.desc }
                        return next
                      })
                    }
                  }}
                  className="relative rounded-xl border-2 overflow-hidden transition-all text-left"
                  style={vehicleType === v.key ? { borderColor: selectedColor } : { borderColor: '#e5e7eb' }}
                >
                  {/* eslint-disable-next-line @next/next/no-img-element */}
                  <img src={v.img} alt={v.label} className="w-full h-16 object-cover" />
                  <div className="px-2 py-1.5"
                    style={vehicleType === v.key ? { background: selectedColor } : { background: '#f9fafb' }}>
                    <p className="text-xs font-semibold truncate"
                      style={{ color: vehicleType === v.key ? 'white' : '#374151' }}>
                      {v.label}
                    </p>
                  </div>
                </button>
              ))
            })()}
          </div>
        </div>

        {/* Fechas */}
        <div className="grid grid-cols-3 gap-4">
          <div className="space-y-1.5">
            <Label>Fecha emisión *</Label>
            <Input type="date" value={issueDate} onChange={e => setIssueDate(e.target.value)} required />
          </div>
          <div className="space-y-1.5">
            <Label>Válida hasta</Label>
            <Input type="date" value={expiryDate} onChange={e => setExpiryDate(e.target.value)} />
          </div>
          <div className="space-y-1.5">
            <Label>IVA (%)</Label>
            <Input type="number" value={taxPct} onChange={e => setTaxPct(parseFloat(e.target.value) || 0)} min={0} max={100} />
          </div>
        </div>
      </div>

      {/* ── RUTA / SERVICIO — solo para servicios especiales ── */}
      {!isDiario && (
        <div className="bg-white rounded-xl border p-5 space-y-4">
          <div className="flex items-center justify-between">
            <h2 className="font-semibold text-sm uppercase tracking-wide text-gray-500">Ruta / Servicio</h2>
            {distanciaKm !== null && (
              <span className="text-sm font-semibold px-3 py-1 rounded-full" style={{ background: '#e8f5e9', color: '#1B8A4B' }}>
                {distanciaKm} km en ruta{duracionText ? ` · ${duracionText}` : ''}
              </span>
            )}
          </div>
          <div className="grid grid-cols-2 gap-4">
            <div className="space-y-1.5">
              <Label>Desde</Label>
              <AddressInput
                value={desde}
                onChange={(addr, _lat, _lng, pid) => { setDesde(addr); if (pid) setDesdePlaceId(pid) }}
                placeholder="Dirección de origen"
              />
            </div>
            <div className="space-y-1.5">
              <Label>Hasta</Label>
              <AddressInput
                value={hasta}
                onChange={(addr, lat, lng, pid) => {
                  setHasta(addr)
                  if (pid) setHastaPlaceId(pid)
                  if (lat !== undefined) setHastaLat(lat)
                  if (lng !== undefined) setHastaLng(lng)
                  if (!addr) { setHastaLat(undefined); setHastaLng(undefined); setVespucio(null) }
                }}
                placeholder="Dirección de destino"
              />
              {pipelineId === SER_EDUCACIONALES_ID && vespucio !== null && (
                <span style={{
                  display: 'inline-flex', alignItems: 'center', gap: 5,
                  fontSize: 12, fontWeight: 600, padding: '3px 10px', borderRadius: 20,
                  background: vespucio ? '#dcfce7' : '#fff7ed',
                  color: vespucio ? '#15803d' : '#c2410c',
                  border: `1px solid ${vespucio ? '#86efac' : '#fed7aa'}`,
                }}>
                  {vespucio ? '✓ Dentro de Vespucio' : '⚠ Fuera de Vespucio'}
                </span>
              )}
            </div>
            <div className="space-y-1.5">
              <Label>Fecha salida</Label>
              <Input type="datetime-local" value={fechaSalida} onChange={e => setFechaSalida(e.target.value)} />
              {fechaSalida && <p className="text-xs font-semibold text-green-700">{diaSemana(fechaSalida)}</p>}
            </div>
            <div className="space-y-1.5">
              <Label>Fecha destino / retorno</Label>
              <Input type="datetime-local" value={fechaDestino} onChange={e => setFechaDestino(e.target.value)} />
              {fechaDestino && <p className="text-xs font-semibold text-green-700">{diaSemana(fechaDestino)}</p>}
            </div>
          </div>
        </div>
      )}

      {/* ── TARIFA TRANSCCL (mismo motor que el Cotizador) ── */}
      {!isDiario && (
        <TarifaPanel
          kmMaps={distanciaKm}
          formatoInicial={formatoPanel}
          fechaSalida={fechaSalida}
          fechaRetorno={fechaDestino}
          autoAplicar={items[items.length - 1]?.unit_price === 0}
          onAplicar={(precio, tarifa) => setItems(prev => prev.map((it, idx) => idx === prev.length - 1
            ? { ...it, unit_price: precio, tarifa, codigo: CODIGO_FORMATO[tarifa.formato].codigo }
            : it))}
        />
      )}

      {/* ── ÍTEMS: modo Traslado Diario ── */}
      {isDiario ? (
        <div className="bg-white rounded-xl border overflow-hidden">
          {/* Header */}
          <div className="px-5 py-3 flex items-center justify-between border-b"
            style={{ background: '#f0fdf4', borderColor: '#bbf7d0' }}>
            <div>
              <h2 className="font-bold text-sm" style={{ color: '#1B8A4B' }}>
                Rutas del Servicio Diario
              </h2>
              <p className="text-xs text-gray-500 mt-0.5">Cada fila es una ruta. El descuento se aplica globalmente a todas.</p>
            </div>
            <div className="flex items-center gap-3 text-xs text-gray-500">
              {descuentoPct > 0 && (
                <span className="px-2 py-0.5 rounded-full font-semibold"
                  style={{ background: '#fef3c7', color: '#92400e', border: '1px solid #fcd34d' }}>
                  {descuentoPct}% dto. aplicado
                </span>
              )}
            </div>
          </div>

          <div className="p-5 space-y-3">
            {/* Columnas header */}
            <div className="grid gap-2 text-xs font-semibold text-gray-400 uppercase tracking-wide px-1"
              style={{ gridTemplateColumns: '2fr 130px 60px 70px 130px 130px 110px 32px' }}>
              <span>Ruta / Descripción</span>
              <span>Vehículo</span>
              <span className="text-center">Pax</span>
              <span className="text-center">Días/mes</span>
              <span className="text-right">Precio lista</span>
              <span className="text-right">Precio neto</span>
              <span className="text-right">Total mensual</span>
              <span />
            </div>

            {/* Filas de rutas */}
            {items.map((item, idx) => {
              const precioLista = descuentoPct > 0
                ? Math.round(item.unit_price / (1 - descuentoPct / 100))
                : item.unit_price
              const totalMensual = item.quantity * item.unit_price
              const totalMensualLista = item.quantity * precioLista

              return (
                <div key={idx}
                  className="rounded-xl border"
                  style={{ borderColor: '#e5e7eb' }}>

                  {/* Cabecera de fila: nombre ruta + vehículo + números + eliminar */}
                  <div className="grid gap-2 items-center px-3 py-2.5 bg-gray-50"
                    style={{ gridTemplateColumns: '1fr 130px 60px 70px 110px 120px 110px 32px' }}>

                    {/* Nombre de la ruta */}
                    <Input
                      placeholder="Ej: Ruta Santiago → Vespucio"
                      value={item.ruta_nombre ?? ''}
                      onChange={e => updateItemStr(idx, 'ruta_nombre', e.target.value)}
                      required
                      className="text-sm font-semibold"
                    />

                    {/* Vehículo */}
                    <select
                      value={item.codigo}
                      onChange={e => updateItem(idx, 'codigo', e.target.value)}
                      className="h-9 w-full rounded-md border border-input bg-white px-2 text-xs font-semibold focus:outline-none focus:ring-2 focus:ring-ring"
                      style={{ color: item.codigo ? '#1B8A4B' : '#9ca3af' }}
                    >
                      <option value="">Vehículo...</option>
                      {VEHICLE_CODES.map(v => (
                        <option key={v.code} value={v.code}>{v.label}</option>
                      ))}
                    </select>

                    {/* Pasajeros */}
                    <Input
                      type="number" min={1} step={1}
                      placeholder="Pax"
                      value={item.pasajeros || ''}
                      onChange={e => updateItem(idx, 'pasajeros', parseInt(e.target.value) || 0)}
                      className="text-center text-sm"
                    />

                    {/* Días/mes */}
                    <Input
                      type="number" min={1} step={1} max={31}
                      value={item.quantity}
                      onChange={e => updateItem(idx, 'quantity', parseFloat(e.target.value) || 0)}
                      className="text-center text-sm"
                      title="Días o servicios por mes"
                    />

                    {/* Precio lista — computed */}
                    <div className="text-right pr-1">
                      <div className="text-xs text-gray-400 line-through leading-tight">
                        {descuentoPct > 0 ? formatCLP(precioLista) : '—'}
                      </div>
                    </div>

                    {/* Precio neto — editable */}
                    <Input
                      type="number" min={0} step={1}
                      value={item.unit_price || ''}
                      onChange={e => updateItem(idx, 'unit_price', parseFloat(e.target.value) || 0)}
                      onBlur={e => { const v = parseFloat(e.target.value) || 0; updateItem(idx, 'unit_price', v) }}
                      className="text-right text-sm font-semibold"
                      placeholder="0"
                    />

                    {/* Total mensual */}
                    <div className="text-right">
                      <div className="text-sm font-bold" style={{ color: '#1B8A4B' }}>
                        {formatCLP(totalMensual)}
                      </div>
                      {descuentoPct > 0 && (
                        <div className="text-xs text-gray-400 line-through leading-tight">
                          {formatCLP(totalMensualLista)}
                        </div>
                      )}
                    </div>

                    {/* Eliminar */}
                    <button
                      type="button"
                      onClick={() => setItems(prev => prev.filter((_, i) => i !== idx))}
                      className="text-gray-300 hover:text-red-500 flex justify-center"
                      disabled={items.length === 1}
                    >
                      <Trash2 className="w-4 h-4" />
                    </button>
                  </div>

                  {/* Detalle de ruta: Desde / Hasta + Horarios */}
                  <div className="px-3 py-2.5 border-t grid grid-cols-2 gap-3"
                    style={{ borderColor: '#f3f4f6', background: '#fff' }}>
                    {/* Columna izquierda: Desde → Hasta */}
                    <div className="space-y-2">
                      <div className="grid grid-cols-2 gap-2">
                        <div className="space-y-1">
                          <label className="text-xs font-semibold text-gray-400 uppercase tracking-wide">Desde</label>
                          <AddressInput
                            value={item.desde_item ?? ''}
                            onChange={addr => updateItemStr(idx, 'desde_item', addr)}
                            placeholder="Origen de la ruta"
                          />
                        </div>
                        <div className="space-y-1">
                          <label className="text-xs font-semibold text-gray-400 uppercase tracking-wide">Hasta</label>
                          <AddressInput
                            value={item.hasta_item ?? ''}
                            onChange={addr => updateItemStr(idx, 'hasta_item', addr)}
                            placeholder="Destino de la ruta"
                          />
                        </div>
                      </div>
                    </div>

                    {/* Columna derecha: Horarios */}
                    <div className="space-y-1">
                      <label className="text-xs font-semibold text-gray-400 uppercase tracking-wide">Horarios</label>
                      <div className="grid grid-cols-2 gap-2">
                        <div className="relative">
                          <span className="absolute left-2.5 top-1/2 -translate-y-1/2 text-xs text-gray-400 font-medium pointer-events-none">Salida</span>
                          <Input
                            type="time"
                            value={item.hora_salida_item ?? ''}
                            onChange={e => updateItemStr(idx, 'hora_salida_item', e.target.value)}
                            className="pl-14 text-sm"
                          />
                        </div>
                        <div className="relative">
                          <span className="absolute left-2.5 top-1/2 -translate-y-1/2 text-xs text-gray-400 font-medium pointer-events-none">Retorno</span>
                          <Input
                            type="time"
                            value={item.hora_retorno_item ?? ''}
                            onChange={e => updateItemStr(idx, 'hora_retorno_item', e.target.value)}
                            className="pl-16 text-sm"
                          />
                        </div>
                      </div>

                      {/* Paradas */}
                      <div className="flex items-center gap-3 pt-1">
                        <span className="text-xs text-gray-500 font-medium">¿Esta ruta tiene paradas?</span>
                        <div className="flex gap-2">
                          <button
                            type="button"
                            onClick={() => updateItemStr(idx, 'tiene_paradas', true)}
                            className="px-3 py-1 rounded-full text-xs font-semibold border transition-all"
                            style={item.tiene_paradas
                              ? { background: '#1B8A4B', color: 'white', borderColor: '#1B8A4B' }
                              : { background: 'white', color: '#6b7280', borderColor: '#d1d5db' }}
                          >
                            Sí
                          </button>
                          <button
                            type="button"
                            onClick={() => { updateItemStr(idx, 'tiene_paradas', false); updateItemStr(idx, 'obs_paradas', '') }}
                            className="px-3 py-1 rounded-full text-xs font-semibold border transition-all"
                            style={!item.tiene_paradas
                              ? { background: '#ef4444', color: 'white', borderColor: '#ef4444' }
                              : { background: 'white', color: '#6b7280', borderColor: '#d1d5db' }}
                          >
                            No
                          </button>
                        </div>
                      </div>
                      {item.tiene_paradas && (
                        <div>
                          <Label className="text-xs text-gray-500 mb-1 block">Descripción de paradas</Label>
                          <textarea
                            rows={2}
                            placeholder="Ej: Parada 1 - Av. Providencia 123 · Parada 2 - Metro Baquedano..."
                            value={item.obs_paradas ?? ''}
                            onChange={e => updateItemStr(idx, 'obs_paradas', e.target.value)}
                            className="w-full rounded-md border border-gray-200 px-3 py-2 text-sm resize-none focus:outline-none focus:ring-2 focus:ring-green-500"
                          />
                        </div>
                      )}
                    </div>
                  </div>
                </div>
              )
            })}

            {/* Agregar ruta */}
            <Button type="button" variant="outline" size="sm"
              onClick={() => setItems(prev => [...prev, { ...DEFAULT_DIARIO_ITEM }])}
              style={{ borderColor: '#1B8A4B', color: '#1B8A4B' }}>
              <Plus className="w-4 h-4 mr-2" />
              Agregar ruta
            </Button>

            {/* Descuento global */}
            <div className="border-t pt-4 flex items-start justify-between gap-4">
              {/* Descuento */}
              <div className="flex items-center gap-3 flex-wrap">
                <Label className="text-sm whitespace-nowrap text-gray-600 font-semibold">Descuento global</Label>
                <div className="flex items-center gap-2">
                  <Input
                    type="number" min={0} max={100} step="any"
                    value={descuentoPct}
                    onChange={e => { setDescuentoPct(Math.min(100, parseFloat(e.target.value) || 0)); setDescuentoAmtStr('') }}
                    className="w-20 text-center font-bold"
                    style={descuentoPct > 0 ? { borderColor: '#f59e0b', color: '#92400e', background: '#fffbeb' } : {}}
                  />
                  <span className="text-sm text-gray-400">%</span>
                </div>
                <span className="text-xs text-gray-400">ó</span>
                <div className="flex items-center gap-2">
                  <span className="text-sm text-gray-400">$</span>
                  <Input
                    type="text" inputMode="numeric"
                    value={descuentoAmtStr !== '' ? descuentoAmtStr : (subtotalNeto > 0 ? String(Math.round(subtotalNeto * descuentoPct / 100)) : '0')}
                    onChange={e => setDescuentoAmtStr(e.target.value)}
                    onBlur={() => {
                      const amt = parseFloat(descuentoAmtStr) || 0
                      setDescuentoPct(subtotalNeto > 0 ? Math.min(100, parseFloat(((amt / subtotalNeto) * 100).toFixed(4))) : 0)
                      setDescuentoAmtStr('')
                    }}
                    className="w-32 text-right font-bold"
                    style={descuentoPct > 0 ? { borderColor: '#f59e0b', color: '#92400e', background: '#fffbeb' } : {}}
                  />
                </div>
                {descuentoPct > 0 && (
                  <span className="text-sm text-amber-600 font-medium">
                    Ahorro: {formatCLP(Math.round(subtotalNeto / (1 - descuentoPct / 100)) - subtotalNeto)}
                  </span>
                )}
              </div>

              {/* Resumen totales */}
              <div className="space-y-1 min-w-[260px]">
                {descuentoPct > 0 && (
                  <>
                    <div className="flex justify-between text-sm text-gray-400">
                      <span>Subtotal antes de descuento</span>
                      <span>{formatCLP(subtotalNeto)}</span>
                    </div>
                    <div className="flex justify-between text-sm text-amber-600 font-medium">
                      <span>Descuento ({descuentoPct}%)</span>
                      <span>−{formatCLP(Math.round(descuentoAmt))}</span>
                    </div>
                  </>
                )}
                {descuentoPct === 0 && (
                  <div className="flex justify-between text-sm text-gray-500">
                    <span>Subtotal neto mensual</span>
                    <span className="font-semibold">{formatCLP(subtotalNeto)}</span>
                  </div>
                )}
                <div className="flex justify-between text-xs text-gray-400">
                  <span>IVA (Decreto 80 — Exento)</span>
                  <span>$0</span>
                </div>
                <div className="flex justify-between font-bold text-base border-t pt-2"
                  style={{ color: '#1B8A4B', borderColor: '#bbf7d0' }}>
                  <span>Total mensual</span>
                  <span>{formatCLP(total)}</span>
                </div>
                <div className="flex justify-between text-sm font-semibold text-gray-600 bg-gray-50 rounded-lg px-3 py-2 border">
                  <span>Proyección anual (×12)</span>
                  <span>{formatCLP(totalAnual)}</span>
                </div>
              </div>
            </div>
          </div>
        </div>
      ) : (
        /* ── ÍTEMS modo estándar ── */
        <div className="bg-white rounded-xl border p-5 space-y-4">
          <h2 className="font-semibold text-sm uppercase tracking-wide text-gray-500">Ítems / Servicios</h2>

          <div className="space-y-2">
            <div className="grid grid-cols-12 gap-2 text-xs font-medium text-gray-400 px-1">
              <span className="col-span-2">Código</span>
              <span className="col-span-4">Descripción</span>
              <span className="col-span-1 text-center">Pax *</span>
              <span className="col-span-1 text-center">Cant.</span>
              <span className="col-span-2 text-right">Precio unit.</span>
              <span className="col-span-1 text-right">Total</span>
              <span className="col-span-1" />
            </div>

            {items.map((item, idx) => (
              <div key={idx} className="grid grid-cols-12 gap-2 items-center">
                <Input
                  className="col-span-2"
                  placeholder="BUS"
                  value={item.codigo}
                  onChange={e => updateItem(idx, 'codigo', e.target.value)}
                />
                <Input
                  className="col-span-4"
                  placeholder="Descripción del servicio"
                  value={item.description}
                  onChange={e => updateItem(idx, 'description', e.target.value)}
                  required
                />
                <Input
                  className="col-span-1 text-center"
                  type="number" min={1} step={1}
                  placeholder="0"
                  value={item.pasajeros || ''}
                  onChange={e => updateItem(idx, 'pasajeros', parseInt(e.target.value) || 0)}
                  title="Cantidad de pasajeros a trasladar"
                  style={(!item.pasajeros || item.pasajeros <= 0) ? { borderColor: '#f97316' } : {}}
                />
                <Input
                  className="col-span-1 text-center"
                  type="number" min={0.01} step={0.01}
                  value={item.quantity}
                  onChange={e => updateItem(idx, 'quantity', parseFloat(e.target.value) || 0)}
                />
                <Input
                  className="col-span-2 text-right"
                  type="number" min={0} step={1}
                  value={item.unit_price}
                  onChange={e => updateItem(idx, 'unit_price', parseFloat(e.target.value) || 0)}
                />
                <div className="col-span-1 text-right text-sm font-semibold text-gray-700">
                  {formatCLP(item.quantity * item.unit_price)}
                </div>
                <button
                  type="button"
                  onClick={() => setItems(prev => prev.filter((_, i) => i !== idx))}
                  className="col-span-1 text-gray-300 hover:text-red-500 flex justify-center"
                  disabled={items.length === 1}
                >
                  <Trash2 className="w-4 h-4" />
                </button>
              </div>
            ))}
          </div>

          <Button type="button" variant="outline" size="sm"
            onClick={() => setItems(prev => [...prev, { ...DEFAULT_ITEM }])}>
            <Plus className="w-4 h-4 mr-2" />
            Agregar ítem
          </Button>

          {/* Totales */}
          <div className="border-t pt-4 ml-auto max-w-xs space-y-1.5">
            <div className="flex justify-between text-sm text-gray-500">
              <span>Subtotal neto</span>
              <span>{formatCLP(subtotalNeto)}</span>
            </div>
            <div className="flex items-center justify-between text-sm text-gray-500 gap-2">
              <span className="whitespace-nowrap">Descuento</span>
              <div className="flex items-center gap-1.5">
                <Input
                  type="number" min={0} max={100} step="any"
                  value={descuentoPct}
                  onChange={e => { setDescuentoPct(Math.min(100, parseFloat(e.target.value) || 0)); setDescuentoAmtStr('') }}
                  className="w-14 text-right text-sm"
                  placeholder="%"
                />
                <span className="text-xs text-gray-400">%</span>
                <span className="text-xs text-gray-300">|</span>
                <span className="text-xs text-gray-400">$</span>
                <Input
                  type="text" inputMode="numeric"
                  value={descuentoAmtStr !== '' ? descuentoAmtStr : (subtotalNeto > 0 ? String(Math.round(subtotalNeto * descuentoPct / 100)) : '0')}
                  onChange={e => setDescuentoAmtStr(e.target.value)}
                  onBlur={() => {
                    const amt = parseFloat(descuentoAmtStr) || 0
                    setDescuentoPct(subtotalNeto > 0 ? Math.min(100, parseFloat(((amt / subtotalNeto) * 100).toFixed(4))) : 0)
                    setDescuentoAmtStr('')
                  }}
                  className="w-24 text-right text-sm"
                  placeholder="monto"
                />
              </div>
            </div>
            <div className="flex justify-between text-sm text-gray-500">
              <span>IVA ({taxPct}%)</span>
              <span>{formatCLP(taxAmount)}</span>
            </div>
            <div className="flex justify-between font-bold text-gray-900 border-t pt-2">
              <span>TOTAL</span>
              <span style={{ color: '#1B8A4B' }}>{formatCLP(total)}</span>
            </div>
          </div>
        </div>
      )}

      {/* ── OBSERVACIONES ── */}
      <div className="bg-white rounded-xl border p-5 space-y-4">
        <h2 className="font-semibold text-sm uppercase tracking-wide text-gray-500">Observaciones</h2>
        <Textarea
          value={observaciones}
          onChange={e => setObservaciones(e.target.value)}
          placeholder="Observaciones para el cliente (aparecen en la cotización)..."
          rows={3}
        />
        <div className="grid grid-cols-2 gap-4">
          <div className="space-y-1.5">
            <Label className="text-xs text-gray-400">Notas internas</Label>
            <Textarea value={notes} onChange={e => setNotes(e.target.value)}
              placeholder="Notas internas (no aparecen en PDF)..." rows={2} />
          </div>
          <div className="space-y-1.5">
            <Label className="text-xs text-gray-400">Términos y condiciones</Label>
            <Textarea value={terms} onChange={e => setTerms(e.target.value)}
              placeholder="Condiciones de pago, entrega, etc..." rows={2} />
          </div>
        </div>
      </div>

      {isEditing && (
        <div className="bg-blue-50 border border-blue-200 rounded-xl p-4">
          <label className="text-xs font-semibold text-blue-700 uppercase tracking-wide block mb-1.5">
            Motivo del cambio (opcional, aparece en historial de documentos)
          </label>
          <input
            type="text"
            value={motivo}
            onChange={e => setMotivo(e.target.value)}
            placeholder="Ej: Ajuste de precio por solicitud del cliente"
            className="w-full text-sm border border-blue-200 rounded-lg px-3 py-2 bg-white focus:outline-none focus:ring-2 focus:ring-blue-300"
          />
        </div>
      )}

      <div className="flex gap-3 flex-wrap">
        {isEditing ? (
          <>
            {isStaging && (
              <Button type="button" disabled={loadingAprobar || loading || loadingPdf}
                onClick={aprobarStaging}
                className="text-white font-bold text-sm"
                style={{ background: '#15803d' }}>
                {loadingAprobar ? 'Aprobando...' : '✅ Aprobar y generar propuesta'}
              </Button>
            )}
            {isStaging && isEditing && (
              <Button type="button" disabled={loadingCarta || loading || loadingPdf}
                onClick={generarCartaStaging}
                className="text-white font-bold text-sm"
                style={{ background: '#1d4ed8' }}>
                {loadingCarta ? 'Generando...' : '📝 Carta de aprobación'}
              </Button>
            )}
            {isStaging && cartaUrl && (
              <a href={cartaUrl} target="_blank" rel="noreferrer"
                className="text-xs underline self-center text-blue-700 truncate max-w-[260px]"
                title={cartaUrl}>
                🔗 Ver carta →
              </a>
            )}
            <Button type="submit" disabled={loading || loadingPdf} style={{ background: '#1B8A4B' }} className="text-white">
              {loading ? 'Guardando...' : 'Guardar cambios'}
            </Button>
            {!isStaging && (
              <Button type="button" disabled={loading || loadingPdf}
                onClick={() => saveQuotation(true)}
                style={{ background: '#1d4ed8' }} className="text-white">
                {loadingPdf ? 'Generando PDF...' : 'Guardar y generar PDF'}
              </Button>
            )}
          </>
        ) : (
          <Button type="submit" disabled={loading || loadingConsulta} style={{ background: '#1B8A4B' }} className="text-white">
            {loading ? 'Guardando...' : 'Crear cotización'}
          </Button>
        )}
        {!isStaging && (
          <Button type="button" disabled={loading || loadingPdf || loadingConsulta || loadingAprobar}
            onClick={consultarValor}
            className="bg-amber-500 hover:bg-amber-600 text-white">
            {loadingConsulta ? 'Enviando...' : '📋 Consultar valor'}
          </Button>
        )}
        <Button type="button" variant="outline" onClick={() => router.back()} disabled={loading || loadingPdf || loadingAprobar || loadingConsulta}>
          Cancelar
        </Button>
      </div>

      {/* Panel de aprobación de precio */}
      {errorPrecio && (
        <div className="mt-3 rounded-xl border border-amber-300 bg-amber-50 p-4 space-y-2">
          <p className="text-sm font-semibold text-amber-900">⚠️ {errorPrecio.msg}</p>
          <p className="text-xs text-amber-800">
            Lista: <strong>${errorPrecio.precioLista.toLocaleString('es-CL')}</strong> ·
            Mínimo: <strong>${errorPrecio.precioMinimo.toLocaleString('es-CL')}</strong> ·
            Propuesto: <strong>${errorPrecio.precioSolicitado.toLocaleString('es-CL')}</strong>
          </p>
          {autorizacionId
            ? <p className="text-xs text-green-700 font-medium">✅ Solicitud enviada — espera que sea aprobada para guardar.</p>
            : (
              <Button type="button" size="sm" disabled={solicitandoAprobacion}
                onClick={solicitarAprobacion}
                className="bg-amber-600 hover:bg-amber-700 text-white">
                {solicitandoAprobacion ? 'Enviando...' : '📩 Solicitar aprobación a Paola / Claudio'}
              </Button>
            )
          }
        </div>
      )}
    </form>
  )
}
