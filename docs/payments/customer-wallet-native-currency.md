# Customer credit in its original currency

Approved 7 December 2026: customer refunds and event earnings keep their original currency and face value. Bookboll bears credit-redemption FX gains and losses. Provider wallets, Bookboll treasury and the pooled settlement ledger remain AUD. This supersedes the AUD customer-facing policy in `customer-wallet-aud.md`.

## Ownership and funding

- Each lot records native currency/amount separately from its original AUD backing. The existing `amount_minor` and `currency=AUD` columns remain backing evidence; `native_currency` and `native_amount_minor` are the customer entitlement.
- Refunds credit the eligible original receipt amount; event hosts earn the saved 80% native share. Credit is nonwithdrawable. Event earnings still require both event completion and exact Stripe-to-Wise clearing evidence. Deposit/arrival cash creates no host credit.
- Each currency is a separate balance. Credit can pay only bookings in that currency. Loyalty remains a separate discount capped at the eligible Bookboll fee.
- Credit is tender after discounts, not a new discount or a new Stripe receipt. One saved booking fee is allocated between credit and card portions. The card portion alone goes to Stripe and pays its applicable processing fee.
- A 15-minute internal AUD quote uses a confirmed original Stripe settlement reference from the last 72 hours, excluding future-dated payments. It is explicitly a reference, not a new FX trade. No fresh verified reference means online payment remains available, but credit cannot be used.
- Original backing is allocated proportionally from each lot's remaining native balance; the final use takes the remaining backing exactly. Each use saves native debit, backing AUD, redemption AUD and fee AUD.

## FX and payout protection

For a credit use with backing B, quoted redemption T and platform allocation F:

- Provider-owned venue: provider receives T-F; Bookboll receives F and separately records B-T as its credit FX adjustment.
- Bookboll-owned venue: Bookboll receives T and separately records B-T. No provider allocation is created.
- Cash conservation: provider allocation + Bookboll net allocation = B. Redemption creates no additional cash.
- Positive T-B is reserved from Bookboll's cleared, unreserved funds under the shared payout lock before checkout is accepted. Reservations reduce withdrawal capacity and release on abandonment; confirmation replaces the reservation with the permanent FX debit.
- Existing customer/provider balances cannot fund a Bookboll FX shortfall. Quotes do not guarantee funds; checkout checks again atomically. Tiny allocations that cannot produce a settlement cent fail explicitly without consuming credit.
- Credit-backed provider earnings use already-cleared funds. They follow month-end request generation and superadmin approval; no fabricated Stripe charge or second Wednesday wait is introduced.

## Refunds and audit

- Cancellation reverses the exact saved recipient AUD allocations and FX adjustment once, and restores the exact native credit debited. A later exchange rate does not change that refund.
- Returned credit remains pending if the original recipients' payout reservations or already-paid funds prevent recovery. Debt is not backing. Card-funded amounts follow the existing refund policy and original fee payer; no new credit-product FX rule is applied to unrelated bank refunds/disputes.
- Original gateway fees are not erased by a credit refund. No new Stripe refund fee is invented for an internal credit transfer.
- The shadow journal debits the original AUD customer liability, adjusts Bookboll ownership for FX, and credits the new recipient. Returns reverse those exact amounts. Historical shadow imports retain their original evidence shape.
- Admin oversight shows native customer balances alongside clearly labelled historical AUD backing, rather than adding currencies together. Payment and refund forms show the native amount; Bookboll's statement exposes the FX adjustment separately.

## Migration

The migration retains all original AUD amounts, fee allocations, payment links, use states and journal postings. Original native evidence supplies each lot's face value. Active historical uses receive a deterministic cumulative allocation at the original lot ratio; returned historical uses receive their original-lot equivalent. This does not apply a current exchange rate to historical spend. Existing unused quotes expire; existing reservations retain their saved AUD settlement.

Before preview deployment, nine lots had complete original QAR evidence. Their gross recorded AUD lot total was 65,500 minor units and their active use total was zero (gross totals include revoked historical lots and are not a spendable-balance claim). Post-deployment reconciliation must preserve both totals and every historical use amount/state. Missing native evidence retains an explicit AUD balance rather than inventing a conversion. Rollback requires a reconciled migration, not deleting the native-currency columns.

## Acceptance criteria

1. A QAR 100 eligible credit refund gives QAR 100, preserving original AUD backing and customer consent.
2. Event earnings retain their exact native 80%; release timing and deposit exclusions are unchanged.
3. Same-currency full and mixed payments conserve booking price and fee; other-currency spending is rejected.
4. FX losses debit/reserve only Bookboll; gains credit only Bookboll. Insufficient funds roll back the entire reservation.
5. Customer refunds restore exact native debits and exact AUD allocations, including after FX changes; duplicate requests are idempotent.
6. Provider month-end reservations block unfunded refund release until recovery/cancellation, without a second Stripe settlement wait.
7. Bookboll-owned bookings create no provider share. Credit use and refund introduce no Stripe cash posting.
8. Native and AUD totals reconcile across customer statements, provider/Bookboll wallets and shadow journal; migration preserves historical AUD amounts.
9. Zero- and three-decimal currencies preserve minor units; interface formatting follows currency precision.
10. Railway preview verification distinguishes rollback fixtures from actual Stripe/Wise external settlement. No production money movement is authorized by this change.

## Verification completed — 7 December 2026

Implementation commit `176b5e2522eed07ee8219e98ade660fb5d6ea43c` is deployed successfully to Railway preview:

- Backend/admin deployment: `e60acd2d-d71a-4510-8858-a6142c5479b0`.
- Marketplace deployment: `e04202cf-6b18-4439-aee3-f9e85964cb57`.
- The separate business marketing service had no changed build inputs and was skipped.

Local targeted suite: **82 tests passed, 590 assertions**. Coverage includes native credit migration and rounding, event release, membership/event credit refunds, mixed payments, original fee allocation, Bookboll-owned venues, provider payout reservations, FX gains/losses and their reversal, unfunded FX rejection, returned-subsidy holds, duplicate protection, loyalty caps and the shadow journal. Admin and marketplace frontend builds passed.

Deployed checks:

- `preview:verify-customer-wallets`: **25 checks passed**, covering spending, mixed payments, refunds, payout reservations/recovery, source clearing and currency restrictions.
- `preview:verify-bookboll-wallet`: **44 assertions passed**.
- `preview:verify-wallet-accounting`: **38 assertions passed**, including the deliberately simulated processor-timeout path.
- All three commands used rollback-only fixtures with external calls blocked. No Stripe charge, Wise transfer or persistent test financial row was created by these checks. This run does not establish external bank-transfer completion.

Post-migration reconciliation matched the pre-deployment snapshot: **9 lots; 65,500 AUD minor units gross recorded backing; zero active historical use backing**. Every historical use retained its original AUD amount and returned state. Each lot now has its original QAR amount. Revoked lots remain revoked; the gross lot total is not spendable cash.

An additional rollback-only quote check used an existing migrated customer and the saved Stripe sandbox settlement evidence from payment `25749`: QAR 800 available credit with AUD 333.81 recorded backing; a QAR 100 booking quoted exactly QAR 100 credit and AUD 41.63 allocation. An AUD booking could not use that QAR balance. The temporary quote was rolled back.

Browser verification confirmed the Customer Wallets overview and drawer show QAR balances/activity separately from AUD backing. At a 390px viewport the drawer stayed within the document width without horizontal overflow; the viewport was restored afterward. Reloaded marketplace terms show original-currency refunds, same-currency spending and native 80% event earnings. Customer checkout behavior was verified through the automated and deployed service tests, not a new interactive card purchase in this run.
