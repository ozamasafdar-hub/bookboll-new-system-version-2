# Accounting and export preview recheck — 11 December 2026

> Follow-up: the 23 older refund-test failures recorded here are resolved in the [12 December refund-policy recheck](refund-policy-preview-recheck-2026-12-12.md). This report preserves the earlier run's findings.

## Accounting corrections

The seven reported failures were in `NativeCustomerCreditTest`. All nine cases now reflect the accepted policy: provider credit earnings process for seven days, cleared unused customer-credit backing is available to Bookboll, and Bookboll guarantees customer credit refunds after provider payout.

The investigation also found a real defect. A pending provider payout reservation reduced `available_minor` and was being mistaken for an already-paid provider shortfall. Refunding the booking created a company advance and debt even though no provider money had left. Refund shortfalls now use changes in `owed_minor`, which excludes payout reservations. The stale payout cannot be approved; cancelling its reservation releases the cash without inventing an advance.

The new assertion fails against the prior runtime: it finds one debt instead of zero. With the correction, it passes. Tests also cover completed payouts, immediate customer credit, debt offset against future earnings, exact FX reversal, legacy insufficient-FX rollback, repeated refund idempotency and Bookboll-owned revenue without duplicate cash.

The deployed rollback-only customer-wallet verification command now checks both reserved and completed provider payouts, company backing restoration, advance idempotency and debt recovery. Synthetic settlement evidence is explicitly labelled and all its rows roll back.

## Deployment

The export retry `6a1460d0-6977-4bd3-849e-436c792a781f` failed while fetching the Composer image: Docker Hub authentication returned HTTP 500 before application build. Preview now uses Docker's official ECR image mirror for the same Node, PHP and Composer tags. The mirror manifests were checked before changing the Dockerfile.

Commit `99e38149` successfully deployed as `603a00e1-fe03-4206-9b6a-f882242702d6`, including the previously pending export-total correction `deceb92e`. The newly added deployed customer-wallet assertions passed.

Preview monitoring then exposed incomplete historical processing-cost snapshots during Stripe reversal reconciliation. Commit `c50780ff` refreshes missing per-receipt settlement allocations from the verified expanded original charge. If the original basis is still missing, it stops with a controlled evidence error instead of reading an undefined field or manufacturing a zero amount. Both successful repair/replay and missing-evidence refusal have regression coverage.

Final preview deployment `174eb82f-6d08-407d-9cc8-2187ba80249c` of `c50780ff` succeeded at **23:41 Qatar time on 11 December 2026**. Its deployed accounting checks passed, including both new reserved-payout assertions. The first scope rerun encountered temporary HTTP 502 responses during this replacement deployment; it was discarded and rerun after the deployment reported success. The complete rerun passed **72/72**.

## Local verification

- Core credit, payout, accounting credit refunds and platform/provider access: **65 tests, 530 assertions passed**.
- Stripe processing fees, including incomplete-settlement repair: **35 tests, 231 assertions passed**.
- The reserved-payout regression fails with the previous service implementation and passes with the fix.

The broader `PaymentDetailsAndRefundTest` file has **44 passing and 23 failing cases**. All 23 failure names reproduce unchanged with the pre-fix runtime. These older cases include direct bank refunds from payment pages, pre-credit-only customer cancellation flows, consent requirements and provider refunds that reverse platform fees. They are not a green whole-suite result, and were not silently skipped or made green by weakening assertions. Current credit-only-policy cases in that file pass. This follow-up resolves the seven specifically reported native-credit failures; the separate older refund-test cleanup remains outstanding.

## Preview verification

Actual-account role/API matrix: **175/175 passed** on the deployed accounting/export correction. Independent venue/listing/membership scope checks: **72/72 passed** on the final deployment. Mobile checks: **100/100 passed** at 360 × 800 using separate Owner, Manager, Supervisor, Staff and Viewer sessions. Allowed direct links rendered; excluded records were denied; Viewer had no collection/edit controls; scoped refund/export permissions held. No horizontal overflow or JavaScript errors were found. The collection dialog and Viewer membership screenshots were also visually inspected.

Credit-refund round trips: **9/9 passed**. Actual Owner, Manager and explicitly granted Staff/Supervisor accounts returned exactly QAR 10 once per test booking. Repeated cancellation did not duplicate credit. Default Staff, Supervisor and Viewer requests were rejected without changing the customer balance, and a custom refund grant did not override an excluded listing. New refunded test bookings: **21696–21700**. These exercised booking credit refunds; membership refund checks verified authorization and program scope, not a newly executed membership refund.

Final XLSX verification: **3/3 passed**. Actual booking and payment exports contained only the assigned listing. The customer export's booking count, paid amount and amount due reconciled to those scoped records. Refunded credit payments no longer contribute to outstanding debt. This confirms the previously blocked export-total correction is live.

Machine-readable results, selected mobile screenshots, local test logs and deployed startup evidence are saved in the [evidence directory](evidence/accounting-export-recheck-2026-12-11/).

## Cleanup and limits

**28/28 cleanup checks passed.** Audit bookings 21672–21674 and memberships 2006–2007 were cancelled; all eleven current/historical credit-refund fixtures were confirmed cancelled. Listings 388–390 are hidden and inactive, venue 2308 is inactive, and temporary accounts 44060–44063 are inactive with login denied. The existing owner account was preserved. Final deployed runtime logs had no matching ERROR, undefined-array or exception entries during the completed live audit window.

No production deployment, real payment, real bank transfer or customer message was made. Seven-day and month-end transitions use a controlled clock in disposable local/deployed verification fixtures; they do not certify a real seven-day wait or actual bank delivery.
