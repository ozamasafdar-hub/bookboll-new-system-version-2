import { after, test } from 'node:test'
import assert from 'node:assert/strict'
import { createSSRApp } from 'vue'
import { createServer } from 'vite'
import { renderToString } from 'vue/server-renderer'

const server = await createServer({ server:{ middlewareMode:true, hmr:false }, appType:'custom' })
after(() => server.close())
const { default: Receipt } = await server.ssrLoadModule('/src/components/RefundReceipt.vue')
const { default: CreditSource } = await server.ssrLoadModule('/src/components/CreditSourceSummary.vue')
async function credit(entry) {
  const html = await renderToString(createSSRApp(CreditSource,{ entry, money:n=>String(n/100) }))
  return html.replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
}
test('customer sources show card returns, spending and unspent credit in checkout currency', async () => {
  const result = await credit({source_type:'refund_credit',currency:'CAD',amount_minor:10000,
    remaining_minor:5500, bank_refunds:[{status:'succeeded',amount_minor:2500}],
    uses:[{state:'spent',amount_minor:2000}], bank_refund_eligible:true,card_eligible_minor:5500})
  assert.match(result,/Returned to card CAD 25.00 Remaining credit CAD 55.00 Credit spent CAD 20.00 Total refunded CAD 100.00 Eligible for card refund now 55/)
})
test('a failed card refund stays reserved and cannot be spent or converted again by an admin', async () => {
  const result = await credit({source_type:'refund_credit',decision_state:'card_failed',currency:'QAR',
    amount_minor:1000,remaining_minor:1000,bank_refunds:[{status:'failed',amount_minor:1000}]})
  assert.match(result,/Remaining credit QAR 0.00 Reserved for refund QAR 10.00 Total approved QAR 10.00/)
  assert.doesNotMatch(result,/Eligible for card/)
})
test('host earnings do not show a card refund or a refund total', async () => {
  const result = await credit({source_type:'event_earnings',currency:'QAR',amount_minor:5000,remaining_minor:5000})
  assert.doesNotMatch(result,/Returned to card|Total refunded|Eligible for card/)
  assert.match(result,/Unused credit 50/)
})
async function receipt(evidence, status = 'Fully refunded') {
  const row = { original_minor:10000, original_currency:'QAR', original_factor:100,
    refund_status:status, refund_evidence:evidence, amount_minor:0 }
  const html = await renderToString(createSSRApp(Receipt,{row}))
  return html.split('<h3')[0].replace(/<[^>]*>/g,' ').replace(/\s+/g,' ')
}

test('a card return transfers credit without increasing total refunded', async () => {
  for (const amount of [0, 25, 100]) {
    const result = await receipt({amount:100,card_minor:amount*100,remaining_minor:(100-amount)*100})
    assert.ok(result.includes(`Returned to card QAR ${amount}.00 Remaining credit QAR ${100-amount}.00 Total refunded QAR 100.00`))
  }
})
test('credit usage and holds are shown separately from successful card returns', async () => {
  const result = await receipt({amount:100,card_minor:2500,remaining_minor:4500,pending_card_minor:500,
    spent_minor:2000,reserved_minor:300,restoring_minor:200})
  assert.match(result,/Returned to card QAR 25.00 Remaining credit QAR 45.00 Card return pending QAR 5.00 Credit spent QAR 20.00 Held at checkout QAR 3.00 Credit being restored QAR 2.00 Total refunded QAR 100.00/)
})
test('missing or pending evidence never implies completed refunds', async () => {
  assert.match(await receipt(null),/Returned to card Unverified Remaining credit Unverified Total refunded Unverified/)
  assert.doesNotMatch(await receipt(null,'Refund pending'),/Total refunded|Returned to card/)
})
