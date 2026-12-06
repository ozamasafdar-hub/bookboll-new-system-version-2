# Accounting implementation and verification

Policy version: `bookboll-accounting-2026-12-06-v1`, approved 6 December 2026.

## Release boundary

### Reconciliation increment, 6 December 2026

The subsequent increment adds immutable Stripe movement-to-journal links, complete gross/fee/net checks, signed availability transfers, netted charge/refund/dispute payout batches, bank-backed release of saved provider shares, and durable unresolved-allocation evidence. Unknown external cash is recorded without guessing its owner; conflicting or unallocated batches remain held. Returned funds cannot be released with their original payment's earlier payout. Foreign-currency debt recovery from returned/mixed credit lots stays held until that return's specific FX allocation is supplied; already-fixed AUD debt can be recovered.

`accounting:reconcile-processor` is an explicit, gated read-only Stripe operation with shadow journal writes. It verifies the connected account, finishes every itemization page before posting, and never claims Wise arrival or initiates money movement. It does not constitute continuous ingestion or complete source coverage. The 30-day complete shadow period remains unstarted.

**Live evidence found and corrected an existing-path bug:** the payout-filtered Stripe balance-transaction list can include the payout's own negative transaction. The former Wise deposit reconciliation summed that withdrawal with its funding receipts and could reject a valid deposit. `StripePayoutItemization` verifies that exact withdrawal separately; both existing Wise reconciliation and the new command use it. Six of seven live automatic payouts reconcile exactly after that separation. The earliest also includes a previous manual payout and is explicitly held for separate bank reconciliation, rather than dropping every payout-type transaction. This live check was read-only and did not verify Wise receipt, change balances or send money.

Tax and earned-income reporting are deferred at the owner's explicit request. They do not block wallet development; no new tax rules or earned-profit classification are inferred.

The reconciliation increment is deployed as `bf06b80d1d2c890dac87bc4ab761fee07aa369b1`, Railway deployment `1dda8a01-8172-44da-bc0b-85081f525615` (SUCCESS; `/up` HTTP 200). On 6 December at 04:01 Qatar time the new processor verifier passed **15 checks**, the journal verifier **49**, and the existing provider/company wallet verifiers **38/44** against `bookboll_preview`. These checks rolled back their synthetic records and made no external calls. Local regression results for this increment: **139 tests / 602 assertions** (70 isolated accounting/parser tests, 67 existing wallet tests, and 2 independent-process concurrency tests). These overlap the foundation runs below and must not be added as unique test totals. [Machine-readable evidence](accounting-processor-preview-verification-2026-12-06.json).

This release implements the isolated shadow journal foundation. It is **not an authoritative cutover or a completed implementation of all 78 acceptance criteria**. Existing booking, payment, wallet and payout dispatch paths remain the financial authority. The new services have no Stripe/Wise send capability. `ACCOUNTING_SHADOW_ENABLED` defaults to false; it gates the explicit capture import command, not the existing money dispatcher. No production flag or monetary balance is changed by this release.

The approved decisions are recorded in [the policy register](ACCOUNTING_POLICY_DECISIONS.md). Provider requests are to be generated automatically at month-end, approved by superadmin, then executed automatically. Bookboll withdrawals alone are manually initiated and approved. The new journal's future dispatch integration must implement that approved flow; the foundation does not claim to have replaced the current worker.

## Implemented foundation

- Balanced integer-minor-unit journal events, immutable evidence versions, saved owner/fee-payer snapshots, source identity, policy version and audit actor/reason.
- Database update/delete protection and compensating reversal links. Database administrators still require separate DDL/backup controls before cutover.
- Scope locks and database uniqueness serialize shared-pool operations. Repeated identical events reuse the original posting; changed facts conflict.
- Complete-charge capture allocation, including multi-provider charge children, Bookboll-owned receipts and distinct processing-fee payers. A receipt/charge cannot be recaptured with a different balance-transaction identity.
- Saved-receipt capture adapter, isolated from legacy wallet writes. Missing original ownership or exact settlement evidence is rejected, not guessed from current venue ownership.
- Charge-only and supported mixed positive automatic Stripe payout membership with unique Wise arrival reconciliation. Calendar Wednesday and Stripe availability alone do not release entitlement. Unknown, manual, negative or incomplete batches remain held pending their complete reconciliation adapter.
- Original-currency system-fee debt and oldest finalized debt collection using each eligible funding receipt's actual gross conversion. No second revenue/cash posting; unrelated fee collection survives a later refund.
- Identified full/reviewed partial refund authorization, actual settlement, original-fee-payer FX/cost allocation and proven no-effect failure compensation.
- Identified full dispute debit/loss/actual return and separately evidenced dispute fees/returns, including provisional versus finalized provider debt.
- Shadow payout reservation, confirmed funding/sending, no-effect cancellation and actual partial principal returns. Provider money is protected from company withdrawal. Wise fees reduce the receiver's amount. Unknown outcomes retain reservations.
- Approved payout policy evaluation: owner/cash capacity, fresh verification, reconciliation, suspension, fingerprint approval and whole-request exceptions. AUD 50 minimum is beneficiary principal after fees; ceilings use source debit.

## Verification performed

- Local SQLite regression tests for the new posting/policy services, including repeated identities, fees, FX, source allocation and exceptions.
- Two independent PHP processes on MariaDB: simultaneous competing reservations cannot overspend; duplicate requests create one reservation.
- Existing cancellation, wallet audit, availability, settlement, Bookboll wallet, security and shared-charge suites remain passing.
- `preview:verify-accounting-journal` runs the real database write path with synthetic receipt/settlement/refund/dispute/payout fixtures and the 19 literal posting examples. It performs 49 checks, rejects history tampering, makes no gateway calls and rolls back every fixture write.
- `accounting:shadow-readiness` reports saved source-field coverage, by module and missing-evidence category. It does not turn imported data into verified Stripe/Wise evidence and does not authorize payout.

Local results on 6 December 2026: **318 tests / 1,339 assertions passed**: 54 new isolated accounting tests (242 assertions), 2 real MariaDB concurrency tests (11), 57 existing cancellation tests (186), and 205 existing wallet/audit/clearing/security/shared-charge tests (900). The rollback verifier separately passed 49 checks on MariaDB. The document validator passed all references and the 19 literal scenarios / 168 events / 355 lines; example SHA-256 is `59cd3533c0f4d7e0d05d4c512ce2529cde8fd352344182bc4efe8d8e485e562b`.

The MariaDB verifier caught ISO timestamp strings that SQLite accepted; debt due dates now normalize to UTC database timestamps. Duplicate receipt/charge identities and the net-after-Wise-fee provider minimum also have dedicated regressions. Passing these checks is not proof of live settlement or a 30-day observation period. Railway deployment evidence is appended after deployment verification.

## Work remaining before authoritative operation

Railway preview deployment `41187ddb-a717-46de-ae43-862306464310`, code `f3f9d11a9cc90e365d4bf69b073cde18a63116c2`, succeeded on 6 December 2026. `/up` returned HTTP 200. At 03:28 Qatar time the journal passed 49 checks against `bookboll_preview`; the existing provider and company wallet verifiers also passed 38 and 44 checks respectively. Their records rolled back and no external payment calls were made by these verifiers. [Machine-readable evidence](accounting-shadow-preview-verification-2026-12-06.json).

The preview's imported-history inventory contains 6,108 candidate online receipts: 6,057 bookings and 51 memberships. Only 85 have the complete saved fields checked by this inventory; 6,023 lack exact settlement amounts, including 6,017 also missing confirmed processing/settlement identity/payer metadata. This is **an evidence-coverage gap in the imported preview data, not a finding that money is missing or a count of live Stripe payments**. Backfill must resolve each real processor/account identity and source receipt before migration can reconcile. Do not invent rates, owners or historical adjusting entries to make these totals agree. Continuous capture ingestion remains off, and the 30-day complete shadow observation has not started.

| Area | Remaining work and gate |
| --- | --- |
| Source coverage | Persistent adapters for every F01–F26 family, original pending capture, offline fee assessment/cancellation, plans/domains, promotions and supplier obligations. Capture-field completeness alone is insufficient. |
| Processor reconciliation | Mixed positive automatic batches now reconcile supported capture/refund/dispute components. Remaining: negative/manual/failed/reversed payouts, full statement opening/closing balances, bank-source ingestion and reviewed corrections. Unallocated or incomplete batches stay held. |
| Complex reversals | Unknown external cash and durable review suspense now exist. Remaining: review/resolution workflow, overlapping/partial disputes, out-of-order fee notifications, failed-refund cash returns and post-resolution transitions. Foreign-debt collection on returned funds needs the return's own FX allocation. |
| Bank costs | Wise returned-fee and separately proved return-cost adapters; actual arrival/return/timeout evidence. Unreturned principal remains a claim, never an invented fee. |
| Eligibility and payouts | Persisted source-lot cutoff selection, approval/outbox worker, exact request replacement rules, global suspension at all dispatch boundaries, counters tied atomically to reservations, fresh external verification and one dispatcher authority epoch. Pure policy tests do not establish these integrations. |
| Projections and operation | Rebuildable provider/company wallet projections, source-to-journal discrepancy queues, dashboard alerts, liquidity and owned-cash reconciliation, ongoing scheduler ingestion with durable checkpoints. |
| Historical migration | Read-only backfill, explain every source/owner/currency difference, approve correction batches, compare existing balances without overwriting them. No balancing plugs. |
| Accounting classification | Tax and earned-income reporting are explicitly deferred by the owner. Keep captured receipts deferred/unclassified; do not make this a blocker for wallet development or invent mappings. |
| Release | At least 30 days of complete parallel shadow operation including a real month-end, full acceptance matrix, reconciliation, recovery rehearsal, authorized controlled external settlement tests and explicit cutover approval. This period has not started with this foundation deployment. |

## Recovery

This phase can be disabled by leaving capture ingestion off. Existing business tables and dispatch paths do not depend on the shadow tables. Retain a populated journal and its evidence: its migration intentionally refuses a destructive rollback after postings exist. Preview verifier writes are rolled back. Later cutover rollback must use the authority-epoch/outbox recovery design in the specification, not dual dispatch or deletion of financial history.
