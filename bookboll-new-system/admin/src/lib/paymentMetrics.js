// Payments and Analytics deliberately use identical metric keys and definitions.
export const paymentCards = platform => platform ? [
  ['total_sales','Total sales · GMV','Paid and pending sales across all businesses. Excludes cancelled and refunded payments.'],
  ['bookboll_received','Bookboll received','Platform fees and Bookboll’s own-venue share, before Bookboll’s Stripe costs.'],
  ['platform_fees','Platform fees','Agreed Bookboll fees before processing costs.'],
  ['bookboll_processing_fees','Stripe costs · Bookboll','Processing fees Bookboll covers, including fees on deposits.'],
  ['owned_venue_received','Own venues · revenue','Venue revenue after the internal platform fee.'],
  ['owned_pending','Own bookings · to collect','Unpaid platform fees and venue share on Bookboll’s own bookings.'],
] : [
  ['provider_received','Your net earnings','After Bookboll fees, refunds and confirmed processing costs.'],
  ['provider_received_online','Online wallet earnings','Your share of full online payments and online deposits, after platform fees, processing costs and refunds.'],
  ['provider_received_offline','Collected directly','Payments collected by your business, including cash, card and bank transfer.'],
  ['provider_pending','Still to collect','Unpaid amounts due to your business.'],
]

export const bookbollReceiptGroups = [
  { title:'Booking fees', rows:[
    ['external_marketplace_fees','External venue fees · marketplace'], ['external_site_fees','External venue fees · provider websites'],
    ['owned_marketplace_fees','Own venue platform fees · marketplace'], ['owned_site_fees','Own venue platform fees · own website'],
    ['other_channel_fees','Booking fees · channel not recorded'],
  ]},
  { title:'Memberships, events & refunds', rows:[['membership_fees','Membership commission platform fee'], ['event_fees','Events fee'], ['retained_refund_fees','Retained refund fee']] },
  { title:'Bookboll venues and historical receipts', rows:[
    ['owned_online','Own venue share · online'], ['owned_onsite','Own venue share · on site'],
    ['owned_unallocated','Bookboll receipts · historical fee split missing'],
  ]},
  { title:'Payment processing', rows:[['processing_fees','Total Stripe processing costs'], ['provider_processing_fees','Stripe costs covered by providers']] },
]
export const paymentBreakdown = platform => platform
  ? bookbollReceiptGroups.flatMap(group => group.rows)
  : [['provider_received_online','Online payments · your share'], ['provider_received_offline','Direct collections · your share'], ['provider_received_other','Wallet charges & other adjustments']]

export const externalBusinessMetrics = [
  ['provider_total_sales','Total external-business sales','Paid + pending value, including staff-added bookings and Bookboll fees.'],
  ['provider_manual','Collected from staff-added bookings','Gross direct collections. The wallet records agreed offline fees separately.'],
  ['provider_pending','Businesses still to collect','Unpaid provider share that external businesses collect.'],
  ['provider_sales','Sales from marketplace & websites','Customer booking value, including Bookboll fees and arrival balances. Excludes staff-added bookings.'],
]

export const currencyTotals = (summary, currency) => summary.find(row => row.currency === currency) || {}
export const metricValue = (summary, currency, key) => Number(currencyTotals(summary, currency)[key] ?? (key==='bookboll_net_received'?currencyTotals(summary,currency).bookboll_received:0) ?? 0)
