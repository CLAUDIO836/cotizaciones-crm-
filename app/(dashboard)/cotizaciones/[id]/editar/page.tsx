export const dynamic = 'force-dynamic'
import { getSession, getToken, fetchQuotation, fetchClients, fetchProfiles, fetchCompanies, fetchWaConv } from '@/lib/api'
import QuotationForm from '@/components/quotations/QuotationForm'
import { notFound, redirect } from 'next/navigation'

const CRM_API_STG = (process.env.CRM_API_STG_URL ?? 'https://www.transccl.cl/crm-api-stg.php').replace('://transccl.cl', '://www.transccl.cl')

async function fetchStgQuotation(id: string, userToken: string) {
  try {
    // X-CRM-Token: header custom que Apache pasa a PHP-FPM (a diferencia de Authorization).
    const res = await fetch(
      `${CRM_API_STG}?action=quotations_get&id=${encodeURIComponent(id)}`,
      { cache: 'no-store', headers: { 'X-CRM-Token': userToken } },
    )
    const data = await res.json()
    return data?.data ?? null
  } catch { return null }
}

async function getPipedrivePipelines() {
  const token = process.env.PIPEDRIVE_API_TOKEN
  if (!token) return []
  try {
    const res = await fetch(`https://api.pipedrive.com/v1/pipelines?api_token=${token}`, { next: { revalidate: 300 } })
    const json = await res.json()
    return (json.data ?? []).map((p: { id: number; name: string }) => ({
      id: String(p.id),
      name: p.name,
      color: '#1B8A4B',
    }))
  } catch { return [] }
}

export default async function EditarCotizacionPage({ params, searchParams }: { params: Promise<{ id: string }>; searchParams: Promise<{ stg?: string; conv_id?: string; phone?: string; name?: string }> }) {
  const { id } = await params
  const { stg, conv_id, phone, name } = await searchParams
  const isStaging = stg === '1'
  const session = await getSession()
  if (!session) redirect('/login')
  const userToken = await getToken()
  if (isStaging && !userToken) redirect('/login')

  const [q, clients, sellers, companies, pipelines, waConv] = await Promise.all([
    isStaging ? fetchStgQuotation(id, userToken!) : fetchQuotation(id),
    fetchClients(),
    fetchProfiles(),
    fetchCompanies(),
    getPipedrivePipelines(),
    conv_id ? fetchWaConv(conv_id) : Promise.resolve(null),
  ])

  if (!q) notFound()

  // fecha_salida y fecha_retorno pueden tener hora separada; combinarlos para datetime-local
  function combineDatetime(date?: string, time?: string) {
    if (!date) return undefined
    const d = date.slice(0, 10)
    const t = time ? time.slice(0, 5) : '00:00'
    return `${d}T${t}`
  }

  const quotationData = {
    id: q.id,
    client_id: q.client_id ?? '',
    client_name: q.client_name ?? '',
    client_rut: q.client_rut ?? '',
    contact_id: q.contact_id ?? null,
    vendedor_id: q.user_id ?? '',          // vendedor = user_id en la tabla
    company_id: q.company_id ?? '',
    pipeline_id: q.pipeline_id,
    etapa: q.etapa,
    vehicle_type: q.vehicle_type,
    issue_date: q.issue_date,
    expiry_date: q.expiry_date,
    desde: q.desde,
    hasta: q.hasta,
    fecha_salida: combineDatetime(q.fecha_salida, q.hora_salida),
    fecha_destino: combineDatetime(q.fecha_retorno, q.hora_retorno),
    descuento_pct: q.descuento_pct,
    observaciones: q.observaciones,
    notes: q.notes,
    terms: q.terms,
    tax_pct: q.tax_pct,
    total: q.total ?? 0,
    subtotal: q.subtotal ?? 0,
    pipedrive_deal_id: q.pipedrive_deal_id ?? null,
    periodo_label: q.periodo_label ?? null,
    items: (q.quotation_items ?? [])
      .sort((a: { sort_order: number }, b: { sort_order: number }) => a.sort_order - b.sort_order)
      .map((i: { codigo?: string; description: string; pasajeros?: number; quantity: number; unit_price: number; sort_order: number }) => ({
        codigo: i.codigo ?? '',
        description: i.description,
        pasajeros: i.pasajeros ?? 0,
        quantity: i.quantity,
        unit_price: i.unit_price,
      })),
  }

  return (
    <div className="p-6 max-w-4xl">
      {isStaging && (
        <div className="mb-4 px-4 py-2 bg-yellow-100 border border-yellow-400 rounded text-yellow-800 text-sm font-medium flex items-center justify-between">
          <span>⚠️ Modo staging — los cambios se guardan en la base de datos de pruebas</span>
          <div className="flex gap-2 ml-4">
            <a href={`/api/stg/cotizaciones/${id}/html`} target="_blank" rel="noopener noreferrer"
               className="px-3 py-1 bg-yellow-700 text-white text-xs rounded font-semibold hover:bg-yellow-800">
              🖨 Ver / Imprimir
            </a>
            <a href={`/api/stg/cotizaciones/${id}/pdf`} target="_blank" rel="noopener noreferrer"
               className="px-3 py-1 bg-purple-700 text-white text-xs rounded font-semibold hover:bg-purple-800">
              📄 PDF staging
            </a>
            <a href={`/api/stg/cotizaciones/${id}/propuesta`} target="_blank" rel="noopener noreferrer"
               className="px-3 py-1 bg-green-700 text-white text-xs rounded font-semibold hover:bg-green-800">
              📋 Propuesta staging
            </a>
          </div>
        </div>
      )}
      <h1 className="text-2xl font-bold text-gray-900 mb-6">Editar cotización {q.number}</h1>
      <QuotationForm
        clients={clients ?? []}
        pipelines={pipelines}
        sellers={sellers ?? []}
        companies={companies ?? []}
        userId={session.id}
        quotation={quotationData}
        isStaging={isStaging}
        {...(!quotationData.client_id && (phone || waConv) ? {
          prefilledPhone:       phone ?? waConv?.phone,
          prefilledName:        name  ?? waConv?.contact_name ?? undefined,
          prefilledRUT:         waConv?.contact_rut   ?? undefined,
          prefilledEmail:       waConv?.contact_email ?? undefined,
          prefilledService:     waConv?.service_type        ?? undefined,
          prefilledOrigin:      waConv?.service_origin      ?? undefined,
          prefilledDestination: waConv?.service_destination ?? undefined,
          prefilledDate:        waConv?.service_date        ?? undefined,
          prefilledHoraSalida:  waConv?.service_hour        ?? undefined,
          prefilledHoraRetorno: waConv?.service_hour_return ?? undefined,
          prefilledPassengers:  waConv?.service_passengers  ?? undefined,
          prefilledVehicle:     waConv?.service_vehicle     ?? undefined,
        } : {})}
      />
    </div>
  )
}
