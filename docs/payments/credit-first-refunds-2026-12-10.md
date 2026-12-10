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

## Railway preview verification

Deployment `5498ff7cb865f6f9960db6ba10d73b546328ecb2` succeeded for the backend/admin and marketplace. The separate business marketing service was skipped because its files were unchanged. The required startup rollback verifiers completed before PHP-FPM became healthy.

Five additional credit-spending tests passed (87 assertions), including a provider refund during the seven-day processing hold, customer/provider refunds after clearing, and both paths after provider payout. Total across the selected release runs: 40 tests, 321 assertions.

An actual Stripe test-mode CAD 100 membership payment was created on Railway preview using `pm_card_visa`. Stripe initially had not yet supplied a balance transaction; the same payment was resumed once its genuine settlement evidence arrived. No fake clearing or Wise receipt was inserted for this test.

- Payment: `26691`; customer: `42251`; credit lot: `62`; provider business: `1477`; wallet: `1097`.
- Credit refund issued CAD 100 and retained the original provider platform fee. Provider ledger moved from AUD 89.38 to AUD -16.75 (original AUD 106.13 gross reversed; retained fee plus original processing cost remain due).
- Platform converted CAD 25 of unused credit to the original card. Stripe refund: `re_3UkwHGRNzQvTDvNU12d0IA9S`, succeeded.
- Retrying the same request produced one Stripe refund only. Credit remaining: CAD 75. Provider ledger unchanged by the bank conversion and subsequent processor reconciliation. Bookboll bank-refund debit: AUD 26.53.
- UI verified on deployed Customer Wallets: CAD 75 available, CAD 25 refunded to original payment, amount-limited bank refund form, and no horizontal modal overflow at 390px viewport. Temporary viewport override reset.
- Customer account wallet Contact us link resolves to `https://ig.me/m/bookboll.qa`. Event earnings remain nonwithdrawable.

No real customer funds or outgoing customer messages were used. Wise movement handling was tested with simulated settlement evidence; this run did not execute an actual Wise transfer. QA rows above remain in preview as inspectable evidence.
