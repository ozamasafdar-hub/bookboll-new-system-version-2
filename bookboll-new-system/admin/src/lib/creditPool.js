export const movements = {
  credit:'All activity', issued:'Refund credits', host:'Host earnings', reserved:'Checkout holds',
  released:'Holds released', spent:'Credit spent', returned:'Credit restored', bank:'Card returns',
}

export function legacyPoolLink(to) {
  if (to.path !== '/bookboll-balance' || !Object.hasOwn(movements, to.query.movement)) return
  const {movement,search,from,to:end} = to.query
  return {path:'/customer-wallets', query:{tab:'pool',movement,search,from,to:end}, replace:true}
}

export function sourceAmounts(entry) {
  const total = (rows, states, field) => rows.reduce((amount,row) => amount + (states.includes(row[field]) ? Number(row.amount_minor) : 0), 0)
  const uses = entry.uses || [], cards = entry.bank_refunds || []
  const used = total(uses,['spent'],'state')
  const restoredSoon = total(uses,['refund_pending'],'state')
  const returned = total(cards,['succeeded'],'status')
  const cardPending = cards.reduce((n,r)=>n+(['succeeded','failed','canceled'].includes(r.status)?0:Number(r.amount_minor)),0)
  const checkout = total(uses,['reserved'],'state')
  const eligible = entry.source_type === 'refund_credit' && entry.bank_refund_eligible
    ? Math.min(entry.card_eligible_minor ?? 0, entry.remaining_minor) : 0
  return { used, returned, checkout, cardPending, restoredSoon, eligible }
}

export function sourceStatus(entry) {
  if (entry.state==='card_failed') return 'Card refund failed'
  if (entry.state==='card_requested') return 'Card refund requested'
  if (entry.state==='awaiting_decision') return 'Awaiting choice'
  if (entry.state==='needs_review') return 'Needs review'
  if (entry.remaining_minor > 0) return entry.state.replaceAll('_',' ')
  const {cardPending,restoredSoon,checkout,returned,used} = sourceAmounts(entry)
  if (cardPending) return 'Returning to card'
  if (restoredSoon) return 'Restoration pending'
  if (checkout) return 'In checkout'
  if (returned && used) return 'Used and refunded'
  if (returned) return 'Returned to card'
  return used ? 'Fully used' : 'No credit left'
}
