# Wallet refunds, disputes and system-fee accounting

## Membership refunds and disputes
Membership receipts now use one cumulative settlement-currency reversal. An in-app refund reserves the provider principal before the Stripe request. Pending and unknown outcomes remain reserved; failed/canceled refunds release the reserve. Current Stripe refund and dispute evidence drives external adjustments, and a won dispute releases its principal once. Original processing costs remain charged.

Refund and dispute webhook handling runs before membership-specific handlers. Periodic Stripe wallet synchronization also reconciles memberships when an event was missed. Settling an already-refunded receipt and replaying events cannot double debit it. Refund creation follows the same business-before-payment lock order as membership settlement.

## Dispute fees
Actual dispute balance-transaction fees follow the receipt's saved original fee payer: provider-paid receipts debit the provider wallet; Bookboll-paid receipts reserve company funds. Winning a dispute restores principal, but a fee is credited back only when Stripe reports a fee return. Shared-charge fee allocation conserves minor units, replay appends nothing, and incomplete evidence preserves the previous verified amount. Principal is reserved even when separate fee evidence is invalid.

Refund eligibility also checks Stripe's current dispute status and explicit is_charge_refundable flag. The historical charge.disputed flag stays true after a win and no longer blocks a verified eligible refund. Open, lost, nonrefundable and mismatched disputes remain blocked.

Dispute costs are stored separately from original processing costs, shown in wallet activity and the processing-cost statement, and included once in analytics. Provider statement metadata contains only its allocation and source identifiers. Polling also covers confirmed Bookboll-paid receipts that have no provider wallet entries.

## System-fee assessment and collection
Same-currency fees debit an existing settlement wallet immediately. For foreign currencies, use the latest confirmed Stripe conversion for that business and currency pair at assessment, save the evidence and fix the amount once. If no verified rate exists, the fee stays pending until a matching settlement supplies one. Stripe balance-transaction exchange rates operate on stored minor-unit amounts.

An assessed fee is not company cash. SystemFeeCollections credits Bookboll only against a matched, recorded Wise deposit and available provider funds, after payout reservations. Partial funding collects only the covered amount. Each company entry links the original provider debit, fee debt, receipt and bank deposit. Voiding a collected membership cash receipt reverses both ledger sides.

The scheduled business-wallets:reconcile-system-fees command repairs outstanding eligible postings and collections idempotently. Existing frozen fee conversions are preserved.

## Verification
- Combined membership, wallet, settlement, payout, access, refund and reporting regression suite: 561 tests, 5,056 assertions passed.
- Admin production build passed.
- preview:verify-wallet-accounting refuses non-preview databases, runs isolated fixtures against deployed code, rolls back every database write, and calls no payment processor. Its synthetic Stripe/Wise evidence tests accounting transitions, not real bank transfers.
- Focused fee/currency regression: 90 tests, 489 assertions passed; membership/dispute timing regression: 115 tests, 1,612 assertions passed.
- Railway deployed rollback check: 25 assertions passed on 5 December 2026. The expected simulated timeout is logged by the refund recovery test.
- Actual Stripe test checkout: membership receipt 24178 (marketplace), QAR 100, AUD 41.66 settlement, AUD 4.17 Bookboll commission, AUD 2.59 processing fee. Full refund removed AUD 37.49 principal, leaving only AUD -2.59 processing cost. Repeated refresh posted no duplicates.
- Actual provider-site Stripe dispute: receipt 24179. Needs-response state removed AUD 37.49 principal; a test win restored it once, returning the net to AUD 34.90.
- Actual offline membership receipt 69: QAR 4 system fee immediately deducted AUD 1.67 at saved Stripe multiplier 0.416598, no extra online sale required; duplicate request did not re-assess it. Voiding restored exactly AUD 1.67.
- The first dispute test exposed a charge-disputed-before-receipt race. Settlement now fetches current dispute evidence before ledger posting; unit coverage and a fresh deployed checkout verify this separately.
- No real bank transfer was performed. Funded Bookboll fee credits, payout reservations, partial collection, void reversals and conservation were exercised with synthetic Stripe/Wise evidence in the rollback-only check.

- Dispute-fee regression: 67 tests, 226 assertions passed; fee statement PDF check passed.
- Railway dispute-fee deployment: 31 rollback-only accounting assertions passed.
- Actual receipt 24179 won-dispute reconciliation: exactly one AUD 25 provider dispute-fee debit; principal restored, provider net AUD 9.90 before cleanup refund.
- Actual receipt 24188 lost dispute: exactly one AUD 25 provider dispute-fee debit; principal remains deducted, provider net AUD -27.59 (original processing fee AUD 2.59 plus dispute fee AUD 25).
- Fresh Bookboll-owned membership receipt 24199: Stripe charged AUD 25; exactly one company-ledger expense, no provider-wallet entry. Stripe test dispute subsequently lost.
- Actual admin/provider browser checks passed for fee visibility and mobile width. QA programs are deactivated after verification; payment and accounting history is retained.

- Final refund/dispute, payment-detail and Stripe-cost regression: 117 tests, 659 assertions passed, including won-dispute refunds and all ineligible-dispute blocks. Across the broad and focused runs, all 580 applicable tests pass.

- Final preview commit 9994ae97 passed all 31 deployed rollback assertions. The actual won-dispute payment 24179 then refunded successfully; provider net AUD -27.59 retained exactly the AUD 2.59 original processing fee and AUD 25 dispute fee. Repeated refund refresh created no duplicate entries. QA membership programs 43, 44, 51 and 58 were deactivated; accounting history was retained.

## Follow-up audit repairs

The follow-up audit reproduced eight failures and the historical cancellation-fee display issue. The fixes preserve original receipts and append or project adjustments from verified evidence:

1. Refunded membership payments reduce the member's received balance. Access is held only for an affected current billing period with an unpaid balance; winning a dispute or replacing the payment can restore it.
2. External refunds of Bookboll-owned receipts reduce company entitlement, including receipts with no provider wallet.
3. Regular Stripe status polling also reconciles booking refunds, so a missed refund webhook cannot leave provider entitlement unchanged.
4. Known refund/dispute balance transactions can be included in mixed automatic payouts. Unknown adjustments remain blocked for review instead of being guessed.
5. Own-spot event fees retain their charge and payment-intent references and participate in confirmed cost accounting.
6. Refund and dispute FX gains/losses follow the original saved processing-fee payer. Separate original processing fees, dispute fees and FX adjustments are not counted twice. Multiple partial reversals use cumulative minor-unit rounding.
7. Refunding the payment that funded a collected system fee reverses unsupported company collection while retaining one provider debt. Later eligible receipts can fund it again.
8. Booking financial flags are rebuilt after reversals, without reviving a cancelled booking or sending a fresh confirmation.

A won dispute with a known withdrawal remains reserved until Stripe supplies the principal return transaction. Historical original-currency provider wallets translate FX costs using their receipt's frozen settlement ratio and retain the exact settlement-currency evidence.

The historical cancellation fee now appears in both its original payment and its separate fee payment. The displayed amount nets fee returns. A completed local fee deduction no longer carries an unrelated “Stripe balance unknown” warning. Unverified payment funds remain under process.

A separate reporting defect found during verification is also repaired: Bookboll-owned membership income and reversals no longer require an external-provider split to be classified. Partial reversals preserve saved internal owned-venue reporting proportions.

The new Bookboll wallet interface and shared clearing revamp are specified in [the wallet revamp plan](bookboll-balance-wallet-revamp-plan.md); they are not implemented by this accounting patch.

### Local verification of the follow-up

- Broad accounting regression: 989 tests, 46,091 assertions passed.
- Final rounding, legacy-currency, repair command and payment-detail run: 96 tests, 680 assertions passed.
- Admin production build passed.
- Real Stripe sandbox charge retrieval confirmed that expanded refund balance transactions include the actual settlement currency, amount, fee and net used by the reversal reconciler.
- Final report, owned-revenue, payment-detail and reversal regression: 102 tests, 1,440 assertions passed.

### Railway preview verification of the follow-up

- Deployed code commit dcd785b1, Railway deployment 0e053421-ee7a-47ae-b475-e2d5aa1b40a8, healthy on 5 December 2026.
- Both migrations completed. The repair command projected four member receipts and repaired 29 booking financial flags.
- The deployed rollback-only verifier passed 38 assertions, including timeout recovery, dispute fee return evidence, membership FX loss and mixed payout ownership. It rolled back its fixtures and moved no external money.
- Existing Stripe sandbox refunds 24165 and 24179 were refreshed twice through the deployed API; both remained succeeded.
- Member 54 now shows received 0 and balance 100, with effective access paused for the affected period.
- Booking 20898 remains cancelled, now has payment_status cancelled and full_payment_received false.
- Payment 24199 is classified as owned_online rather than unclassified.
- Payment 24082 exposes the historical AUD 4 cancellation fee as Deducted. Wallet entry 64 remains Completed with no Stripe clearing block. Both screens were inspected in the actual preview browser.
- The separate simulated payments in that historical wallet still correctly remain awaiting Stripe confirmation; no status or available funds were fabricated for their fake charge references.
- No production change or real bank transfer was made. FX-rate changes and mixed Stripe-to-Wise settlements were tested with controlled processor evidence, not a live bank payout.
