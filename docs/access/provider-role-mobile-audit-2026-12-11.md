# Provider role and mobile access audit — 11 December 2026

> Follow-up: the seven native-credit failures and blocked export deployment described below are superseded by the [accounting/export preview recheck](accounting-export-preview-recheck-2026-12-11.md). This document preserves the original audit results and limitations.

## Scope

Preview only: bookboll-admin-preview.up.railway.app. Actual password logins were used for Owner (provider_admin), Manager (facility_admin), Supervisor (provider_supervisor), Staff and Viewer. Existing QA owner 40073 belongs to business 25; temporary role accounts 44060–44063 were created for this audit. No production accounts, real card refunds or external messages were used.

## Corrections

- Creating a venue writes a legacy user_venue association. This was incorrectly treating the business owner as location-restricted and blocking wallet and team access. Owner associations no longer narrow whole-business authority; platform and staff scope rules remain enforced.
- Cancelling a credit-paid booking now requires refund_credit for provider actors as well as platform actors. Staff and supervisors cannot bypass the refund permission through the cancellation endpoint.
- Authorised provider staff cancellations retain the platform fee consistently with owner cancellations.
- Legacy booking and payment XLSX exports now share the dashboard's listing, membership and financial-owner restrictions. The same-venue/different-listing leak is closed.
- Customer XLSX booking counts and monetary totals use authorised records. Refunded/cancelled payments no longer appear as outstanding debt.

Code commits: b8f99202, 21e95b42, deceb92e.

## Role and API checks

175/175 passed against the deployed permission fixes. Coverage includes defaults; explicit refund/export/wallet grants; payment-view revocation and its dependent permissions; session revocation after access changes; owner delegation; viewer hard ceilings; bank-setting restrictions; direct booking, membership and payment routes; platform wallet denial; and actual XLSX export contents.

| Role | Credit refund default | Export default | Custom access |
| --- | --- | --- | --- |
| Owner | Allowed | Allowed | Whole own business; no platform Stripe access |
| Manager | Allowed | Denied | Explicit exports/wallet grants; no bank management |
| Supervisor | Denied | Denied | Credit refunds/exports may be granted |
| Staff | Denied | Denied | Credit refunds/exports may be granted |
| Viewer | Denied | Denied | Read-only ceiling; refund/export grants rejected |

Every provider role was denied the platform customer-wallet/Stripe-refund routes. No Stripe refund was actually submitted. An invalid refund body was used where appropriate to verify write authorisation without altering existing payments.

## Independent scope checks

72/72 passed. Manager, Supervisor, Staff and Viewer were tested with venue-only, listing-only and membership-program-only assignments. The test distinguished another listing at the same venue, another venue in the same business, another membership program and a foreign business. Combined assignments were tested in the main API matrix. Membership pins restrict memberships; listing pins restrict bookings; neither grants access outside the business.

## Actual credit refund round trips

Nine checks passed. Credit-only QAR 10 bookings were created in the preview and cancelled using actual role accounts. Default Staff, Supervisor and Viewer were rejected with unchanged customer credit. Owner, Manager, explicitly granted Staff and explicitly granted Supervisor each returned exactly QAR 10. Repeating cancellation issued no additional credit. A granted Staff account could not refund an excluded listing; platform cleanup returned that test credit.

The audit retained cancelled test records as accounting evidence. Booking credit test IDs: 21652 and 21660–21664. No real Stripe charge or payout was initiated. Membership refund checks covered permission and program scope, not a new membership refund execution.

## Mobile checks

100/100 final assertions passed at 360 × 800, plus an initial 390 × 844 dark-theme pass. Each role opened booking and membership direct links with its own session. Allowed records rendered; excluded records returned 403/404 and no record drawer. Collection controls fit the viewport; Viewer had no editing/collection actions. Membership refund authorisation, export permission and platform-wallet denial were checked using the same mobile sessions. No JavaScript exceptions or horizontal overflow were detected.

Screenshots were visually inspected for the Staff collection dialog and Viewer membership drawer, including the readable fee tag and absence of editing controls.

## Local regression checks and limitations

- Provider access, booking cancellation and platform access: 36 tests / 275 assertions passed.
- Extended export regression: 8 tests / 110 assertions passed, followed by the focused refunded-total assertion (1 test / 6 assertions).
- The broader NativeCustomerCreditTest suite has 7 failing tests and 2 passing tests. The same seven failures and values reproduce using the pre-change implementations of all four originally modified runtime files. These are existing accounting-test failures, not a green accounting release gate. They remain outside this role-access correction. The separate CustomerBookingCreditTest cases passed in the combined run (12 cases); actual preview credit-refund round trips above also passed.

## Final export verification and deployment

Actual booking and payment XLSX files were downloaded with the scoped Staff account. Their rows included the assigned listing and excluded other listings/venues. Customer counts and paid totals reconciled to those scoped files.

The live customer export still counted refunded payments in amount due (QAR 180 instead of QAR 0 in the audit fixture). Commit deceb92e corrects this and passes the focused local regression. Deployment retries encountered Docker Hub authentication/registry 500 and 504 errors before application build steps; the last confirmed live release is 21e95b42 (d202656a-4ebc-4bfb-8a93-755cc546f70d), which contains all role and scope fixes. Four attempts to deploy deceb92e failed before the application build, most recently deployment 52b7390a-6442-4ab1-95b2-77f3803d1259 (Node image authentication returned HTTP 504). This final export-total fix is committed and pushed but is NOT live. It needs a successful preview redeploy and the final export reconciliation script rerun after the registry recovers.


## Cleanup

23/23 cleanup checks passed. Temporary accounts 44060–44063 are inactive and their logins were rejected; their sessions were revoked. Bookings 21649–21651 and memberships 1966–1967 were cancelled. All six credit-refund test bookings were confirmed cancelled. Listings 388–390 are inactive and hidden, and venue 2308 is inactive. The existing QA owner account and business permissions were preserved.

Machine-readable results are in [the evidence directory](evidence/provider-role-mobile-2026-12-11/). The role/API matrix has 175 passing checks, the independent scope matrix 72, and the final mobile pass 100: 347 permission/scope/mobile checks, plus the nine live credit-refund checks.
