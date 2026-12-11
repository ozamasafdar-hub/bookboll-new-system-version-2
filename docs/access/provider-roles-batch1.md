# Provider roles and permissions — Batch 1

Date: 11 December 2026 (Asia/Qatar).

## Role policy

| Role | Default access | Optional permissions | Hard limits |
| --- | --- | --- | --- |
| Owner | Own-business operations, catalog, team, website, financial records and exports | May revoke ordinary capabilities | Ownership and bank settings remain owner-only; last-owner protection applies |
| Manager | Operations, catalog, promotions, website, lower-role team management and Bookboll credit refunds | Exports, analytics/events and wallet visibility within its ceiling | Cannot create another Manager/Owner or delegate powers or scope it does not hold |
| Supervisor | Bookings, membership operations, customers, collections, catalog and promotions | Credit refunds, exports and financial visibility | No ownership, bank settings or team administration |
| Staff | Bookings, memberships/attendance, customers and payment collection | Credit refunds, exports and financial visibility | No ownership, bank settings or team administration |
| Viewer | Read-only bookings, memberships, customers and payment records | Additional permitted read-only areas | No writes, collection, refunds or exports, even through stored custom grants |

Provider accounts cannot access platform treasury, customer-wallet administration, Stripe refunds, geography administration or other platform-only powers. Credit refunds retain the existing fee and debt accounting rules. Changes to financial policy are outside this batch.

## Scope and custom permissions

- Empty assignments mean the whole account's own business, never the entire platform.
- Venue, booking-listing and membership-program restrictions are validated, persisted and applied to reads and writes.
- Managers cannot clear restrictions or edit a team account with broader effective scope or permissions. They cannot promote themselves or grant their own role.
- An explicit revoke wins over a grant. Dependencies are enforced, so revoking payment visibility also disables collection, payment exports and credit refunds.
- The API and dashboard use matching role bases and hard permission ceilings. Legacy role names remain supported without silently promoting existing users.
- Business wallets contain business-wide balances. Accounts restricted to venues, listings or programs cannot view these totals, even with a wallet-visibility grant. A whole-business account with that grant can view the wallet; bank changes remain owner-only.
- Access edits invalidate existing sessions. Disabling an account or revoking business membership stops access.

## Implementation boundaries

Legacy dashboard routes now receive provider capability and record-scope checks before controller actions. Direct payment IDs, booking IDs in request bodies, export flags and document download routes are covered. Membership operation routes use membership permissions; membership catalog changes still require catalog management.

The existing team form now preserves listing/program assignments, offers only delegable roles, and uses the corrected permission definitions. The visual redesign and workflow improvements are deferred to Batch 2.

## Local verification

- Access regression suite: 107 passing tests, 724 assertions (provider and platform foundations, account administration, multiple owners, business setup, booking cancellation and support sessions).
- Customer cancellation regressions: 2 passing tests, 11 assertions.
- Provider credit-refund execution matrix: 6 passing tests, 30 assertions. Manager and explicitly granted Supervisor/Staff refunds succeed as Bookboll credit; ungranted operations roles and Viewer are denied. Original-payment requests are rejected and the processor receives no refund call.
- Backend/frontend role bases and ceilings compared for every provider role: matched.
- Admin production build: passed; existing bundle-size advisory remains.

The broader historical refund suite contains 23 pre-existing failures, reproduced using the pre-batch refund/report/access implementations. Most expect the superseded direct-Stripe refund flow or older fee accounting. They are not represented as passing. Two new customer-cancellation regressions found during this batch were corrected and re-tested.

Live preview account results are recorded separately in the preview verification report.
