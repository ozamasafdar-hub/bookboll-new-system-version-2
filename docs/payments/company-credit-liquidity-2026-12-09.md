# Company payout and customer credit backing — 9 December 2026

Bookboll company payouts may include cleared, unused customer-credit backing. This is liquidity, not earned revenue. Customer native-currency entitlements are unchanged. Provider wallet ownership stays separate.

The company balance includes remaining cleared credit lots, excludes reserved/spent/pending-return amounts, and deducts credit already offset against revoked-credit debt. Actual Stripe payout and Wise receipt evidence remains required. Spending decreases backing once; fee income and FX differences retain their existing postings. A company deficit offsets the next company payout. Refund returns restore the same credit lot, without a second grant. Actual payout dispatch still checks Wise cash and concurrent transfer reservations.

The dashboard shows customer-credit obligations separately from earnings. Gateway clearing and refund adjustments are independent statuses. Bank setup begins with an unselected bank country, deriving the currency and route fields.

Voluntary event cancellation retains the captured online payment for Bookboll and revokes host credit. Later cancellation of the event does not refund already-forfeited participants. Host removal automatically returns the online amount as native-currency customer credit, reverses host credit and leaves processing costs with Bookboll. Checkout discloses this policy.

## Verification

Local: wallet/refund/credit/event/cost tests passed across the targeted suites (124 tests, including the new grouped status case). Dashboard and marketplace production builds passed. New coverage includes a company payout consuming cleared credit liquidity, subsequent spend creating a deficit, repeated refunds restoring credit once, voluntary event forfeiture, and host-removal credit refunds.

Stripe sandbox evidence read directly for payment 26362, refund 222: CAD 25.00 refund succeeded; refund balance transaction fee AUD 0.00, original processing fee AUD 1.52; recorded FX gain AUD 0.01. Missing refund-fee evidence now stays pending instead of displaying a fabricated zero.

Railway preview deployed commit ec56b86b0a83a7d5e977e5abfdf629e7bb81bac7 successfully to backend/admin and marketplace. Browser checks confirmed distinct gateway/refund statuses, an initially blank bank-country selector, Canada/CAD and Australia/AUD routing, and mobile bank-form layout. Company available payout was AUD 320.15: AUD 388.05 cleared customer-credit backing offset the existing AUD 67.90 deficit. Outstanding customer-credit backing was AUD 414.72; entitlements were unchanged.

Deployed event policy probes used real Stripe sandbox captures: full-online QAR 10.00 (AUD 4.17 gross / 0.53 processing) and deposit QAR 5.00 (AUD 2.08 gross / 0.42 processing). For each capture, voluntary cancellation issued no credit and revoked host credit; host removal issued exactly QAR 10.00 / QAR 5.00 customer credit and revoked host credit. Repeated calls created no duplicate credit. All four probes passed. Application fixtures were rolled back; the two sandbox charges remain with QA metadata. These were deployed service/ledger probes, not browser checkout tests.

Limits: the initial new Stripe capture had no balance transaction yet; the refund succeeded after gateway evidence became available. Host-removal reconciliation still needs a retry when that evidence is missing; instant credit is not verified for that interval. No actual Wise bank withdrawal was dispatched. Credit spending on venue bookings is covered; event checkout credit tender was not added or tested by this change.
