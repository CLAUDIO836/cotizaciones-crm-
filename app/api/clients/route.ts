import { NextRequest, NextResponse } from 'next/server'
import { crmGet, crmPost, getToken } from '@/lib/api'

const CRM_API = (process.env.CRM_API_URL ?? 'https://www.transccl.cl/crm-api.php').replace('://transccl.cl', '://www.transccl.cl')

export async function GET(req: NextRequest) {
  const token = await getToken()
  if (!token) return NextResponse.json({ error: 'Unauthorized' }, { status: 401 })
  const q = req.nextUrl.searchParams.get('q')
  const id = req.nextUrl.searchParams.get('id')
  const rut = req.nextUrl.searchParams.get('rut')
  if (id) {
    const r = await crmGet('clients_get', { id }, token)
    return NextResponse.json(r)
  }
  if (rut) {
    const r = await crmGet('clients_by_rut', { rut }, token)
    return NextResponse.json(r)
  }
  if (q) {
    const r = await crmGet('clients_search', { q }, token)
    return NextResponse.json(r.data)
  }
  const r = await crmGet('clients_list', {}, token)
  return NextResponse.json(r.data)
}

export async function DELETE(req: NextRequest) {
  const token = await getToken()
  if (!token) return NextResponse.json({ error: 'Unauthorized' }, { status: 401 })
  const id = req.nextUrl.searchParams.get('id')
  if (!id) return NextResponse.json({ error: 'id required' }, { status: 400 })
  const r = await crmPost('clients_delete', { id }, {}, token)
  return NextResponse.json(r)
}

export async function POST(req: NextRequest) {
  const token = await getToken()
  if (!token) return NextResponse.json({ error: 'Unauthorized' }, { status: 401 })
  const body = await req.json()
  let action = 'clients_create'
  if (body._action === 'create_contact') action = 'contacts_create'
  else if (body._action === 'update_contact') action = 'contacts_update'
  else if (body.id) action = 'clients_update'
  // Proxy directo para preservar status codes del PHP (409 RUT duplicado, 422 RUT inválido)
  const params = new URLSearchParams({ action, token })
  const phpRes = await fetch(`${CRM_API}?${params}`, {
    method: 'POST',
    headers: { 'Content-Type': 'application/json' },
    body: JSON.stringify(body),
    cache: 'no-store',
  })
  const json = await phpRes.json().catch(() => ({}))
  return NextResponse.json(json, { status: phpRes.status })
}
