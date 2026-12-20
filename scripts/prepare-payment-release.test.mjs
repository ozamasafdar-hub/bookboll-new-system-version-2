import { test } from 'node:test'
import { createHash } from 'node:crypto'
import { spawnSync } from 'node:child_process'
import { existsSync, mkdtempSync, readFileSync, readdirSync, rmdirSync, unlinkSync, writeFileSync } from 'node:fs'
import { fileURLToPath } from 'node:url'
import { tmpdir } from 'node:os'
import { join } from 'node:path'
import assert from 'node:assert/strict'

const tool = fileURLToPath(new URL('./prepare-payment-release.mjs', import.meta.url))
const sha = bytes => createHash('sha256').update(bytes).digest('hex')
const ids = [
  'backup_restore', 'reconciliation_plan', 'plan_approval', 'reconciliation_apply', 'ledger_verification', 'reversal_rehearsal',
  'financial_regression', 'writer_acceptance', 'membership_management', 'legacy_membership_retirement', 'promotion_funding',
  'provider_wallet_settlement', 'wallet_payout_reconciliation', 'comeback_delivery', 'stripe_test_mode', 'refund_webhooks', 'refund_recovery'
]

// Synthetic identifiers only. No application, network, keys or external evidence.
function fixture(t) {
  const dir = mkdtempSync(join(tmpdir(), 'bb-unsigned-test-'))
  t.after(() => {
    for (const file of readdirSync(dir)) unlinkSync(join(dir, file))
    rmdirSync(dir)
  })
  function write(file, item) {
    const bytes = JSON.stringify(item)
    writeFileSync(join(dir, file), bytes)
    return sha(bytes)
  }
  const policy = { policy_version: 'fixture', rules: [{id:'test'}], status: {production_plan_apply_verify_reverse_runner_implemented: true} }
  const identity = {code_sha256:sha('code'), policy_sha256:write('rules-v1.json',policy), schema_sha256:sha('schema'), database_sha256:sha('test')}
  const target = { mode:'production', identity }
  write('target.json', target)
  const scope = { booking_id:1 }
  const source = {environment:target.mode, policy_version:policy.policy_version, identity, cohort:[scope]}
  const plan = {schema_version:1, source, operations:[{scope}], exceptions:[], inventory:{unclassified:0}}
  const plan_sha256 = write('plan.json',plan)
  const cases = {
    financial_regression:['collected_receipts_once','all_bookboll_fees','checkout_currency_gateway_costs','net_sales_by_role'],
    provider_wallet_settlement:['aud_settlement_reconciled','no_new_offline_fee','historical_fee_preserved_once','provider_and_company_funds_separated'],
    wallet_payout_reconciliation:['stripe_status_and_payout_membership','failed_stripe_payout_reheld','late_transfer_excluded_from_closed_month','approved_transfer_once_on_replay','returned_funds_reconciled']
  }
  const artifacts = {}
  for (const check of ids) {
    artifacts[check] = write(check+'.json', {schema_version:1, passed:true, identity, check, plan_sha256,
      evidence_sha256:write(check+'.evidence',{sample:check}), stripe_mode:'test', wise_mode:'sandbox',
      passed_cases:cases[check], passed_rule_ids:['test'], original_receipts_preserved:true, allocations_conserve:true, unexpected_changes:0})
  }
  const run = () => spawnSync(process.execPath,[tool,dir,'test-only'],{encoding:'utf8'})
  return {dir, write, run, artifacts, plan_sha256, target, plan, out:join(dir,'unsigned-release-payload.json')}
}

test('prepares only the unsigned review file and refuses to replace it', t => {
  const {run, artifacts, out, plan_sha256} = fixture(t)
  assert.equal(run().status, 0)
  const bytes = readFileSync(out)
  const value = JSON.parse(bytes)
  assert.deepEqual(value.artifacts, artifacts)
  assert.equal(value.plan_sha256, plan_sha256)
  assert.equal(value.signature, undefined)
  assert.match(run().stderr, /EEXIST/)
  assert.deepEqual(readFileSync(out), bytes)
})

test('rejects preview, duplicate bookings, changed proof and incomplete case coverage', t => {
  const {dir, write, run, target, plan, out} = fixture(t)
  function reject(pattern) {
    const result = run()
    assert.notEqual(result.status, 0)
    assert.match(result.stderr, pattern)
    assert.ok(!existsSync(out))
  }
  write('target.json',{...target, mode:'workspace'})
  reject(/actual target identity/)
  write('target.json',target)
  write('plan.json',{...plan, source:{...plan.source, cohort:[{booking_id:1},{booking_id:1}]}})
  reject(/unique ordered bookings/)
  write('plan.json',plan)
  write('refund_webhooks.evidence', {tampered:true})
  reject(/refund_webhooks/)
  write('refund_webhooks.evidence',{sample:'refund_webhooks'})
  write('wallet_payout_reconciliation.json', {...JSON.parse(readFileSync(join(dir,'wallet_payout_reconciliation.json'))), passed_cases:[]})
  reject(/stripe_status_and_payout_membership/)
})
