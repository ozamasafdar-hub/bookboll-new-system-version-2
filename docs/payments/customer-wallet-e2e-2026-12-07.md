# Customer wallet and payment acceptance — 7 December 2026

Scope: Railway preview, Stripe sandbox account `acct_1UOIFBRNzQvTDvNU`, Wise sandbox, and isolated local MariaDB tests. No live charges, live refunds or production payouts were initiated. Times and dates in this report use Asia/Qatar unless stated otherwise.

## Result and evidence boundary

Actual Stripe Checkout payments and successful external refunds were verified for a membership, a host's venue booking, an event join, and a mixed credit/card booking. Credit-only booking and cancellation were exercised through the customer API. Saved receipts, booking flags, fee payers, provider/company allocations, exact AUD credit debits and replay behavior were inspected on the deployed database.

The Stripe-to-Wise bank leg was **not externally completed**. A marked, temporary QA bank-receipt/clock bridge made one actual sandbox event credit spendable, so checkout and cancellation could be exercised. Both release gates were checked before that bridge: payment alone did not release credit, and ending the event without the bank receipt did not release credit. The bridge was subsequently removed and the original event-end time restored. Real Stripe status was refreshed to `pending`. This is a controlled integration fixture, not proof of a real bank deposit.

Wise transfers `2150060109` and `2150060110` (AUD 100 and AUD 60) were rechecked against the sandbox API. Their funding exists, but the external simulator refuses further processing with a profile-processing/verification restriction. Both transfers remain reserved and processing in Bookboll. The user confirmed this is the available sandbox boundary. Actual external **sent** and **returned** outcomes remain unverified; those outcomes, retry behavior and fee handling are covered by controlled tests. No status was manually changed to pretend that Wise completed a transfer.

## Actual receipt results

| Scenario | Payment | External result | Final allocation |
| --- | --- | --- | --- |
| Provider membership, QAR 100 | 25201 | Stripe charge and full refund succeeded | Provider retains original AUD 2.59 processing cost; Bookboll commission reversed |
| Host's external-venue booking, QAR 100 | 25202 | Stripe charge and full refund succeeded on host event cancellation | Provider retains original AUD 2.59 processing cost; Bookboll commission reversed |
| Full-online event join, QAR 600 | 25203 | Stripe charge and full refund succeeded on host event cancellation | Original AUD 250.24 gross split into AUD 200.19 host credit and AUD 50.05 Bookboll share. Credit revoked; Bookboll retains AUD 14.05 original gateway cost |
| Mixed booking, QAR 400 | 25275 card portion; 25276–25279 credit portions | QAR 380.05 paid with AUD 158.52 credit; only QAR 19.95 charged and refunded through Stripe | All four bookings cancelled; AUD 158.52 credit restoration awaits recipient recovery; provider retains AUD 0.76 original gateway cost |
| Credit-only QAR 100 booking | 25205 | AUD 41.67 credit spent; no new Stripe charge | Booking cancelled; exact AUD 41.67 restoration awaits recipient recovery |

The credit-only case initially exposed the future-dated exchange-rate source bug described below. The later mixed checkout used the corrected quote selection with receipt 25202 as its real, already-received conversion reference.

External refunds:

- 25201: `re_3UjqM2RNzQvTDvNU0Ly5KZaH`, QAR 100, AUD 41.71 returned.
- 25202: `re_3UjqQdRNzQvTDvNU1VhJzYzW`, QAR 100, AUD 41.71 returned.
- 25203: `re_3UjqRfRNzQvTDvNU1S3uAtM7`, QAR 600, AUD 250.24 returned.
- 25275: `re_3UjqlERNzQvTDvNU1JT26LZP`, QAR 19.95, AUD 8.32 returned.

All four have Stripe status `succeeded`, zero additional refund fee, and no AUD FX difference from the original gross settlement. Original retained processing costs total AUD 19.99: provider AUD 5.94, Bookboll AUD 14.05. All credit spend/return entries net to zero for the provider and Bookboll. Replaying processor reconciliation left the relevant provider-entry count unchanged at 30.

The QA provider already had a negative cleared balance. Therefore the credit refunds correctly remained `refund_pending` instead of issuing unbacked spendable credit. After the originating event payment was refunded, the host also could not reuse its revoked credit. This state is intentionally retained in the audit history; it is not a successful immediate credit-restoration case. Successful restoration after cancelled payout reservation or later cleared debt recovery is separately verified by local and rollback-only deployed tests.

## Defects fixed

1. **Future-dated receipts could supply checkout FX.** Credit quotes now select only confirmed receipts actually paid between now minus 72 hours and now. Three future-dated paid QA records were identified in preview; they are no longer eligible quote sources.
2. **Cancelled/refunded bookings could remain fully paid.** Payment reversal now calls the reversal synchronizer even for a cancelled booking. The newly created QA record affected by this was repaired using that same service. All six test booking records now show cancelled with `full_payment_received=false`.
3. **Pending credit refunds were presented as returned.** The cancellation API and marketplace message distinguish requested credit restoration from the amount actually returned. Mixed payments report cash and credit outcomes separately.
4. **Full online venue payment was confused with Bookboll venue ownership.** Actual venue/business ownership is separate from the full-online-payment flag. An external venue's full-online host booking retains its provider owner and fee allocation.
5. **Source reversal could drop a hold while a credit refund was pending.** Previously the customer-credit backing check counted only spent uses. It could overlook unrecovered provider money after a use changed to `refund_pending` and the original event receipt was refunded or disputed. The hold now includes the affected provider share still awaiting recovery, capped once per business's negative available balance. The company fee already reversed is not held twice. Partial recovery reduces the hold and full recovery removes that provider hold; retained Bookboll processing costs remain real losses.
6. **Event credit copy omitted bank clearing in some views.** Host fee summary, event details and host acknowledgement now consistently explain that AUD credit becomes spendable after both event end and cleared funds.

## Verification

- Financial regression suites cover credit allocation and refunds, monthly provider payouts, Wise retry/timeout/failure/return states, membership and booking refunds, shared charges, owner allocation snapshots, FX rounding, disputes, fee reversals, journal balance/idempotency, saved receipts, reconciliation and concurrency.
- The new source-reversal/pending-refund regression failed before its fix and checks partial recovery, full recovery and preservation of Bookboll's retained processor cost.
- Separate booking-payment synchronization and venue-ownership regressions passed.
- Marketplace production build passed. Existing bundle-size warnings remain; no build error.
- Railway rollback verifiers cover customer wallets, provider accounting, Bookboll wallet, journal and processor reconciliation. They intentionally do not call external gateways and roll back all their synthetic records.
- Actual role checks deny provider/customer access to the platform Customer Wallets dashboard and allow superadmin access.

Final results: **246 distinct financial regression tests passed** across the broad run and the targeted rerun, plus 17 booking-payment synchronization tests and one event-venue ownership regression. The final six-test credit/payout suite passed 37 assertions. On Railway, **169 rollback-only checks passed** (customer 23, provider 38, Bookboll 44, journal 49, processor 15), followed by **8 checks against the actual QA records**. The final preview-wide audit found no credit overspend and no cancelled/refunded booking still marked fully paid.

Code `fe45490a5c69929df8a2311a45e6e782c6b5a202` is deployed successfully: backend/admin `86db88e9-c505-45c3-a8e0-298499edcefa`; marketplace `910f9bdd-98e1-410d-9238-8e4212f83c83`. The QA source-reversal case now holds AUD 122.35 of the test provider's unrecovered balance. This is preview test accounting, not a finding about live funds. [Sanitized machine-readable results](customer-wallet-e2e-2026-12-07.json).

## Remaining gaps and recommended next work

1. **Central journal is still a shadow foundation.** Preview has no journal events and continuous shadow ingestion is disabled. A balanced empty journal does not reconcile the running wallets. Complete source adapters and continuous read-only capture, then compare source/processor/wallet/journal projections before considering authority cutover. Keep the existing dispatcher as the sole money mover.
2. **Imported history is not migration-ready.** The final read-only inventory found 6,112 candidate online receipts, 88 complete saved snapshots and 6,024 unresolved snapshots. Of these, 6,023 lacked exact settlement amounts; 6,017 also lacked confirmed processor/identity/payer metadata. These are overlapping evidence gaps in imported preview data, **not evidence that those funds are missing from live Stripe**. Backfill using actual account/charge/settlement identities; hold unresolved ownership and never invent historical FX or balancing entries.
3. **Pending recovery needs an operational queue.** Show the original payment, refundable tender amounts, provider/company owing the money, current hold, and exact recovery prerequisite. Separate cash-refund completion from pending credit restoration to prevent staff from treating them as the same outcome.
4. **External payout completion remains a release gate.** Maintain the funded Wise test transfers as processing/reserved. Finish actual sent-and-returned bank verification in a supported environment before claiming external payout certification or enabling a new authoritative accounting dispatcher. A future controlled live test requires explicit separate authorization.
5. **Source reversal after credit use requires continuing monitoring.** A late event refund/dispute can remove credit backing after a provider was paid. The corrected hold prevents that amount becoming a Bookboll withdrawal; track and reconcile recovery rather than disguising it as fresh revenue.

No new commercial-policy choice was required for these fixes. They preserve the approved original fee payer, exact AUD credit restoration, nonwithdrawable customer credit, separate loyalty cap, owner-specific revenue, payout approval and settlement-release rules.

## QA cleanup and local evidence

- QA membership 597 archived; event 7 cancelled; its host booking and four mixed-payment bookings cancelled/refunded.
- Listing 68's original visibility/availability settings restored by the API harness.
- Synthetic deposit `QA-BRIDGE-NOT-BANK-25203`, payout `po_qa_bridge_dec07_25203` and its itemization removed. Actual payment/refund and wallet audit records retained.
- No new customer-credit reservation remains stranded; available credit is zero after the source refund.
- Evidence directory: `C:/Users/maxnu/Documents/Codex/payment-qa-output/`. Relevant files: `preview-e2e-refund-evidence.json`, `preview-e2e-mixed-http.json`, `preview-e2e-mixed-inspect.json`, `preview-e2e-mixed-refund.json`, `preview-e2e-final-inspect.json`, `preview-e2e-cleanup.json`, `preview-e2e-audit.json`, `provider-wise-railway-evidence.json`, and regression logs. These local evidence files are not published because the wider harness also contains private QA account details.
