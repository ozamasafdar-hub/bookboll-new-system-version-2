import { readFileSync, existsSync } from 'node:fs'
import { resolve, dirname } from 'node:path'
import { fileURLToPath } from 'node:url'

const root = resolve(dirname(fileURLToPath(import.meta.url)), '..')
const policy = JSON.parse(readFileSync(resolve(root, 'docs/payments/rules-v1.json'), 'utf8'))
for (const suite of ['ProductionPaymentReconciliationTest', 'PaymentReleaseGateTest', 'HistoricalReceiptEvidenceTest', 'ServiceRulesRehearsalTest']) {
  const path = 'tests/Feature/' + suite + '.php'
  if (!existsSync(resolve(root, 'bookboll-BACKEND', path)) || !readFileSync(resolve(root, '.github/workflows/payment-release-checks.yml'), 'utf8').includes(path)) {
    throw new Error('Missing mandatory payment regression suite ' + suite)
  }
}
const ids = policy.rules.map(rule => rule.id)
const feePolicy = policy.rules.find(rule => rule.id === 'P28_INDEPENDENT_MARKET_FEES')
const unifiedMigration = 'bookboll-BACKEND/database/migrations/2026_11_25_000001_unify_website_booking_fees.php'
const unifiedTest = 'bookboll-BACKEND/tests/Feature/UnifiedWebsiteFeeMigrationTest.php'
const feeFlowTest = 'bookboll-BACKEND/tests/Feature/BookingFeeReportingFlowTest.php'
const providerAllocationTest = 'bookboll-BACKEND/tests/Feature/ProviderOnlineAllocationTest.php'
const conversionChecks = ['bookboll-BACKEND/tests/Feature/BookingConversionTest.php', 'bookboll-new-system/web/tests/bookingConversionFlow.test.js', 'bookboll-new-system/web/tests/tracking.test.js']
const releaseWorkflow = readFileSync(resolve(root, '.github/workflows/payment-release-checks.yml'), 'utf8')
if (!conversionChecks.every(file => existsSync(resolve(root, file)) && releaseWorkflow.includes(file.slice(file.indexOf('tests/'))))) {
  throw new Error('Verified checkout/Purchase conversion and browser deduplication tests are mandatory release checks.')
}
if (!feePolicy?.tests?.includes(feeFlowTest)
  || !feePolicy?.tests?.includes(providerAllocationTest)
  || !['tests/Feature/BookingFeeReportingFlowTest.php','tests/Feature/ProviderOnlineAllocationTest.php'].every(test =>
    readFileSync(resolve(root, '.github/workflows/payment-release-checks.yml'), 'utf8').includes(test))) {
  throw new Error('The checkout-to-reporting MySQL matrix is a mandatory release check.')
}
if (!feePolicy?.implementation?.includes(unifiedMigration) || !feePolicy?.tests?.includes(unifiedTest)
  || !readFileSync(resolve(root, '.github/workflows/payment-release-checks.yml'), 'utf8').includes('tests/Feature/UnifiedWebsiteFeeMigrationTest.php')) {
  throw new Error('The unified website fee migration and MySQL regression test are mandatory release checks.')
}
for (const id of ['P29_COLLECTED_PAYMENT_TOTALS','P30_AUD_POOLED_PAYOUTS']) {
  const rule = policy.rules.find(rule => rule.id === id)
  if (!rule || !rule.tests.every(file => releaseWorkflow.includes(file.slice(file.indexOf('tests/'))))) {
    throw new Error('Missing required CI coverage for '+id)
  }
}
if (ids.length < 30 || !ids.includes('P28_INDEPENDENT_MARKET_FEES') || !ids.includes('P27_PROVIDER_WALLET_SETTLEMENT') || !ids.includes('P17_SHARED_ONLINE_PAYMENTS') || !ids.includes('P18_CHECKOUT_BALANCES') || !ids.includes('P19_PAYMENT_REVIEW_ACTIONS') || !ids.includes('P20_SUPERADMIN_BULK_ACTIONS') || !ids.includes('P21_PAYMENT_ANALYTICS_PARITY') || !ids.includes('P22_BOOKING_ACTIVITY_PARITY') || !ids.includes('P24_MANUAL_PROVIDER_MEMBERS') || !ids.includes('P23_ONLINE_MEMBERSHIP_LISTINGS') || !ids.includes('P25_PROMOTION_FUNDING') || !ids.includes('P26_FIRST_VISIT_COMEBACK') || new Set(ids).size !== ids.length) throw new Error('Payment policy rules are missing or duplicated, including payment analytics parity.')
for (const rule of policy.rules) {
  if (!rule.rule || !rule.production_acceptance || !rule.implementation?.length || !rule.tests?.length) throw new Error(`Incomplete rule: ${rule.id}`)
  for (const file of [...rule.implementation, ...rule.tests]) {
    if (!existsSync(resolve(root, file))) throw new Error(`${rule.id} references a missing implementation or test: ${file}`)
  }
}
console.log(`Verified ${ids.length} payment rules and their implementation/test references.`)
