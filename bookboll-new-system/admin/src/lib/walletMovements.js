// The same event has different effects on the protected pool and on a seller's wallet.
// Describe the recorded entry, without recalculating any balance from the filtered rows.
export function refundTitle(row) {
  if(!row.refund_status) return row.description
  const item=row.allocation_payment_ids?.length>1 ? row.description : row.product || 'Payment'
  if(row.refund_status==='Refund pending')return item+' refund pending'
  return item+(row.refund_status==='Partially refunded'?' partially refunded':' refunded')
}

export function refundReason(row) {
  if(row.refund_status==='Refund pending')return 'The refund is still being processed. The wallet impact can change.'
  if(row.allocation_payment_ids?.length>1)return 'This checkout combines several receipts. Open the individual payments for their refund details.'
  if(row.amount_minor==null)return 'The final cost is awaiting settlement details.'
  if(row.fee_payer==='provider' && row.stripe_fee_minor>0)return 'Processing fee paid by the provider'
  if(row.bookboll_processing_minor>0){
    if(row.amount_minor===-row.bookboll_processing_minor && !row.fx_adjustment_minor && row.refund_status==='Fully refunded')
      return 'Only the Stripe processing fee remains. Bookboll covers it.'
    return 'Processing fee paid by Bookboll'
  }
  return row.refund_status==='Partially refunded'?'The refund reduced Bookboll’s share of this payment.':'The original payment was refunded.'
}

export function movement(row, ledger) {
  const {type, kind, credit_kind:credit}=row
  const positive=Number(row.amount_minor)>0
  const recipient=row.operator==='event_host'?'the host’s credit and Bookboll fees'
    :row.provider_name?row.provider_name+' and Bookboll fees'
    :row.business_id?'the provider and Bookboll fees':'Bookboll'
  if(ledger==='customer')return row.source_type==='event_earnings'
    ?['host','Host earnings','These earnings came from event participants. They can be spent on Bookboll, including after a cancellation.']
    :['issued','Refund credit','Credit from a customer payment. Only eligible unused credit can go back to the original payment method.']
  if (ledger==='pool') {
    switch(credit) {
      case 'host':return ['host','Host earnings','Event payments funded the host’s spend-only credit. It cannot be sent to a card.']
      case 'issued':return ['issued','Credit issued','The customer received a refund as credit. Its backing is protected from payouts.']
      case 'reserved':return ['hold','Checkout hold','Credit is reserved for checkout. It stays protected until payment completes.']
      case 'released':return ['release','Hold released','Unused checkout credit is available to the customer again.']
      case 'spent':return ['spent','Credit spent','The customer used credit to pay '+recipient+'.']
      case 'returned':return ['reversal','Credit restored','The purchase was reversed and the customer’s original credit was restored.']
      case 'bank':
        if(row.amount_minor<0)return ['refund','Card refund','Credit backing left the pool for the original payment method.']
        if(row.state==='Credit restored')return ['release','Card hold released','The card return did not complete. The credit is available again.']
        return ['hold','Card refund request','Credit was set aside for a return to the original card.']
    }
  }
  if (ledger==='transfers') return ['payout','Payout','This is the requested bank transfer, including fees. Its status shows whether it was sent.']
  if(credit==='advance'||kind==='advance'||type==='credit_refund_advance'){
    if(ledger==='provider')return ['advance','Refund advance','Bookboll covered a refund shortfall. Cleared earnings repay the amount owed.']
    if(type==='system_fee_reversal'||row.metadata?.system_fee_debt_id && !positive)return ['reversal','Recovery reversed','A previous collection from the provider was reversed.']
    return positive?['recovery','Recovery','The provider repaid part or all of a refund advance to Bookboll.']
      :['advance','Refund advance','Bookboll covered a provider shortfall to protect the customer’s refund.']
  }
  if(type==='system_fee_collection'||type==='system_fee_reversal'||kind==='offline_fee'||type==='offline_fee')
    return ['history','Historical fee','This relates to an earlier offline collection. The former offline fee no longer applies to new sales.']
  if(type==='booking_credit_fx'||type==='stripe_fx_adjustment'||type==='booking_credit_fx_return')
    return ['exchange','Exchange adjustment','The checkout and settlement currency amounts differed. This records the exchange difference.']
  if(type==='booking_credit_return'||type==='event_credit_return'||credit==='returned')
    return ['reversal','Credit returned','The sale was reversed to restore customer credit.']
  if(type==='booking_credit_income'||type==='event_credit_income'||kind==='credit_payment'||credit==='spent')
    return ['spent','Credit sale','The customer paid with protected credit. This wallet records its share of the sale.']
  if(type==='card_settlement_difference'||type==='customer_credit_bank_refund'||credit==='bank')
    return ['refund','Card refund','This is the settlement adjustment for a refund to the original payment method.']
  if(type==='event_credit_forfeited')return ['fee','Retained payment','This event payment was retained under the cancellation rules.']
  if(kind==='refund_reversed'||type==='refund_failed'||type==='processor_recovery')
    return ['reversal','Reversal','A prior refund or payment reversal was undone.']
  if(kind==='refund'||type==='refund'||type==='processor_reversal')return ['refund','Refund','A refund or processor reversal changed the seller’s share of the payment.']
  if(kind==='payout_return'||type==='transfer_return'||type==='payout_return')
    return ['reversal','Payout returned','The bank returned funds from an earlier payout.']
  if(kind==='payout'||type==='bank_transfer'||type==='payout')return ['payout','Payout','Funds left the wallet for the receiving bank.']
  if(kind==='payment'||type==='online_payment')return ['sale','Sale','The customer paid online. The provider received the sale amount after applicable fees.']
  if(type==='receipt'){
    if(row.refund_status)return ['refund',row.refund_status,refundReason(row)]
    if(row.amount_minor==null)return ['sale','Sale','The final share depends on settlement details.']
    if(row.adjustment_status||row.amount_minor<0)return ['adjustment','Adjusted sale','This is Bookboll’s share after payment adjustments. See the original payment and costs in Details.']
    if(row.ownership==='Bookboll fee')return ['fee','Platform fee','The customer paid online. This is the platform commission after applicable costs.']
    return ['sale','Sale','The customer paid online. This is Bookboll’s share after applicable costs.']
  }
  if(type==='contract_transfer'||type==='contract_backing'||row.metadata?.handover_lot_id)
    return ['history','Handover','This entry records the transfer of contract rights or cash backing between operators.']
  if(type==='transfer_fee')return ['fee','Transfer fee','The bank transfer fee is recorded separately from the amount sent to the recipient.']
  if(kind==='dispute_fee'||type==='stripe_dispute_fee'||kind==='cancellation_fee'||type==='platform_fee'||type==='processing_fee')
    return positive?['reversal','Fee returned','A previously charged fee was returned.']:['fee','Fee','A fee was deducted from the responsible wallet.']
  return ['adjustment','Adjustment','This entry records a change to the ledger. Check the related record for its source.']
}

export function effect(row,ledger) {
  if(ledger==='transfers'||ledger==='customer')return ''
  const name=ledger==='cash'?'recorded bank balance':ledger==='pool'?'protected pool':ledger==='provider'?'provider wallet':'Bookboll balance'
  if(row.amount_minor==null)return 'Amount pending confirmation.'
  if(Number(row.amount_minor)===0)return 'No change to the '+name+'.'
  return (row.amount_minor<0?'Reduces':'Increases')+' the '+name+'.'
}

// A sale settles at checkout rates. The pool releases the original backing.
export function poolExchange(row) {
  if(row.credit_kind!=='spent' || !Number.isSafeInteger(row.sale_minor) || row.sale_minor<=0 ||
     !Number.isSafeInteger(row.amount_minor) || row.amount_minor>=0)return null
  const delta=row.sale_minor+row.amount_minor
  if(!delta)return null
  return {label:delta>0?'Bookboll covers':'Bookboll receives',minor:Math.abs(delta)}
}

export function traceAmounts(row) {
  if(row.amount_minor==null || row.balance_after_minor==null)return null
  const after=Number(row.balance_after_minor),delta=Number(row.amount_minor)
  if(![after,delta,after-delta].every(Number.isSafeInteger))return null
  return {before:after-delta,delta,after}
}

// Reservations have an original face value but no net movement in the protected pool.
export function poolQuote(row) {
  if(!Number(row.amount_minor)||row.native_minor==null||!row.native_currency||row.native_currency==='AUD')return null
  if(Math.sign(row.native_minor)!==Math.sign(row.amount_minor))return null
  return {currency:row.native_currency,factor:row.native_factor,originalMinor:Math.abs(row.native_minor),audMinor:Math.abs(row.amount_minor)}
}
