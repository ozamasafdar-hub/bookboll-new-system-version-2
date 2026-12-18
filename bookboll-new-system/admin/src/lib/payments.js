/**
 * Payments — Laravel admin API for the Payments page listing.
 * Backend: GET /api/admin/payments/dashboard (Laravel paginator)
 */
import { apiFetch } from './api.js'

export async function fetchPaymentsDashboard(query = {}, { signal } = {}) {
  return apiFetch('/admin/payments/dashboard', { query, signal })
}

export const fetchPaymentDetails = (id, rowId, providerShare = false) => apiFetch(`/admin/payments/${id}/details`, { query:{ row_id:rowId, share:providerShare ? 'provider' : undefined } })
export const previewPaymentRefund = (id, bookingId, partialMinor = null) => {
  const query = new URLSearchParams()
  if (bookingId) query.set('booking_id', bookingId)
  if (partialMinor != null) query.set('partial_minor', partialMinor)
  return apiFetch(`/admin/payments/${id}/refund-preview${query.size ? '?' + query : ''}`)
}
export const requestPaymentRefund = (id, body) => apiFetch(`/admin/payments/${id}/refund`, { method:'POST', body })
export const requestRefundReview = (id, body) => apiFetch(`/admin/payments/${id}/refund-review`, { method:'POST', body })
export const refreshPaymentRefund = id => apiFetch(`/admin/payments/${id}/refund-refresh`, { method:'POST' })
export const previewCheckoutCollection = (id, rowId) => apiFetch(`/admin/payments/${id}/collection-preview`, { query:{ row_id:rowId } })
export const collectCheckoutPayment = (id, body) => apiFetch(`/admin/payments/${id}/collect-checkout`, { method:'POST', body })
export const previewPaymentReview = (id, body) => apiFetch(`/admin/payments/${id}/review-preview`, { method:'POST', body })
export const savePaymentReview = (id, body) => apiFetch(`/admin/payments/${id}/review`, { method:'POST', body })
export const previewPaymentBulk = body => apiFetch('/admin/payments/bulk-preview', { method:'POST', body })
export const savePaymentBulk = body => apiFetch('/admin/payments/bulk-action', { method:'POST', body })
export const fetchPaymentBulkSelection = query => apiFetch('/admin/payments/bulk-selection', { query })
