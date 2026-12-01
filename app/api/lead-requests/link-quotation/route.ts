import { NextRequest, NextResponse } from 'next/server'
import { crmPost, getToken } from '@/lib/api'

export async function POST(req: NextRequest) {
  const token = await getToken()
  if (!token) return NextResponse.json({ error: 'No autorizado' }, { status: 401 })
  const body = await req.json()
  try {
    const r = await crmPost('lead_link_quotation', body, {}, token)
    return NextResponse.json(r.data)
  } catch (e) {
    const msg = e instanceof Error ? e.message : 'Error interno'
    const status = msg.includes('no encontrada') ? 404 : 500
    return NextResponse.json({ error: msg }, { status })
  }
}
