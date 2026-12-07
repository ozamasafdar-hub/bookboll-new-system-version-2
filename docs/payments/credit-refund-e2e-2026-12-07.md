# Credit refund acceptance — 7 December 2026

Scope: optional, funded AUD customer credit refunds, provider permissions, customer agreement, event cancellation preference, and credit reuse. Railway preview only. Operational accounting remains the existing system; the central journal remains non-authoritative shadow accounting.

## Implemented behavior

- Original-payment refund remains the default. Staff can issue nonwithdrawable AUD credit only after recording customer agreement. Customers explicitly choose credit and agree before cancelling an eligible booking.
- Credit requires verified original AUD allocation, original financial owner, exact source settlement/Wise arrival evidence and sufficient cleared, unreserved provider/company funds. Missing funding, old unsupported allocations and financial handovers cannot mint credit.
- Owners/provider admins can refund their own eligible receipts. Exceptions create a platform review request without moving money. Other providers and unrelated customer balances remain inaccessible.
- Original processing costs remain with the saved fee payer. Credit conversion creates no new Stripe refund charge. The Bookboll fee/provider earning is reversed and replaced by customer credit liability.
- Event checkout has a separate, unchecked preference for credit if the host or Bookboll cancels. Saved agreement plus full funding permits credit; otherwise the existing bank refund runs. Voluntary cancellations/no-shows remain nonrefundable. Host entitlement is reversed before joiner credit is issued.
- Credit spending allocates existing backing to the new provider/Bookboll owner. Cancelling that rebooking restores the exact AUD spent, subject to recovery safeguards. Loyalty remains separate and capped at Bookboll's fee.

## Actual preview and Stripe sandbox evidence

The original card charges were created through Stripe sandbox. Cash arrival between Stripe and Wise was represented by explicitly labelled `QA-NOT-BANK-CREDIT-REFUND-*` / `QA-SYNTHETIC-BRIDGE` records. These are test evidence, not actual bank settlement. No live funds moved.

| Scenario | Result |
| --- | --- |
| Provider issues credit for payment 25406 (QAR 500) | AUD 208.64 credited; provider principal debit AUD 187.78; Bookboll reversal AUD 20.86. Original AUD 11.77 processing cost remains provider-paid. |
| Missing customer agreement | Rejected before credit issuance. |
| Repeat provider request | Returned the existing outcome; exactly one refund credit lot. |
| Provider initially has insufficient cleared balance | Credit refused. A separate sandbox receipt was needed to cover the QA provider's existing debt before the refund became eligible. |
| Spend credit on booking 21063 (QAR 100) | Exact saved quote AUD 41.73 consumed; provider AUD 37.56; Bookboll AUD 4.17; no new Stripe checkout. |
| Customer cancels booking 21063 | AUD 41.73 restored; new provider allocation reversed; credit use marked `returned`. |
| Customer UI cancels booking 21054/payment 25407 | Bank selected by default; credit confirmation disabled until agreement. Success displayed AUD 41.73 credited; provider principal debit AUD 37.56; company reversal AUD 4.17; original AUD 2.59 processing cost retained by provider. |
| Stripe read after both credit refunds | Both charges remain sandbox, `amount_refunded = 0`; no duplicate bank refund. Exactly one credit lot per source payment. |
| Final customer credit | AUD 250.37 available; zero reserved, spent, pending-refund or debt balances for this customer's credit. |

The source charges, credit entries and movements remain labelled QA records for audit. The separate company/provider funding receipts remain sandbox-only test backing; do not bank-refund them as cleanup while their backing is allocated to customer credit.

## Automated checks

- Expanded financial regression suite: 74 tests, 542 assertions passed.
- After tightening original-allocation/fee-payer validation: 38 payment/refund tests, 333 assertions passed. This rerun overlaps the expanded suite; counts are not additive.
- Coverage includes consent, original payer, owner scope, unavailable funding, payout reservations, duplicate requests, customer cancellation, membership receipt/access reversals, event preference/default/fallback, external reversal risk, balanced credit-refund journal entries and credit reuse.
- Admin and marketplace production builds passed. Existing chunk-size warnings remain.
- Customer cancellation dialog verified at 390px and 320px: no horizontal overflow, scrollable content and 44px confirmation controls. Consent blocks submission; closing keeps the booking. Staff dialog desktop/mobile checks also passed. Fixed missing payment reference and centered the native customer dialog after the global CSS reset.
- Railway startup executes rollback-only wallet/journal/processor verification. Those fixtures explicitly do not move external funds.

Code `46564bd8ce4482828b8d58c58586ed3a468be221` deployed successfully: backend/admin `ca57cdc3-388e-48c0-8c77-144367dd2af4`; marketplace `58db7573-317b-4068-829d-1c26f3b8b145`.

## Boundaries and remaining external gate

Wise sandbox still cannot complete the profile-verification-dependent funded transfer route. Actual sent/returned Wise payout completion is not certified here. Internal payout reservations, refund recovery and ledger reversal checks are covered by the deployed rollback verifiers; a supported external settlement environment is still required to certify bank completion.

Imported receipts without exact settlement/ownership evidence remain in review. This feature does not backfill them, introduce arbitrary partial-refund rights, enable customer self-service membership refunds, change commercial policies or switch journal authority.

Evidence files are local under `C:/Users/maxnu/Documents/Codex/payment-qa-output/`: `credit-refund-preview-http.json`, `credit-refund-preview-final-audit.json`, `credit-refund-preview-seed.json`. They contain QA account details and are not committed.
