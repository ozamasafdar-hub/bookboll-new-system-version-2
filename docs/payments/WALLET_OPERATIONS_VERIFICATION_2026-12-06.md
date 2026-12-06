# Wallet operations verification — 6 December 2026

## Fee details and receipt links

- Payment details separate original processing, additional refund fees, dispute charges, returned dispute fees, and actual refund/dispute FX. Each component states its saved payer and pairs the original-currency amount with the matching settlement-currency amount.
- These are read-only projections. No extra debit or fee reversal is posted by opening a drawer.
- Cancellation wallet charges link to their actual source entry. Membership links use financial access to the underlying receipt, not current venue operation alone.
- Bookboll's negative-balance drawer explains the actual signed contributions, held collections, payout reservations and reserve. It does not hardcode the reported AUD 34.79 or describe every negative contribution as a refund fee.
- Promotion details use immutable funding snapshots supplied by the promotion implementation. Own-venue wording refers to the collected amount, not a whole contract or offline amount entering the wallet.

## Historical financial handover

Operational responsibility is separate from receipt ownership. An operational venue transfer never silently moves old receipts or their refund liabilities. A separately reviewed financial handover can transfer selected verified AUD receipt entitlements and their accepted refund/dispute obligations; existing collection rights move only when explicitly selected.

Supported accounting safeguards:

- Exact receipt attributes, contract version, settlement amounts and clearing state are revalidated against the approved review under row locks.
- Every entitlement adjustment creates equal and opposite source/target postings. Original payment ownership and processing references remain unchanged.
- Pending entitlements retain the original Stripe release evidence. Additional cleared backing is required when transferring a gross entitlement while its costs remain with the original owner.
- Existing deficits, uncollected provider debts, insufficient cleared/unreserved backing, nonzero compensation and previously handed-over receipts block activation. Offline/unverified/non-AUD receipt lots require separate reconciliation.
- Later reversals follow the selected handover's accepted cost responsibility. Bookboll-paid processing costs remain Bookboll costs.
- A recorded-account row lock precedes payout reservation reads. This prevents MariaDB repeatable-read snapshots from allowing a handover and payout to consume the same funds. The original business and wallet locks follow it consistently.
- Synchronization queries only lots involving the wallet's business (or Bookboll for its wallet), rather than all handovers.
- The authorized wallet entry includes a compact read-only view of the selected original receipt, original/transferred/current amounts, old/new business, accepted costs and obligations. This does not add the original sale to the assignee's payment reports or expose other receipts from the contract.

`FINANCIAL_HANDOVERS_ENABLED` defaults to `false`. The supported path may be enabled in Railway **preview only**, after the deployed rollback verifier succeeds. No production money-movement flag is enabled by these changes. The existing wallet accounting remains authoritative; the separate shadow journal has not been made authoritative or expanded with handover postings in this delivery.

## Local test evidence

The combined financial regression covered these ten files: `PaymentCostDetailsTest`, `PaymentDetailsAndRefundTest`, `BookbollWalletTest`, `FinancialHandoverAccountingTest`, `AccountingRefundTest`, `AccountingDisputeTest`, `StripeRefundGatewayTest`, `MembershipCollectionTest`, `BusinessWalletTest`, and `ProviderWisePayoutTest`.

- Broad run: **268 passed / 2,995 assertions**; one new preview-verifier fixture failed because it hashed the pre-reload model rather than persisted attributes. The fixture was corrected. The entire eight-case handover suite then passed **8 / 37 assertions**, including that verifier. Those eight overlap the broad run and must not be counted twice.
- Separate real-process MariaDB contention suite: **5 passed / 22 assertions**. Both worker launch orders cover payout-versus-handover and refund-versus-handover; concurrent duplicate activation produces one lot and one balanced transfer.
- The contention test initially reproduced a real double reservation (AUD 174 instead of AUD 87). It passed after moving the common row lock ahead of any consistent-read snapshot.
- Admin build passed. `node scripts/check-payment-costs.mjs` passed currency pairing, distinct fee components, payer/return labels and promotion funding rendering. Existing Vite size/import warnings remain.
- Final refund/receipt-access/payout regression after the lock and privacy refinements: **249 passed / 2,898 assertions** across `PaymentDetailsAndRefundTest`, `BookbollWalletTest`, `FinancialHandoverAccountingTest`, `MembershipCollectionTest`, `BusinessWalletTest` and `ProviderWisePayoutTest`. These overlap the broad run and are not additional unique cases. Together with the unchanged earlier cost/journal/gateway cases, all 269 financial cases have passed.
- Additional `ProviderMemberTest` / `ProviderMembershipSuiteTest`: **29 passed / 383 assertions**, with one obsolete approval fixture missing the new required review fingerprint. The fixture was corrected and its independent rerun passed **1 / 5 assertions**, as included in the combined selection below.
- Final handover receipt projection rerun: **8 passed / 53 assertions** (overlapping the existing handover suite). It verifies exact selected receipt evidence and excludes full original payment/customer/bank payloads. Renderer coverage additionally verifies JPY and KWD minor-unit factors.
- Additional refund-authority regression: **1 passed / 8 assertions**. The original provider retains its historical report row; the assignee does not inherit that report row. Neither provider can preview/request an online refund through the platform API, and no refund is created. Existing `PaymentRefundAccess` already restricts these actions to unscoped platform admins/superadmins. Customer cancellation remains separately authorized by customer ownership. This is one additional financial test beyond the 269 above.

## Railway preview verification

Command: `php artisan preview:verify-financial-handovers`

The command requires `preview.enabled`, `preview.workspace` and database `bookboll_preview`. It prevents stray HTTP requests and rolls back all fixtures in a `finally` block. It temporarily enables financial handovers only inside that process and restores the previous setting.

Its ten assertions cover exact pending transfer, no premature available credit, internal verified-clearing evidence, later refund attribution, immutable original receipt ownership, replay idempotency and atomic denial of an unfunded paid-out share. It does **not** create an external Stripe refund or bank transfer and does not claim to verify external settlement arrival.

Deployment results and the final integration regression are recorded below.

## Booking promotions, comeback offers and loading

- Booking promotion/comeback suites cover 57 cases: 21 reminder/authorization cases, 35 funding/usage cases, and the corrected staff-repricing case (10 assertions) rerun independently. These counts include the existing booking funding regressions.
- A checkout consumes one promotion use across all its slots. Usage is restored once only after every slot is cancelled and every external checkout is verified expired and unpaid. Paid/refunded checkouts and unknown/failed expiry outcomes never restore usage.
- The timeout worker now leaves the booking and discount reservation untouched when Stripe expiry times out or remains unconfirmed. Three command-level tests cover timeout, an open session and missing payment-status evidence.
- Staff repricing preserves original ownership and an already-assessed system fee. A decimal zero gift-card balance (`0.00`) no longer incorrectly blocks an ordinary unpaid booking.
- Listing comeback offers require provider or superadmin authorization, save accepted terms, reset on copying, and stop following a former business after reassignment. New offers work on both customer channels. Existing issued offers preserve their earlier restrictions.
- Customer checkout identifies the discount funder; payment and wallet views use the same saved allocation. Bookboll-owned discounted receipts have one company entitlement.
- New listing WhatsApp offers require the approved template configured by `WHATSAPP_LISTING_COMEBACK_TEMPLATE`. Missing configuration is reported for review; it does not fall back to misleading legacy campaign wording. Preview does not send customer messages.
- Admin's selected-wallet coalescing, booking summaries, calendar layout and payment rendering tests passed: 41 cases. Customer membership checkout consent/price/promo tests passed: 13 cases. Both Vite builds passed with existing size/import warnings.

The loading changes use scoped queries, batched wallet totals, request cancellation/coalescing, summary-only booking activity and permission-scoped report response caching. They do not replace the cold historical report rebuild with a persistent read model. Money actions continue to use current locked records, never cached dashboard totals.

Final baseline HTTP samples using the exact default UI query on the existing Railway preview (first/repeat requests, milliseconds): Transactions 12558/1198; wallet directory 1652/1578; selected wallet 1565/1576; wallet statement 614/677; bookings 2443/2537; calendar 692/644. Same-client post-deployment samples will be recorded separately; these are diagnostic timings, not latency guarantees. The old response cache already helped repeated Transactions requests, so an improvement must not be presented as a new 12-second-to-subsecond gain on every request.

## Membership promotion and loading integration regression

- Combined canonical-database run: **214 passed / 3,692 assertions**, with one obsolete approval fixture failing. That fixture now supplies the review fingerprint, an active business, approved venue and the venue contact number used by online memberships; its independent rerun passed **1 / 5 assertions**. All 215 cases in this combined selection have passed. This selection overlaps the financial runs above and must not be added to them as unique cases.
- The selection covers `MembershipCollectionTest`, `ProviderMemberTest`, `ProviderMembershipSuiteTest`, `PaymentReportCacheTest`, `PaymentReportDashboardTest`, `BookingActivityTest` and `BusinessWalletTest`.
- Membership discount tests cover both customer channels and funding parties, saved allocation conservation, actual AUD settlement splits, partial/full refunds, unknown checkout holds, confirmed expiry release, per-user/global usage, retry idempotency and first-invoice-only automatic discounts. Regular manual renewals and recurring invoices retain their full agreed price. Independent Bookboll-operated programs at external venues allocate wholly to Bookboll.
- Offline receipt ownership is now recorded even at a zero fee. Zero-percent and four-percent transfer cases preserve the original business and agreed fee; the latter assesses the original business's debt once. Historical receipts without verifiable ownership remain review-only instead of guessing from the current operator.
- Report cache invalidation now covers financial contracts, assignments, operational transfers, financial handovers and handover lots. Cached dashboard responses remain permission scoped and are never payout authority.

## Rollback-only promotion preview verifier

Command: `php artisan preview:verify-promotion-funding`

The command checks the isolated preview database and workspace configuration, prevents external processor calls and rolls back all fixtures. Its **87 assertions** cover booking and membership funding, channel parity, currency and discount caps, owned revenue, exact AUD membership allocations, full refunds, first payment versus renewals, usage holds/releases and immutable offline fee ownership after an operator change. Local output: `{"promotion_funding":"passed","assertions":87,"rolled_back":true,"external_calls":false}`.

A separate **1-case / 16-assertion** verifier test checks unchanged before/after counts across 15 affected tables. This validates application accounting with simulated processor evidence; it does not claim that an external Stripe payment or bank transfer was performed. Deployed execution is recorded below.

## Venue reassignment, approvals and access

- Operating agreement creation and legacy transfer writes are retired; existing archives remain readable.
- Venue/approval/archive selection passed **29 tests / 138 assertions**. The combined venue and booking-analytics selection passed **24 / 233 assertions**. These overlap earlier runs and are not additive unique-case totals.
- Final focused privacy regressions passed **2 / 33 assertions**: future fulfillment access does not reveal prior sales; each business retains only its own receipts and PDF access; the former owner cannot infer the new owner's paid/due/overdue state through filters; shared membership activity is platform-only after financial handover.
- Canonical staff-enrolment concurrency-lock regression passed **1 / 6 assertions**. Final admin build passed.
- `preview:verify-venue-transfers` performs 13 rollback-only assertions and no external calls. Scheduled activation is idempotent and revalidates approved ownership before applying.

## Deployed Railway results

Code commit `87105dc563d7bbcd4b6bec048b5fa9026dae0f04` deployed successfully to the isolated preview on 6 December 2026. Backend/admin deployment: `dc47595d-8f8d-4842-9cb7-cb878123b816`; customer marketplace/provider-site frontend: `5849dc35-2f30-428c-8fbd-9f072a69426b`. The business marketing service had no relevant source changes and was not rebuilt. All four preview services are online, without deployment failures or pending configuration.

The deployed startup verification passed: provider wallet **38 assertions**, company wallet **44**, shadow journal **49 checks**, processor adapters **15**, promotion funding **87**, venue transfers **13**, financial handovers **10**. Every verifier rolled back its fixtures; no external money moved. Existing production release gates and journal-authority gates remain closed. `FINANCIAL_HANDOVERS_ENABLED` is enabled in preview only.

Authenticated HTTP checks passed:

- Company coverage sums exactly to the displayed negative balance: **-AUD34.79 across 12 entries**.
- Payment PAY-024179 separates **AUD2.59 original processing** from **AUD25 dispute fee**, names the original provider as payer, and links to membership 54. Separate equal/opposite FX movements remain visible; no extra debit is created by this view.
- The selected-business wallet response contains only that business's wallets.
- The approvals API, public frontend and application health endpoints respond successfully.

Individual API samples, first/repeat requests in milliseconds:

| Endpoint | Before | After |
| --- | ---: | ---: |
| Transactions | 12558 / 1198 | 11706 / 431 |
| Wallet directory | 1652 / 1578 | 596 / 591 |
| Selected wallet | 1565 / 1576 | 1076 / 928 |
| Wallet statement | 614 / 677 | 656 / 656 |
| Bookings | 2443 / 2537 | 2151 / 2008 |
| Calendar | 692 / 644 | 713 / 694 |

These are two samples from the same client, not complete browser-load measurements or latency percentiles. Wallet directory and repeat Transactions improved materially; statement and calendar API timings are effectively unchanged. Calendar and booking frontend changes also avoid duplicate/stale requests. The uncached payment-history rebuild still takes approximately 12 seconds; no durable reporting projection is claimed.

Sanitized machine-readable evidence is in [WALLET_OPERATIONS_PREVIEW_EVIDENCE_2026-12-06.json](WALLET_OPERATIONS_PREVIEW_EVIDENCE_2026-12-06.json). This delivery does not claim a new external Stripe-to-Wise settlement rehearsal, production deployment, historical journal reconciliation, or authoritative journal cutover.

## Reconciliation replay follow-up

The final loading review found unnecessary cache invalidation and a payment-date defect:

- System-fee replay assigned the current time to an already-collected charge. Reconciliation now preserves its recorded payment date; a missing date uses the saved collection timestamp. This patch does not retrospectively rewrite existing payment dates.
- Membership receipt replay rewrote unchanged reversal amounts. It now saves only a genuinely changed reversal projection.
- Refund polling still updates its last-checked timestamp for fresh payment details. Only timestamp-only updates bypass the report invalidator; changed status, processor evidence, receipt identity, amounts and all insert/delete operations still invalidate after commit. Four isolated tests passed **26 assertions**, including rollback, commit and repeated replay.
- The preview warmer now uses HTTP-style string query values, matching the actual UI response-cache key.
- Final cancellation, membership and report-cache regression passed **146 tests / 2,079 assertions**, including the two new replay cases. These overlap previous financial runs and are not an additional unique-case total.

These changes reduce avoidable rebuilds; they do not remove the full-history rebuild on a legitimate financial change.

The follow-up commit `741e18e6cb98ba3fdc5c8985f53532633b32f5b0` deployed successfully as backend deployment `01bfe960-bc29-4cb9-90aa-256bacdb3575`. All seven startup verifiers passed again with the same counts and rolled-back fixtures. Authenticated coverage, cost-component, wallet-scope and approval checks passed again; recorded coverage remains -AUD34.79.

Final first/repeat API samples (ms): Transactions **11839 / 461**, directory **589 / 620**, selected wallet **838 / 892**, statement **691 / 740**, bookings **2157 / 2066**, calendar **772 / 742**. The uncached report remains the principal performance limitation. The final deployment and samples are preserved under `final_release` in the evidence JSON; earlier samples are retained for comparison.
