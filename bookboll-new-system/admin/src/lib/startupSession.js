import { apiFetch, getAdminToken } from './api.js'
import { createStartupRead } from './startupRead.js'

const session = createStartupRead(token => apiFetch('/me', { method: 'GET', token }))
export function primeStartupSession() {
  if (new URLSearchParams(window.location.search).get('preview') !== '1') session.prime(getAdminToken())
}
export const readStartupSession = token => session.take(token)
