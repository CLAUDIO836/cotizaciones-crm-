import { NextRequest, NextResponse } from 'next/server'

const CRM_API = (process.env.CRM_API_URL ?? 'https://www.transccl.cl/crm-api.php').replace('://transccl.cl', '://www.transccl.cl')

export async function POST(req: NextRequest) {
  const token = req.cookies.get('crm_token')?.value
  if (!token) return NextResponse.json({ error: 'Unauthorized' }, { status: 401 })
  let body: unknown
  try { body = await req.json() } catch {
    return NextResponse.json({ error: 'Cuerpo inválido' }, { status: 400 })
  }
  try {
    const res = await fetch(`${CRM_API}?action=wa_cloud_send&token=${encodeURIComponent(token)}`, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      body: JSON.stringify(body),
    })
    const json = await res.json().catch(() => ({ error: `HTTP ${res.status}` }))
    return NextResponse.json(json, { status: res.status })
  } catch (e) {
    return NextResponse.json({ error: `Error de red: ${e instanceof Error ? e.message : 'unknown'}` }, { status: 502 })
  }
}
