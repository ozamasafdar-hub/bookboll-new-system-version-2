import {payoutStage} from './payoutState.js'

export const periodOf = p => p.period_label || p.cycle
export function periodRows(rows,period) {
  return period ? rows.filter(row=>periodOf(row)===period) : rows
}
export function sentTotal(rows) {
  return rows.reduce((sum,p)=>sum+(p.status==='paid' && payoutStage(p)==='sent'?Number(p.amount_minor):0),0)
}
export function monthRange(month) {
  if(!/^\d{4}-(0[1-9]|1[0-2])$/.test(month))return {from:'',to:''}
  const [year,m]=month.split('-').map(Number)
  return {from:month+'-01',to:month+'-'+new Date(Date.UTC(year,m,0)).getUTCDate()}
}
export function bankReady(review) {
  return !!review && !review.blocked_reason && Number.isFinite(review.bank_minor) && review.max_debit_minor>0
}
