export function payoutStage(p) {
  if (p.status === 'returned' || p.wise?.status === 'returned') return 'returned'
  if (p.status === 'cancelled' || p.wise?.status === 'cancelled') return 'cancelled'
  if (['return_pending','needs_review','cancellation_pending'].includes(p.wise?.status)) return p.wise.status
  if (p.wise?.sent_at || p.status === 'paid') return 'sent'
  if (p.wise?.submitted_at) return 'processing'
  return 'approval'
}
export const payoutLabels = { approval:'Awaiting approval', processing:'Transfer processing', sent:'Sent / recorded',
  return_pending:'Return pending', needs_review:'Needs attention', cancellation_pending:'Cancellation requested',
  returned:'Returned to wallet', cancelled:'Cancelled' }
export const payoutLabel = p => payoutLabels[payoutStage(p)]
