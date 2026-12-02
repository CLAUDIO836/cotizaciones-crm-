import { NextRequest, NextResponse } from 'next/server'

const CRM_API = (process.env.CRM_API_URL ?? 'https://www.transccl.cl/crm-api.php').replace('://transccl.cl', '://www.transccl.cl')

export async function GET(req: NextRequest) {
  const token = req.cookies.get('crm_token')?.value
  if (!token) return NextResponse.json({ error: 'Unauthorized' }, { status: 401 })

  const phone  = req.nextUrl.searchParams.get('phone')
  const convId = req.nextUrl.searchParams.get('conv_id')

  if (phone) {
    const res = await fetch(`${CRM_API}?action=wa_conv_by_phone&phone=${encodeURIComponent(phone)}&token=${encodeURIComponent(token)}`)
    const json = await res.json().catch(() => ({}))
    return NextResponse.json(json, { status: res.status })
  }

  if (convId) {
    const res = await fetch(`${CRM_API}?action=wa_cloud_messages&conv_id=${encodeURIComponent(convId)}&token=${encodeURIComponent(token)}`)
    const json = await res.json().catch(() => ({}))
    return NextResponse.json(json, { status: res.status })
  }

  return NextResponse.json({ error: 'phone o conv_id requerido' }, { status: 400 })
}
