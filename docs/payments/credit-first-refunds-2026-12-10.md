# Credit-first refunds — 10 December 2026

## Policy

- New customer/provider/payment-detail refunds issue original-currency Bookboll credit only. Provider identity is enforced on the server; selecting a customer-requested reason does not change the fee payer.
- Provider-initiated policy-v4 refunds retain the saved platform fee and debit the provider's refundable share plus that fee. Existing processing costs keep their recorded payer. Historical policies remain unchanged.
- Refunds may cover a selected booking in a pooled checkout. Only explicitly selected booking cancellations release slots.
- Customer self-cancellation follows eligibility and deposit restrictions, returns credit immediately and does not charge the provider a retained platform fee.
- Provider cancellation of credit-paid bookings follows the same retained-fee rule. Held provider earnings reverse against their original hold; the retained fee becomes immediately due. Credits from new bookings still wait seven days before provider payout eligibility.
- Bank refunds are restricted to platform admins/superadmins in Customer Wallets. Only unused available refund credit tied to its original pooled online payment is eligible; event earnings cannot be cashed out.
- Customer Wallet links to https://ig.me/m/bookboll.qa for a bank-refund request. A bank conversion reserves credit before the external request, prevents spending/replay, charges Bookboll only, and restores credit if the refund fails. Unknown outcomes remain reserved for processor reconciliation.
- Actual AUD settlement costs and FX differences adjust Bookboll's ledger. Refund movements are excluded from provider reversal reconciliation and recognized separately in Wise payout reconciliation, preventing a second provider debit.

## Verification

Local selected regressions: 35 tests / 234 assertions passed for original-currency credit, provider fee retention, eligible customer cancellation, pooled booking isolation, paid-out provider debt, membership access reversal, event cancellation, bank-refund authorization/idempotency, failures/timeouts, and actual gateway/FX movement allocation. Additional credit-spending timing cases cover provider/customer returns before and after payout, and during the seven-day hold. PHP syntax checks and both frontend production builds passed.

These automated tests use simulated processor responses. The deployed rollback verifier includes the current membership credit-to-bank conversion and ensures the provider is not debited twice. Actual sandbox and deployment observations will be appended after verification. This is a targeted regression run, not a claim that the entire historical test suite was run.
