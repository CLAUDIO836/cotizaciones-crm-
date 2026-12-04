import { NextResponse } from 'next/server'
import { crmPost, getToken } from '@/lib/api'

export async function GET() {
  const token = await getToken()
  if (!token) return NextResponse.json({ error: 'Unauthorized' }, { status: 401 })
  const data = await crmPost('dashboard_diag', {}, {}, token)
  return NextResponse.json(data)
}
