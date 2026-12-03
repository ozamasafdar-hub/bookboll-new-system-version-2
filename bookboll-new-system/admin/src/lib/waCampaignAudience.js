import { apiFetch } from './api.js'

export async function loadWaCampaignTemplates() {
  const res = await apiFetch('/admin/whatsapp/campaign-templates')
  if (!res.success || !res.data?.ok) return { ok: false, error: res.data?.error || res.message || 'Could not load templates.' }
  return { ok: true, templates: res.data.templates || [] }
}

export async function resolveWaAudience(ids) {
  const customerIds = [...new Set(Array.from(ids, String))]
  if (!customerIds.length) return { error: 'Select at least one customer.' }
  if (customerIds.length > 20000) return { error: 'Narrow your selection to 20,000 customers or fewer.' }
  const res = await apiFetch('/admin/whatsapp/campaign-audience', { method: 'POST', body: { customer_ids: customerIds } })
  if (!res.success || !Array.isArray(res.data?.recipients)) {
    return { error: res.message || 'Could not check the selected recipients. Try again.' }
  }
  return res.data
}
