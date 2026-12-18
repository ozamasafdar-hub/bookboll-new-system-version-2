// All wallet figures are in the customer's checkout currency. The server owns
// the spendable balance. Never substitute the AUD backing or a new FX quote.
export function walletMoney(minor, code, factor) {
  const format = new Intl.NumberFormat(undefined, { style: 'currency', currency: code, currencyDisplay: 'code' })
  return format.format(Number(minor) / (factor || 10 ** format.resolvedOptions().maximumFractionDigits))
}

export const isHost = entry => entry.source_type === 'event_earnings'
export const paymentRef = id => 'PAY-' + String(id).padStart(6, '0')
const useLabels = {
  reserved: 'Held at checkout', spent: 'Paid with credit', refund_pending: 'Returning to wallet',
  returned: 'Credit restored', released: 'Checkout hold released'
}
const cardLabels = {
  succeeded: 'Returned to card', failed: 'Card refund failed', canceled: 'Card refund cancelled',
  pending: 'Card refund pending', processing: 'Card refund processing'
}

export function movements(entry) {
  const uses = (entry.uses || []).map(use => ({
    ...use, key: 'use-' + use.id, label: useLabels[use.state] || 'Wallet activity',
    detail: use.booking_id ? 'Booking #' + use.booking_id : use.title ||
      ({ membership: 'Membership', event_join: 'Event entry' }[use.source_type] || '')
  }))
  const cards = (entry.bank_refunds || []).map(card => ({
    ...card, key: 'card-' + card.id, label: cardLabels[card.status] || 'Card refund in progress'
  }))
  return [...uses, ...cards].sort((a,b) => Date.parse(b.created_at) - Date.parse(a.created_at) || b.id - a.id)
}

export function creditInfo(entry) {
  const cards = entry.bank_refunds || []
  const uses = entry.uses || []
  const sum = items => items.reduce((total, item) => total + Number(item.amount_minor), 0)
  const returned = sum(cards.filter(c => c.status === 'succeeded'))
  const returning = sum(cards.filter(c => !['succeeded', 'failed', 'canceled'].includes(c.status)))
  const spent = sum(uses.filter(u => u.state === 'spent'))
  const locked = sum(uses.filter(u => u.state === 'reserved'))
  const restoring = sum(uses.filter(u => u.state === 'refund_pending'))
  const decision = entry.decision_state || entry.state
  const reversed = entry.reversed_minor > 0 && entry.reversed_minor === entry.amount_minor
  const held = ['awaiting_decision','card_requested','card_failed','needs_review'].includes(decision)
  const pending = held || ['pending','on_hold'].includes(entry.state) || Boolean(returning || restoring || locked)
  const available = !held && ['adjusted', 'available'].includes(entry.state) && Number(entry.remaining_minor) > 0
  function status() {
    if (entry.state === 'on_hold' || decision === 'needs_review') return ['Under review','warning']
    if (decision === 'awaiting_decision') return ['Awaiting choice','warning']
    if (decision === 'card_requested') return ['Card refund requested','warning']
    if (decision === 'card_failed') return ['Card refund failed','warning']
    if (returning) return ['Returning to card','warning']
    if (restoring) return ['Returning to wallet','warning']
    if (locked) return ['In checkout','warning']
    if (reversed) return ['Reversed','neutral']
    if (entry.state === 'adjusted') return ['Adjusted','neutral']
    if (entry.state === 'pending') return ['Pending','warning']
    if (Number(entry.remaining_minor) > 0) return ['Available','success']
    if (returned && spent) return ['Part used, rest refunded','neutral']
    if (returned) return ['Returned to card','info']
    if (spent) return ['Spent','neutral']
    return ['Closed','neutral']
  }
  const [label,tone] = status()
  return { returned, returning, spent, locked, restoring, held, pending, available, reversed, label, tone }
}

export function walletFilters(rows) {
  return [
    ['all','All',rows],
    ['available','Available',rows.filter(r => r.info.available)],
    ['refunds','Refunds',rows.filter(r => r.source_type === 'refund_credit')],
    ['host','Host earnings',rows.filter(isHost)],
    ['pending','Pending',rows.filter(r => r.info.pending)]
  ]
}

export function walletRows(entries, currency) {
  return entries.filter(e => e.currency === currency)
    .map(entry => ({ ...entry, info: creditInfo(entry) }))
    .sort((a,b) => Number(b.info.held) - Number(a.info.held) || Date.parse(b.created_at) - Date.parse(a.created_at) || b.id - a.id)
}
