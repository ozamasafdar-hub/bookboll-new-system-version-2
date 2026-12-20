# Payment release review · 20 December 2026

**Production remains blocked.** This is a preview test report. It conveys no permission to change production or release funds. No production connection, live credentials or release signature were used.

## Decision

The Railway preview API reported 6 of 29 checks passing after the lock change. The five prior passes cover payment rules, schema, stored allocations, old academy renewals and paid listing renewals. The new pass covers shared locks. Each check below appears once in the list of 24 that were open. The last 17 require individual signed evidence references for the actual target. These results support review. Only target-specific signed evidence can clear those 17 checks.

| Check | Result on preview | Still needed for release |
| --- | --- | --- |
| shared_locks | **Passed**. Two PHP processes contended for the same database lock, then acquired it after release. The report cache warmed successfully. | Repeat on target infrastructure. |
| environment | Correctly identified the isolated workspace. | Authorized target database and environment. |
| production_runner | Two controlled corrections were applied, retried, verified and reversed in a restored copy. | Independent review of all intended cohorts and coverage. The runner remains bounded to 100 bookings per reviewed batch. |
| signed_approval | No official approval created. | External release owner signs the verified payload. |
| release_identity | Preview identity kept separate. | Match code, policy, migration history and database to the actual target. |
| plan_identity | The test plan was deterministic. | Exact hash of the reviewed target plan. |
| stripe_configuration | Used sandbox records. | Verify live credentials and webhook configuration separately after authorization. |
| backup_restore | Restored a fresh preview copy in an isolated database. | Target backup and restore evidence. |
| reconciliation_plan | All preview payments inventoried. | Complete target cohort list and exception review. |
| plan_approval | A disposable rehearsal key authorized only the two test corrections. | Owner approval of the target plan. |
| reconciliation_apply | Repeated application preserved the result. | Audited target execution with writers stopped. |
| ledger_verification | Allocations and original balances reconciled. | Target receipt, currency, owner and allocation checks. |
| reversal_rehearsal | Reverse and replay restored the original totals and fingerprints. | Match target restore point and correction scope. |
| financial_regression | Verified 30 rule references, financial arithmetic, commission and fee tests. | Evidence for all 30 rules and the four revenue checks. |
| writer_acceptance | Automated write-path tests and read-only checkout checks on both storefronts. | Review evidence for all writers in the target release. |
| membership_management | Membership suites and historical payments checked. | Test-mode evidence covering the full enrolment, trial, attendance and collection lifecycle. |
| legacy_membership_retirement | Both local renewal blockers clear on preview. | Verify retirement with the billing processor and the target records. |
| promotion_funding | Booking funding, loyalty and deposit tests ran. | Trace each funding source and the retained deposit rules. |
| provider_wallet_settlement | Provider and company reserves reconciled. New offline sales have no system fee, historical charges remain auditable once. | Target evidence for all settlement cases. |
| wallet_payout_reconciliation | Sandbox evidence for two transfers matched. One debit mismatch remains under review. | Resolve the discrepancy, verify completed transfer, payout membership, failure and return evidence. |
| comeback_delivery | Timing, consent and repeat-delivery cases covered locally. | Controlled delivery evidence, with no real customer contact during preview verification. |
| stripe_test_mode | Checked an existing sandbox charge and refund against processor records. | Attach test evidence to the actual target identity. |
| refund_webhooks | A bad signature was rejected. Two valid replays produced one receipt. | Preserve target-specific signed delivery evidence. |
| refund_recovery | Automated recovery and protected-credit checks. | Test-mode recovery evidence bound to the reviewed release. |

## Reconciliation

- The copy contained 22,654 payment records in AUD, CAD, PKR and QAR, with zero unclassified. The 16,506 receipt groups checked before the exercise increased to 16,508 with the two synthetic corrections and returned to 16,506 after reversal. All three checks found zero invalid groups. The original five-table financial fingerprint was unchanged.
- The running preview had zero wallet, activity, allocation bucket or reserve differences, zero unverified reserves and zero unmatched returns. Protected customer credit was AUD 254.94. Pending refund reserves were AUD 0.00. Provider transfers accounted for AUD 246.20 separately. These recorded amounts do not establish bank clearance.
- Historical checks covered 2,358 online bookings, 70 paid memberships and five event payments. The 1,909 internal rates and 288 retained amounts reconcile the earlier 2,197 commission issues. All 2,340 preview fallback deadlines were verified as later decisions. No acceptance history or completed refunds were rewritten.
- Existing Stripe test records matched payment amount, currency, gross, processor cost and net. The refund had succeeded. The charge settlement was pending. On the restored copy, webhook responses were 400, 200 and 200 with one receipt and no balance change.
- Wise reported one funding record each for two processing provider transfers. Payout **#9** failed the approved debit comparison (HTTP 409). Keep it reserved. Compare the original approved quote and existing transfer in Wise sandbox before any resolution. Do not send a replacement. The company transfer sampled was cancelled and the sent-history query returned no completed example. Local tests cover completed and returned flows.
- No payment, payout, cancellation or refund was initiated through a processor during these checks. No new approval or production certificate was created. The temporary restore worker and disposable key were removed.

## Verification trail

- Railway preview branch `codex/payments-railway-preview`. Rehearsal build `14cb51d171947fe923723bc4b5bbbaad468f81ed`. Runtime after worker removal `8f49279eb2864f4358d14135830598a1d2055b82`.
- Preview inventory SHA-256 `5baf22aabe2cb636b8694606721f544eb58611d519d8b781151adeae26244e66`.
- Two-booking rehearsal plan SHA-256 `5601fe9b208c7147d0743f3f9af84abf969a928bba3cc1eec2c9b26050f1cb3c`. Never reuse this rehearsal plan for production.
- Chrome checked desktop (1474 × 980) and mobile (390 × 844) in light and dark themes. All 24 storefront checks passed across bookings, memberships and events. Checkout holds were intercepted. Admin payment details, customer history, provider terms and exceptions, and policy history also passed. A browser fixture supplied the fallback label for a sample account without that history. The full deadline count came from the server. Two whole-event cancellations showed QAR 20.00 returned to credit and QAR 50.00 to card respectively, with host earnings reversed. Three upcoming customer-cancellation deposit cases retained their deposits.
- Local regression coverage comprised 230 backend suites across the initial run and targeted reruns, 813 frontend tests, three application builds, 86 payment-report assertions and two offline evidence tests. The first run identified a missing SQLite driver, stale role and commission fixtures and partial SQLite schemas that affected later tests in the same PHP process. The reruns used disposable databases and corrected fixtures. No changes were made to role grants or refund eligibility in the application.
- The [release instructions](ENFORCED_RELEASE_CHECKS.md) describe the evidence format. The offline preparer needs the actual target identity, policy, reviewed plan, and 17 report and proof pairs. It rejects workspace targets, incomplete case coverage, changed evidence and repeated bookings. It does not sign anything.
