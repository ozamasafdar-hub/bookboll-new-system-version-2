import assert from 'node:assert/strict'
import test from 'node:test'
import { createServer } from 'vite'
import { createSSRApp, h } from 'vue'
import { renderToString } from '@vue/server-renderer'
import { walletBusinessSelection, walletDirectoryRows, walletCurrencyTotals, walletMoney } from '../src/lib/walletDirectory.js'

const data = {
  can_manage_payouts: true,
  businesses: [{ id: 1, name: 'First Club' }, { id: 2, name: 'Second Club' }, { id: 3, name: 'New Club' }],
  wallets: [
    { id: 11, business_id: 1, currency: 'AUD', minor_factor: 100, balances: { month_end_minor: 6000, on_hold_minor: 3400, under_process_minor: 1200, awaiting_payout_minor: 10000 } },
    { id: 12, business_id: 1, currency: 'JPY', minor_factor: 1, balances: { month_end_minor: 2500, on_hold_minor: 800, under_process_minor: 150, awaiting_payout_minor: 0 } },
    { id: 21, business_id: 2, currency: 'AUD', minor_factor: 100, balances: { month_end_minor: 0, on_hold_minor: 0, awaiting_payout_minor: 6000, available_minor: -300 } },
  ],
  pending_debts: [{ business_id: 3, currency: 'QAR', amount_minor: 300 }],
  pending_settlements: [{ business_id: 3, currency: 'QAR', amount: 100 }],
}

test('superadmin starts at all businesses, including when returning to the unfiltered route', () => {
  assert.equal(walletBusinessSelection(data), '')
  assert.equal(walletBusinessSelection(data, { payouts: '1' }), '')
  assert.equal(walletBusinessSelection(data, { business: '2' }), '2')
  assert.equal(walletBusinessSelection(data, {}), '')
})

test('business and wallet links select the requested accessible business', () => {
  assert.equal(walletBusinessSelection(data, { business: '3' }), '3')
  assert.equal(walletBusinessSelection(data, { wallet: '12' }), '1')
  assert.equal(walletBusinessSelection(data, { business: '99' }), '')
  assert.equal(walletBusinessSelection(data, { wallet: '99' }), '')
})

test('providers stay in their own business even with another business in the URL', () => {
  const provider = { ...data, can_manage_payouts: false, businesses: [data.businesses[1]], wallets: [data.wallets[2]] }
  assert.equal(walletBusinessSelection(provider), '2')
  assert.equal(walletBusinessSelection(provider, { business: '1', wallet: '11' }), '2')
})

test('the directory retains businesses without settled funds and shows their pending records', () => {
  const rows = walletDirectoryRows(data)
  assert.equal(rows.length, 3)
  const unsettled = rows.find(row => row.business.id === 3)
  assert.equal(unsettled.wallet, null)
  assert.equal(unsettled.pendingFees, 1)
  assert.equal(unsettled.pendingSettlements, 1)
})

test('the AUD wallet excludes earlier currency ledgers without netting business debts', () => {
  const totals = walletCurrencyTotals(walletDirectoryRows(data))
  assert.deepEqual(totals, [
    { key: 'AUD:100', currency: 'AUD', factor: 100, monthEnd: 6000, nextMonth: 1200, inProgress: 16000 },
  ])
  assert.deepEqual(walletCurrencyTotals(walletDirectoryRows({ businesses: [{ id: 1 }], wallets: [] })), [])
})

test('the directory shows AUD amounts and links for businesses awaiting their first AUD settlement', async () => {
  const vite = await createServer({ root: process.cwd(), server: { middlewareMode: true }, appType: 'custom', logLevel: 'error' })
  try {
    const { default: WalletDirectory } = await vite.ssrLoadModule('/src/components/WalletDirectory.vue')
    const html = await renderToString(createSSRApp({ render: () => h(WalletDirectory, { data }) }))
    assert.match(html, /3 businesses/)
    assert.match(html, />AUD<\/h3>/)
    assert.doesNotMatch(html, /JPY/)
    assert.match(html, /Open wallet for New Club/)
    assert.match(html, /No AUD settlements yet/)
    assert.match(html, /1 offline fees awaiting conversion/)
    assert.match(html, /1 payments settling/)
    assert.doesNotMatch(html, /balance owed/)
    assert.match(html, /Under process/)
    assert.match(html, /About available funds/)
    assert.match(html, /Available for payout/)
    assert.match(html, /About funds under process/)
    assert.match(html, /AUD\s*60\.00/)
  } finally { await vite.close() }
})

test('a business with only an earlier currency can open its empty AUD wallet', () => {
  const legacy = { ...data, wallets: [data.wallets[1]] }
  assert.equal(walletDirectoryRows(legacy).find(row => row.business.id === 1).wallet, null)
  assert.deepEqual(walletCurrencyTotals(walletDirectoryRows(legacy)), [])
  assert.match(walletMoney(-4395), /-.*AUD\s*43\.95/)
  assert.match(walletMoney(100, 'JPY', 1), /JPY\s*100$/)
})
