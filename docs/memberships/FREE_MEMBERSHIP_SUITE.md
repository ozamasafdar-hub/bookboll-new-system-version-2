# Free membership listings and provider management

## Current dashboard workflow

Membership listings own prices, offers, policies, visibility and class schedules. The member register links to the listing editor. The class calendar handles dated sessions and their attendance rosters.

Customers enrol through Bookboll marketplace or the provider website. Automatic subscriptions and card trials require customer authorisation at checkout. Staff can use **Add offline member** for direct enrolments. They select a listing and, when offered, an instalment or upfront price. The register snapshots the terms and checks for price changes before saving.

Staff can leave a balance outstanding, record a direct payment, or share a QR code and payment link for a specific period. The default offline system fee is 4% of the amount recorded. An online payment carries the configured platform fee (10% by default) plus gateway charges. The dashboard shows applicable listing rates. Stripe handles collections for saved-card subscriptions.

## Historical release notes from 28 November 2026

The following sections document the original register and its acceptance checks at that date.

## Product rules

- Membership contact listings are free on the marketplace and the business website for Free and Premium businesses. Bookboll earns no membership listing or member-management revenue. Public listing approval, visibility switches, contact details, geographic filtering and business scope still apply.
- Customers contact the provider and enrol/pay offline. The dashboard records the provider's members, plans, fee periods, collections, class attendance and cancellations. It does not charge members, create booking payments, credit wallets or contribute to Bookboll payment analytics.
- Providers choose one-time, weekly, monthly or yearly fees. Recurring fees become due automatically until the member's end date, pause or cancellation, as confirmed by the owner. Each enrolment freezes its plan name, frequency, amount, currency and start date. Later plan edits affect new enrolments only.
- Each due period has a separate ledger row and offline receipts. Receipts support cash, bank transfer, card terminal and other offline methods, with dates, references and notes. Duplicate request IDs cannot create duplicate collections; overpayment and foreign-period IDs are rejected. Voiding a record restores that period's balance without refunding money.
- Monthly anniversaries preserve the original day (31 January → 28 February → 31 March). Yearly leap-day anniversaries use the last valid February day. No automatic proration or refund is applied. Pausing/cancelling preserves existing amounts owed and stops new fees. Resuming after a missed renewal starts a new period on the reactivation date; it does not charge for the paused gap. End dates do not extend automatically.
- Legacy manual members remain one-time agreements for the exact saved amount. Existing receipts are linked to that one period idempotently. They are not silently converted into recurring memberships. Create a new enrolment when changing already-recorded billing terms.
- Classes repeat on selected weekdays, in venue local time, for a membership listing and optionally one plan. The roster contains members enrolled for that date and plan. Staff can mark present, absent, excused or cancelled attendance; cancel/restore an individual class; or end a recurring schedule. Future attendance cannot be marked present/absent, but a member's cancellation can be recorded ahead of time. Current membership status is labelled explicitly on historical rosters.
- Class schedules do not reserve a facility or alter venue bookings. Public schedule descriptions remain information only. Member operations and contact information stay private to authorised staff.

## Interface

Use the existing Bookboll navy theme: page #0D1522, surface #172334, border #2C405B, blue action #2563EB, teal attendance accent #27B8A7 and amber due indicator #FBBF24. Retain the app typeface, 28px page headings, 18–22px section titles and 13–14px operational text. Typography and alignment follow the existing dashboard rather than introducing a marketing theme.

Members & fees → Plans & schedules → Class calendar is the operational navigation. Periods and receipts are table rows, with a direct Record payment action. The calendar uses a dated agenda and roster rather than squeezing unrelated classes into venue booking columns. Dialogs use labelled two-column fields with full-width notes and collapse to one column on mobile. Colour supplements explicit status text.

Sidebar: Calendars contains Venue bookings and Membership classes. Listings uses Venue booking listings and Memberships. Pricing shows membership listings and management included on both plans; there is no listing subscription upsell or country/city listing-fee editor.

## Deployment and required checks

Apply MySQL migration `2026_11_28_000002_add_membership_management_suite` through normal deployment. It adds provider plans, fee periods, class schedules, occurrence cancellations and receipt/attendance links. Do not run destructive test migrations against Railway or production.

Fee periods are materialized idempotently under the member row lock when records are read/collected or balances filtered. Dates are authoritative on the server, so no browser timer or billing scheduler is needed to show newly due periods. The due/overdue filters materialize the complete authorised matching set before pagination.

New paid listing checkout and renewal resume requests return 410. Signed historical listing invoice/refund handlers remain for audit compatibility. The release gate requires `membership_management` evidence instead of paid-listing billing evidence, verifies the new tables, and blocks production while any non-terminal old Stripe listing subscriptions remain. Verify their actual cancellation in Stripe before live use; changing database status is insufficient. Railway keeps its existing Stripe-booking sandbox and outbound-message restrictions.

Required CI: `ProviderMembershipSuiteTest`, `ProviderMemberTest`, `MembershipListingTest`, `GeographySettingsTest`, `PaymentReleaseGateTest`; frontend `memberSuite.test.js`, `marketSettings.test.js`, `businessPhone.test.js` and production builds. Cover month ends, leap years, plan snapshots, next-month balances, pause/cancel/resume, legacy receipts, idempotency, overpayment, scoped/viewer access, roster eligibility, class cancellation and free publication on both surfaces. All integration tests use disposable MySQL `bookboll_test`.

Do not claim this suite provides automatic member charging, automatic messaging, refunds, payroll, biometric check-in or reserved court capacity. Those are separate features.

## Verified on Railway — 28 November 2026

- Deployed code `dbfc536` successfully to the admin/API, marketplace and business services. GitHub Payment release checks completed successfully.
- Local MySQL: 83 tests, 482 assertions across the five required backend suites; 27 focused frontend checks; admin, business and marketplace production builds passed.
- Railway private fixtures in the existing QA Lifecycle businesses: provider-created program 2 and superadmin-created program 3. Both accrued two monthly periods at QAR 100. The first was recorded as received, leaving QAR 100 due for the next period. Duplicate receipt retries did not add money; a subsequent plan price change to QAR 150 did not alter existing members' QAR 100 terms.
- Class rosters, present/absent/excused/cancelled attendance, class cancellation/restoration, due filtering and cross-business 404 responses passed. A provider viewer received 403 when attempting attendance changes. Retired checkout remains blocked by the Railway workspace gate (409); production's retired endpoint is covered by the 410 regression test.
- Browser checks: created a private QA member using the country-code selector and monthly plan, recorded QAR 150 received offline, verified the period showed paid and zero remaining with the next renewal date, created a class schedule and marked attendance in its roster.
- QA membership listings remain drafts and are hidden from both public surfaces. No membership Stripe charges or outbound messages were sent. Membership collections are provider records, excluded from Bookboll booking revenue.
