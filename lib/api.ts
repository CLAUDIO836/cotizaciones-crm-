import { cookies } from 'next/headers'

const CRM_API = (process.env.CRM_API_URL ?? 'https://www.transccl.cl/crm-api.php').replace('://transccl.cl', '://www.transccl.cl')

export type UserSession = {
  id: string
  email: string
  name: string
  role: 'superadmin' | 'admin' | 'vendedor' | 'ejecutivo' | 'coordinador'
  created_at?: string
  celular?: string
}

// ── Token helpers (server-side) ───────────────────────────────────────────────

export async function getToken(): Promise<string | null> {
  const store = await cookies()
  return store.get('crm_token')?.value ?? null
}

export async function getSession(): Promise<UserSession | null> {
  const token = await getToken()
  if (!token) return null
  try {
    const res = await crmGet('me', {}, token)
    return (res.data as UserSession) ?? null
  } catch {
    return null
  }
}

// ── Low-level fetch ───────────────────────────────────────────────────────────

async function crmFetch(
  method: 'GET' | 'POST',
  action: string,
  queryParams: Record<string, string> = {},
  body?: unknown,
  token?: string | null,
  revalidateSeconds?: number,
): Promise<{ ok: boolean; data: unknown; error?: string }> {
  const params = new URLSearchParams({ action, ...queryParams })
  if (token) params.set('token', token)
  const url = `${CRM_API}?${params}`

  const cacheOption: RequestInit = revalidateSeconds
    ? { next: { revalidate: revalidateSeconds } }
    : { cache: 'no-store' }

  const res = await fetch(url, {
    method,
    headers: { 'Content-Type': 'application/json' },
    body: body ? JSON.stringify(body) : undefined,
    ...cacheOption,
  })

  const json = await res.json().catch(() => ({}))
  if (!res.ok) throw new Error(json.error ?? `HTTP ${res.status}`)
  return json
}

export async function crmGet(
  action: string,
  params: Record<string, string> = {},
  token?: string | null,
) {
  const tk = token ?? (await getToken())
  return crmFetch('GET', action, params, undefined, tk)
}

export async function crmPost(
  action: string,
  body: unknown,
  params: Record<string, string> = {},
  token?: string | null,
) {
  const tk = token ?? (await getToken())
  return crmFetch('POST', action, params, body, tk)
}

// ── Convenience data fetchers (used in Server Components) ─────────────────────

export async function fetchProfiles() {
  const r = await crmGet('profiles_list')
  return (r.data as UserSession[]) ?? []
}

export async function fetchClients() {
  const r = await crmGet('clients_list')
  return (r.data as Client[]) ?? []
}

export async function fetchPipelines(_all = false) {
  // Pipelines vienen de Pipedrive (misma fuente que el formulario de nueva cotización)
  const token = process.env.PIPEDRIVE_API_TOKEN
  if (!token) return []
  try {
    const res = await fetch(`https://api.pipedrive.com/v1/pipelines?api_token=${token}`, {
      next: { revalidate: 300 },
    })
    const json = await res.json()
    return ((json.data ?? []) as { id: number; name: string; active: boolean }[])
      .filter(p => p.active !== false)
      .map(p => ({
        id: String(p.id),
        name: p.name,
        color: '#1B8A4B',
        active: true,
        sort_order: p.id,
      })) as Pipeline[]
  } catch {
    return []
  }
}

export async function fetchCompanies() {
  // Empresas cambian muy raramente — cachear 5 minutos
  const r = await crmFetch('GET', 'companies_list', {}, undefined, await getToken(), 300)
  return (r.data as Company[]) ?? []
}

export async function fetchQuotationsSummary(filters: Record<string, string> = {}) {
  const r = await crmGet('quotations_summary', filters)
  return (r.data as QuotationSummary[]) ?? []
}

export async function fetchQuotation(id: string, token?: string) {
  const r = await crmGet('quotations_get', { id }, token)
  return r.data as Quotation | null
}

export async function fetchActivities(quotationId: string) {
  const r = await crmGet('activities_list', { quotation_id: quotationId })
  return (r.data as Activity[]) ?? []
}

export async function fetchNotes(quotationId: string) {
  const r = await crmGet('notes_list', { quotation_id: quotationId })
  return (r.data as Note[]) ?? []
}

export async function fetchLeads() {
  const r = await crmGet('leads_list')
  return (r.data as LeadRequest[]) ?? []
}

export async function fetchLeadById(id: string) {
  const r = await crmGet('leads_get', { id })
  return r.data as LeadRequest | null
}

export async function fetchContracts(filters: Record<string, string> = {}) {
  const r = await crmGet('contracts_list', filters)
  return (r.data as Contract[]) ?? []
}

export async function fetchContract(id: string) {
  const r = await crmGet('contracts_get', { id })
  return r.data as Contract | null
}

export async function fetchActivitiesAll(filters: Record<string, string> = {}) {
  const r = await crmGet('activities_list_all', filters)
  return (r.data as Activity[]) ?? []
}

export interface WaConv {
  id: string
  phone: string
  contact_name: string | null
  contact_rut: string | null
  contact_email: string | null
  company_name: string | null
  client_type: string | null
  service_type: string | null
  service_origin: string | null
  service_destination: string | null
  service_date: string | null
  service_hour: string | null
  service_hour_return: string | null
  service_passengers: number | null
  service_vehicle: string | null
  assigned_to: string | null
  assigned_name: string | null
  stage: string
  bot_active: boolean
  wa_draft_quote_id: string | null
}

export async function fetchWaConv(convId: string, token?: string): Promise<WaConv | null> {
  try {
    const r = await crmGet('wa_cloud_detail', { conv_id: convId }, token)
    return r.data as WaConv ?? null
  } catch { return null }
}

export interface BwaPending {
  id: string
  number: string
  created_at: string
  desde?: string
  hasta?: string
  distancia_km?: number
  vehicle_type?: string
}

export async function fetchBwaPending(): Promise<BwaPending[]> {
  try {
    const r = await crmGet('bwa_pending_list')
    return (r.data as BwaPending[]) ?? []
  } catch { return [] }
}

export async function fetchWaConvByQuote(quoteId: string): Promise<{ id: string; phone: string; contact_name: string } | null> {
  try {
    const r = await crmGet('wa_conv_by_quote', { quote_id: quoteId })
    return r.data as { id: string; phone: string; contact_name: string } ?? null
  } catch { return null }
}

export interface WaSolicitud {
  id: string
  phone: string
  contact_name: string | null
  stage: string | null
  created_at: string
  last_msg_at: string | null
  service_origin: string | null
  service_destination: string | null
  service_date: string | null
  service_hour: string | null
  service_passengers: number | null
  service_vehicle: string | null
  service_type: string | null
  client_type: string | null
  contact_email: string | null
  contact_phone: string | null
  company_name: string | null
  contact_rut: string | null
  bot_active: 0 | 1 | null
  handoff_requested_at: string | null
  assigned_name: string | null
  has_lead: 0 | 1
  lead_status: string | null
  lead_id: string | null
}

export async function fetchWaSolicitudes(): Promise<WaSolicitud[]> {
  try {
    const r = await crmGet('wa_solicitudes_list')
    return (r.data as WaSolicitud[]) ?? []
  } catch { return [] }
}

// ── Types ─────────────────────────────────────────────────────────────────────

export interface Client {
  id: string
  name: string
  rut?: string
  email?: string
  phone?: string
  address?: string
  contacto?: string
  telefono_fijo?: string
  telefono_celular?: string
  created_at?: string
}

export interface Pipeline {
  id: string
  name: string
  color: string
  active: boolean
  sort_order: number
}

export interface Company {
  id: string
  name: string
  slug: string
  color: string
}

export interface QuotationSummary {
  id: string
  number: string
  status: 'open' | 'won' | 'lost'
  etapa?: string
  company?: string
  company_id?: string
  total: number
  issue_date: string
  expiry_date?: string
  year?: number
  month?: number
  vendedor_id?: string
  vendedor_name?: string
  client_name?: string
  client_id?: string
  pipeline_id?: string
  pipeline_name?: string
  client_rut?: string
  fecha_salida?: string  // fecha del servicio (departure date)
  created_at?: string
  updated_at?: string   // última vez que cambió el estado (quotation_status_log)
  activity_count?: number  // cantidad de gestiones registradas
  notes_count?: number     // cantidad de notas registradas
  payment_status?: 'paid' | null
}

export interface Quotation {
  id: string
  number: string
  status: 'open' | 'won' | 'lost'
  etapa?: string
  company?: string
  company_id?: string
  issue_date: string
  expiry_date?: string
  subtotal: number
  tax_pct: number
  total: number
  notes?: string
  terms?: string
  desde?: string
  hasta?: string
  distancia_km?: number
  fecha_salida?: string
  hora_salida?: string
  fecha_retorno?: string
  hora_retorno?: string
  fecha_destino?: string
  vehicle_type?: string
  observaciones?: string
  descuento_pct?: number
  contact_id?: string
  pipedrive_deal_id?: string
  user_id?: string
  client_id?: string
  pipeline_id?: string
  quotation_items?: QuotationItem[]
  clients?: Client
  profiles?: { name: string; email?: string }
  pipelines?: { name: string }
  client_name?: string
  client_rut?: string
  vendedor_id?: string
  profile_name?: string
  profile_email?: string
  pipeline_name?: string
  created_at?: string
}

export interface QuotationItem {
  id: string
  quotation_id: string
  codigo?: string
  description: string
  pasajeros?: number
  quantity: number
  unit_price: number
  subtotal: number
  sort_order: number
}

export interface Activity {
  id: string
  quotation_id?: string
  user_id?: string
  user_name?: string
  quotation_number?: string
  client_name?: string
  type: string
  subject: string
  note?: string
  due_date?: string
  done: boolean
  done_at?: string
  created_at?: string
}

export interface Note {
  id: string
  quotation_id?: string
  user_id?: string
  user_name?: string
  content: string
  created_at?: string
}

export interface LeadRequest {
  id: string
  status: string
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
  pasajeros_aprox?: string | number
  fecha_inicio?: string
  service_hour?: string
  service_date_return?: string
  service_hour_return?: string
  service_vehicle?: string
  service_km?: number | string
  service_origin_place_id?: string
  service_origin_lat?: number
  service_origin_lng?: number
  service_destination_place_id?: string
  service_destination_lat?: number
  service_destination_lng?: number
  fecha_implementacion?: string
  observaciones?: string
  frecuencia?: string
  dias_semana?: string[]
  vehiculo_preferido?: string
  establecimiento_nombre?: string
  motivo_viaje?: string
  requiere_factura?: boolean
  crm_notes?: string
  assigned_user_id?: string
  profiles?: { name: string } | null
  ip_address?: string
  created_at: string
  quotation_number?: string | null
  quotation_id?: string | null
}

export interface Contract {
  id: string
  number: string
  status: 'active' | 'expired' | 'cancelled'
  start_date?: string
  end_date?: string
  value: number
  notes?: string
  user_id?: string
  client_id?: string
  quotation_id?: string
  clients?: { name: string; rut?: string; email?: string; phone?: string }
  profiles?: { name: string }
  quotations?: { number: string }
  created_at?: string
}
