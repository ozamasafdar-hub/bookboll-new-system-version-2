// Run offline on a secure operations workstation. This tool never handles a private key.
import { createHash } from 'node:crypto'
import { readFileSync, writeFileSync } from 'node:fs'
import { join } from 'node:path'
import assert from 'node:assert/strict'

const [dir, owner] = process.argv.slice(2)
assert.ok(dir && owner?.trim(), 'Usage: node scripts/prepare-payment-release.mjs <protected-evidence-directory> <release-owner>')
const read = file => readFileSync(join(dir, file))
const sha = bytes => createHash('sha256').update(bytes).digest('hex')
const { identity, mode } = JSON.parse(read('target.json'))
assert.equal(mode, 'production', 'Use only the actual target identity after separate production authorization')
assert.deepEqual(Object.keys(identity), ['code_sha256','policy_sha256','schema_sha256','database_sha256'])
for (const digest of Object.values(identity)) assert.match(digest, /^[a-f0-9]{64}$/)
const policyText = read('rules-v1.json').toString().replaceAll('\r\n','\n')
assert.equal(sha(policyText), identity.policy_sha256)
const policy = JSON.parse(policyText)
assert.equal(policy.status.production_plan_apply_verify_reverse_runner_implemented, true, 'Historical runner certification outstanding')
const rules = policy.rules.map(rule => rule.id).sort()
const plan = read('plan.json')
const {schema_version, source, operations, exceptions, inventory} = JSON.parse(plan)
assert.equal(schema_version, 1)
assert.equal(source.policy_version, policy.policy_version)
assert.equal(JSON.stringify(source.identity), JSON.stringify(identity))
assert.equal(source.environment, 'production')
assert.equal(inventory?.unclassified, 0, 'Unclassified receipts require review')
assert.ok(Array.isArray(source.cohort) && Array.isArray(operations) && Array.isArray(exceptions))
let previous = 0
for (const {booking_id} of source.cohort) {
  assert.ok(Number.isSafeInteger(booking_id) && booking_id > previous, 'Expected unique ordered bookings')
  previous = booking_id
}
assert.deepEqual(operations.map(op => op.scope), source.cohort, 'Incomplete plan coverage')
assert.ok(operations.length <= 100 && operations.length && exceptions.length === 0 && source.cohort.length === operations.length)
const plan_sha256 = sha(plan)
const checks = [
  'backup_restore','reconciliation_plan','plan_approval','reconciliation_apply','ledger_verification','reversal_rehearsal',
  'financial_regression','writer_acceptance','membership_management','legacy_membership_retirement','promotion_funding',
  'provider_wallet_settlement','wallet_payout_reconciliation','comeback_delivery','stripe_test_mode','refund_webhooks','refund_recovery'
]
const required = {
  financial_regression: ['collected_receipts_once','all_bookboll_fees','checkout_currency_gateway_costs','net_sales_by_role'],
  provider_wallet_settlement: ['aud_settlement_reconciled','no_new_offline_fee','historical_fee_preserved_once','provider_and_company_funds_separated'],
  wallet_payout_reconciliation: ['stripe_status_and_payout_membership','failed_stripe_payout_reheld','late_transfer_excluded_from_closed_month','approved_transfer_once_on_replay','returned_funds_reconciled']
}
const artifacts = {}
for (const id of checks) {
  const raw = read(id+'.json')
  const item = JSON.parse(raw)
  const evidence = read(id+'.evidence')
  assert.ok(evidence.length && item.schema_version === 1 && item.passed === true && item.check === id, id)
  assert.equal(item.evidence_sha256, sha(evidence), id)
  assert.equal(JSON.stringify(item.identity), JSON.stringify(identity), id)
  assert.equal(item.plan_sha256, plan_sha256, id)
  if (id === 'financial_regression') assert.deepEqual([...item.passed_rule_ids].sort(), rules)
  for (const test of required[id] || []) assert.ok(Array.isArray(item.passed_cases) && item.passed_cases.includes(test), test)
  if (id === 'ledger_verification') {
    assert.equal(item.original_receipts_preserved, true)
    assert.equal(item.allocations_conserve, true)
    assert.equal(item.unexpected_changes, 0)
  }
  if (['stripe_test_mode','refund_webhooks','refund_recovery','membership_management','provider_wallet_settlement','wallet_payout_reconciliation'].includes(id)) assert.equal(item.stripe_mode, 'test', id)
  if (id === 'wallet_payout_reconciliation') assert.equal(item.wise_mode, 'sandbox')
  artifacts[id] = sha(raw)
}
const payload = JSON.stringify({schema_version:1, approved_by:owner, approved_at:new Date().toISOString(), identity, plan_sha256, artifacts})
writeFileSync(join(dir, 'unsigned-release-payload.json'), payload, {flag:'wx', mode:0o600})
console.log('Unsigned payload for external owner review. SHA-256',sha(payload))
