# Wallet refunds, disputes and system-fee accounting

## Membership refunds and disputes
Membership receipts now use one cumulative settlement-currency reversal. An in-app refund reserves the provider principal before the Stripe request. Pending and unknown outcomes remain reserved; failed/canceled refunds release the reserve. Current Stripe refund and dispute evidence drives external adjustments, and a won dispute releases its principal once. Original processing costs remain charged.

Refund and dispute webhook handling runs before membership-specific handlers. Periodic Stripe wallet synchronization also reconciles memberships when an event was missed. Settling an already-refunded receipt and replaying events cannot double debit it. Refund creation follows the same business-before-payment lock order as membership settlement.

## System-fee assessment and collection
Same-currency fees debit an existing settlement wallet immediately. For foreign currencies, use the latest confirmed Stripe conversion for that business and currency pair at assessment, save the evidence and fix the amount once. If no verified rate exists, the fee stays pending until a matching settlement supplies one. Stripe balance-transaction exchange rates operate on stored minor-unit amounts.

An assessed fee is not company cash. SystemFeeCollections credits Bookboll only against a matched, recorded Wise deposit and available provider funds, after payout reservations. Partial funding collects only the covered amount. Each company entry links the original provider debit, fee debt, receipt and bank deposit. Voiding a collected membership cash receipt reverses both ledger sides.

The scheduled business-wallets:reconcile-system-fees command repairs outstanding eligible postings and collections idempotently. Existing frozen fee conversions are preserved.

## Verification
- Combined membership, wallet, settlement, payout, access, refund and reporting regression suite: 561 tests, 5,056 assertions passed.
- Admin production build passed.
- preview:verify-wallet-accounting refuses non-preview databases, runs isolated fixtures against deployed code, rolls back every database write, and calls no payment processor. Its synthetic Stripe/Wise evidence tests accounting transitions, not real bank transfers.
- Actual Railway Stripe test-mode checkout/refund/dispute results will be recorded after deployment.
