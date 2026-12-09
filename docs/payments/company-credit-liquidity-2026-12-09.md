# Company payout and customer credit backing — 9 December 2026

Bookboll company payouts may include cleared, unused customer-credit backing. This is liquidity, not earned revenue. Customer native-currency entitlements are unchanged. Provider wallet ownership stays separate.

The company balance includes remaining cleared credit lots, excludes reserved/spent/pending-return amounts, and deducts credit already offset against revoked-credit debt. Actual Stripe payout and Wise receipt evidence remains required. Spending decreases backing once; fee income and FX differences retain their existing postings. A company deficit offsets the next company payout. Refund returns restore the same credit lot, without a second grant. Actual payout dispatch still checks Wise cash and concurrent transfer reservations.

The dashboard shows customer-credit obligations separately from earnings. Gateway clearing and refund adjustments are independent statuses. Bank setup begins with an unselected bank country, deriving the currency and route fields.

Voluntary event cancellation retains the captured online payment for Bookboll and revokes host credit. Later cancellation of the event does not refund already-forfeited participants. Host removal automatically returns the online amount as native-currency customer credit, reverses host credit and leaves processing costs with Bookboll. Checkout discloses this policy.

## Verification

Local: wallet/refund/credit/event/cost tests passed across the targeted suites (124 tests, including the new grouped status case). Dashboard and marketplace production builds passed. New coverage includes a company payout consuming cleared credit liquidity, subsequent spend creating a deficit, repeated refunds restoring credit once, voluntary event forfeiture, and host-removal credit refunds.

Stripe sandbox evidence read directly for payment 26362, refund 222: CAD 25.00 refund succeeded; refund balance transaction fee AUD 0.00, original processing fee AUD 1.52; recorded FX gain AUD 0.01. Missing refund-fee evidence now stays pending instead of displaying a fabricated zero.

Railway deployment and deployed verification: pending.
