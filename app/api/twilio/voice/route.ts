import 'server-only'
import { NextRequest, NextResponse } from 'next/server'
import twilio from 'twilio'

const VoiceResponse = twilio.twiml.VoiceResponse
const CRM_API = 'https://www.transccl.cl/crm-api.php'

export async function POST(req: NextRequest) {
  const body = await req.formData()
  const to       = body.get('To') as string | null
  // Twilio sends From as "client:{identity}" for browser calls
  const fromRaw  = (body.get('From') as string | null) ?? ''
  const userId   = fromRaw.startsWith('client:') ? fromRaw.slice(7) : null

  const twiml = new VoiceResponse()

  if (to) {
    // Registrar quién llamó a este número para routing de llamadas entrantes
    if (userId) {
      // Enviar ambos secretos en headers para que PHP acepte cualquiera de los dos
      const secret = process.env.INTERNAL_PDF_SECRET || process.env.CRM_JWT_SECRET || ''
      const callSid = body.get('CallSid') as string | null
      if (secret) {
        fetch(`${CRM_API}?action=log_outbound_call`, {
          method: 'POST',
          headers: {
            'Content-Type': 'application/json',
            'x-internal-secret': secret,
            'x-jwt-secret': process.env.CRM_JWT_SECRET || '',
          },
          body: JSON.stringify({ user_id: userId, to_number: to, call_sid: callSid }),
        }).catch(() => {})
      }
    }

    const appUrl = process.env.APP_URL ?? process.env.NEXT_PUBLIC_APP_URL ?? 'https://crm.transccl.cl'
    const dial = twiml.dial({
      callerId: '+56229149664',
      record:    'record-from-answer',
      recordingStatusCallback: `${appUrl}/api/twilio/recording`,
      recordingStatusCallbackMethod: 'POST',
    })
    dial.number({
      statusCallback: `${appUrl}/api/twilio/child-status`,
      statusCallbackEvent: ['completed'],
      statusCallbackMethod: 'POST',
    }, to)
  } else {
    twiml.say({ language: 'es-MX' }, 'No se especificó un número de destino.')
  }

  return new NextResponse(twiml.toString(), {
    headers: { 'Content-Type': 'text/xml' },
  })
}
