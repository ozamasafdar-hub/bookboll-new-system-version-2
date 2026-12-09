# Refund debts and credit booking holds — 9 December 2026

## Implemented policy

- Eligible provider online refunds may debit an already-paid share into provider debt. Actual gateway pending, failed and succeeded states remain authoritative.
- Bookboll-credit refunds reach the customer immediately. Bookboll advances any provider shortfall and records recovery from that provider's future cleared earnings, without a second debit.
- Refunds of credit-paid bookings restore credit immediately, including credits originally earned from events. A provider's unpaid share is reversed; an already-paid share remains owed. Historical pending returns are not silently migrated.
- New provider earnings from credit-paid bookings process for seven days from consumption. The same hold applies to the credit portion of mixed payments. Receipt-backed credits also require verified clearing. Returns during processing reverse the original held share and do not manufacture debt.
- Provider debt is visible independently of pending payout reservations. New cleared earnings repay debt before the next payout; an owed ledger balance does not represent bank cash.
- Payment rows show an approximate AUD wallet net using saved receipt/credit conversion evidence. Missing evidence produces no invented estimate.
- Removed the separate Bookboll fees page/nav and redirected old URLs to payment records. Fee accounting remains intact. Direct payment is labelled Paid directly to provider (offline cash, card, cheque or bank transfer).

## Local verification

- Main regression run: 178 tests passed, 1,860 assertions (refund accounting, customer credits, company wallet, reporting and gateway release evidence).
- Additional refund/payout suite: 167 passed initially; three expectations/fixtures required updates for the seven-day rule. Targeted recheck passed all four relevant cases, 48 assertions.
- Admin production build passed. Existing large-chunk advisory only. Git whitespace check passed.
- Four provider after-payout cases cover bookings and memberships, each via online and Bookboll credit. Example: AUD 37.80 owed is deducted from the next AUD 87.00 cleared entitlement, leaving AUD 49.20 for payout. Recovery and replay are idempotent.
- Seven-day boundary, processing cancellation, mixed payments, pending settlement proof, stale payout approval and failed-refund restoration are covered.

## Limitations / separate finding

These checks use disposable fixtures and controlled gateway responses; they do not claim a live bank transfer. The broader ProviderPayoutMatrixTest also exposed a separate QAR 4 discrepancy between its expected offline system-fee headline and the current report (30 versus 34). It was not resolved by altering financial totals in this change.

Railway rollback-only verification and UI results are recorded in the chat after deployment.
