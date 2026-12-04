## Payment and payout handoff — 4 December 2026

Use the [developer release checks](docs/payments/ENFORCED_RELEASE_CHECKS.md) and [production rollout](docs/payments/PRODUCTION_ROLLOUT.md) for the current go-live procedure. Payments reports collected booking and membership sales once per checkout currency, including offline receipts. Provider wallet settlement and payout accounting use AUD. Verify the Stripe settlement evidence, month-end hold cutoff and Wise transfer replay before approving the release.

## Free membership listings and management suite — 28 November 2026

Membership listings are now free on the marketplace and business websites, on Free and Premium. Remove the old paid-listing/Premium-membership assumptions when copying this environment. [Current membership contract and checks](docs/memberships/FREE_MEMBERSHIP_SUITE.md) supersede earlier membership notes. Apply MySQL migration `2026_11_28_000002_add_membership_management_suite`.

Providers manage plans, recurring fee periods, offline collections, cancellations and class attendance. Recurring fees become due automatically until pause, cancellation or end date; existing fees remain due. Plan edits never reprice existing members. The current payment register includes online and offline membership receipts. The separate class calendar and period-based receipts have tenant/viewer checks in required CI. The release gate now requires free-membership evidence and checks that old paid listing renewals have ended.

## Completed Railway Stripe and Meta tests — 28 November 2026

The requested Railway bookings now have verified Stripe sandbox settlement **and** processed checkout/Purchase events in test pixel **1174577295029069**: booking **20831** paid a **9 QAR deposit** on a 45-QAR booking, leaving 36 QAR pending; bookings **20829 + 20830** paid **180 QAR** in one two-slot checkout. Meta received 9 QAR and 180 QAR respectively for both InitiateCheckout and Purchase. Receipt refreshes did not duplicate Purchase. See [exact payment/event IDs and limits](docs/BOOKING_CONVERSIONS.md#completed-railway-browser-payments--28-november-2026). These are Railway results, separate from the earlier local tests below.

Revision `bd10e75` is deployed successfully to marketplace and admin/API, with required CI passing. Keep the new persistent browser reservation identity, apply MySQL migration `2026_11_28_000001_preserve_slot_lock_expiry_on_refresh`, and preserve canonical backend `APP_URL` for Stripe return URLs behind the storefront proxy. Their regression tests are required in CI. Live pixel settings remain unchanged; authorized Stripe sandbox keys stay in Railway variables, with preview protections and outbound-message restrictions enabled.

## Test pixel isolation and catalog support — 28 November 2026

**Subsequent instruction:** Stripe sandbox keys may remain in Railway's backend variables. `WORKSPACE_STRIPE_SANDBOX=true` permits customer booking test checkouts only when both preview flags, the Railway host, `bookboll_preview` database and test-key pair match. Live-key requests remain blocked before Stripe transport, and outbound messages remain disabled. Keep the [sandbox setup and required checks](docs/BOOKING_CONVERSIONS.md#retained-railway-stripe-sandbox--subsequent-user-authorization-28-november-2026) when deploying; do not disable preview or production release protections to enable testing.

The new dedicated-pixel run completed a real Stripe sandbox deposit: **15 QAR** was received as both InitiateCheckout and Purchase in dataset **1174577295029069**, with **85 QAR** still due on the confirmed booking. A separate two-slot **250 QAR** Stripe test payment succeeded, but its Meta events were not observed and remain unverified. Temporary local test credentials were deleted and both QA servers stopped. The [dated evidence](docs/BOOKING_CONVERSIONS.md#actual-stripe-payments-against-the-dedicated-pixel--28-november-2026) distinguishes these results from earlier live-pixel checks. Local IP/provider-host detection and preview tag suppression now have regression coverage.

Live pixel **1556219351378271** was restored: both automatic-event settings and all 17 event controls are **On**, with existing saved rules, advanced matching and CAPI unchanged. Do not alter that live dataset during QA. The user provided separate test pixel **1174577295029069**. Railway preview builds use only that test ID and suppress copied live Meta/GA4/GTM/custom tracking. Production needs production build configuration and each storefront's own saved IDs.

Explicit storefront events, server-confirmed Schedule, target-specific PageView and per-provider catalog feeds are covered by required browser/MySQL checks. My Website → Tracking explains supported events, catalog setup and missing listing fields. Follow the updated [conversion and catalog contract](docs/BOOKING_CONVERSIONS.md); no database migration is required. A pixel connection alone does not create or approve a Meta catalog. The live pixel's legacy duplicate checkout rule remains deliberately untouched.

## Verified booking conversions — 28 November 2026

Marketplace and provider websites now send Meta `InitiateCheckout` / `Purchase` and GA4 `begin_checkout` / `purchase`. Values are the amount charged online, not booking GMV or Bookboll's fee: a QAR 100 booking with a QAR 15 deposit reports QAR 15. One multi-slot checkout is one conversion. Purchase is based on the authenticated Stripe-session return endpoint after settlement; it never trusts thank-you URL amounts or the currently selected country's currency. Provider returns preserve their business website and target that provider's tags only.

No migration is required. New Stripe sessions include versioned conversion metadata; old payment URLs do not create retrospective purchases. Keep the [conversion contract and verification steps](docs/BOOKING_CONVERSIONS.md) and the mandatory browser/MySQL tests when copying this environment. Actual Stripe sandbox payments and Meta reception were tested on 28 November: Purchases of 15, 125 and 250 QAR were observed, including one 250-QAR Purchase for two slots and no duplicate on refresh. See the contract for exact evidence and limits. A legacy Meta button rule still duplicates InitiateCheckout and incorrectly reads full booking price for deposits; turning off automatic configuration does not remove saved Event Setup Tool rules. That external cleanup remains outstanding. Google delivery has not been verified in its own reporting UI; simulated tests never contact advertising endpoints.

Integration with the shared payment-sync update also removes Stripe's unconditional `deposit_paid` overwrite: if the paid deposit covers the whole booking, the central receipt sync keeps it `fully_paid`. The existing multi-booking settlement regression enforces this case.

The same required suites now cover sequential bookings across ten different listing configurations on both channels and plans, with deposit/full payment. Out-of-order payment returns, repeat purchases, differing slot prices, per-person quantities, add-ons, promos, PKR rounding and below-minimum deposits must preserve the correct listing, actual charge and currency. Browser tests also enforce provider-pixel isolation when switching businesses. These are isolated MySQL and simulated-transport tests; no real charges or advertising purchases are generated. See the conversion contract for the complete coverage.

## Cookie consent removal and tracking checks — 26 November 2026

Cookie banners, preferences, footer controls and the cookie-choice tracking gate have been removed from the marketplace, provider sites, business landing app and admin app. Configured Google Analytics, Google Tag Manager and Meta Pixel load directly in the customer storefront; old `bb_cookie_consent_*` storage values are no longer read. No synthetic consent grant is sent. The first SPA navigation now records its page view instead of being skipped.

Keep tracking scoped to the platform or the current provider's own site, preserve ID validation and preview suppression, and never mount customer tracking in the admin shell. Messaging opt-ins are separate. No database migration is needed. Release CI runs `web/tests/tracking.test.js` against all three tracking modules plus category-popularity and app-card tests, using isolated script execution without external analytics requests.

## Required checkout/reporting checks and provider allocation fix — 26 November 2026

`BookingFeeReportingFlowTest` exercises all 64 combinations of channel, Free/Premium plan, geographic defaults/overrides/zero, deposit/full-online payment and provider/Bookboll ownership through the actual checkout API, settlement and reporting. It includes two-slot grouping, arrival collection, duplicate settlement, changed rates after checkout and superadmin/provider analytics parity. Stripe transport and outbound messaging are simulated; the database is MySQL.

Run `2026_11_26_000001_record_provider_online_allocations.php` with the normal migrations. Direct Stripe Connect previously skipped both wallet credits and the reporting split. New full-online provider receipts persist their platform/venue allocation without creating another receipt or wallet credit. The migration restores only mathematically proven saved net-fee snapshots, preserving existing splits and legacy children. Never recalculate history from current rates. Required `ProviderOnlineAllocationTest` covers idempotent repair, refund accounting, corrupt allocations and legacy compatibility. Both suites are enforced by release CI and the payment policy check. See [the current fee specification](docs/BOOKING_FEE_SETTINGS.md).

## Current booking-fee policy — 25 November 2026

**This supersedes all earlier Free/Premium website fee rules in this document.**
Marketplace defaults to **15%**. Every provider website defaults to **10%**, on Free, paid Premium, complimentary Premium and expired/trial plans. Premium unlocks product features only. Countries and cities may override either channel using `facility` and `site`; there is no Premium website fee setting.

Run `2026_11_25_000001_unify_website_booking_fees.php` and the required `UnifiedWebsiteFeeMigrationTest`, `BookingFeePresentationTest`, and financial regression suites. The migration preserves historical bookings/payments and audit-copies retired settings. Conflicting legacy local website rates block migration until reviewed; existing explicit `site` values take precedence. See [the current fee specification](docs/BOOKING_FEE_SETTINGS.md). CI requires this migration and test. Do not reapply old defaults manually after migration.

## Legacy owner support login and public country/city fees — 23 November 2026

Support login now recognises existing `provider_admin` owner memberships and genuine pre-membership owners using the same ownership evidence as business management; revoked/inactive/wrong-business or platform access remains blocked. No roles or login permissions are rewritten. The business site now links to `/booking-fees` for global/country/city booking rates, override indicators, search and city pagination. Only enabled locations and the three public booking fees are exposed. See [support checks](docs/BUSINESS_SUPPORT_SESSIONS.md) and [fee-directory checks](docs/BOOKING_FEE_SETTINGS.md); CI includes regression tests for both. No database migration or new fee changes are required.

## Pricing and upgrades use the saved booking fees — 23 November 2026

The business pricing/landing pages show current global fees, and the provider upgrade modal shows each accessible venue's Free/Premium website rates and marketplace rate, including the country/city source. [Required parity and isolation tests](docs/BOOKING_FEE_SETTINGS.md) now compare these displayed rates with actual deposit/full-online booking allocations on MySQL. Keep both new fee endpoints, the shared resolver and CI checks when copying this environment. No new migration is required; annual Premium billing and historical snapshots remain unchanged.

## Batch 4: global, country and city booking fees — 22 November 2026

[Fee settings contract, migration and required checks](docs/BOOKING_FEE_SETTINGS.md): global defaults are marketplace **15%**, Free website **15%**, Premium website **10%**, with independent country/city overrides. This replaces automatic half-marketplace website pricing. The approved Qatar/Pakistan marketplace country overrides reset to inheritance once. Listing-specific pricing and historical booking/payment snapshots are preserved. Run the new MySQL migration and all fee/checkout regression tests before release. The editor shows sources, reset-to-inherit controls and a fee/venue-share preview.

## Batch 3: superadmin business support — 22 November 2026

[Support session contract and mandatory checks](docs/BUSINESS_SUPPORT_SESSIONS.md): Team & Users now offers Log in as business for platform superadmins. Sessions last at most 30 minutes, retain the original superadmin login, enforce business scope on the server and audit the real actor. Routine edits are allowed; payments, cancellations, account/role/password and integration changes remain outside support. Run the new MySQL migration and CI tests; never bypass the global support middleware. Batch 4 is queued in [the batch plan](docs/BUSINESS_MANAGEMENT_BATCHES.md): Premium website 10%, marketplace 15%, Free website 15%, with global/country/city settings. No fee defaults change in Batch 3.

## Batch 2: multiple business owners — 21 November 2026

See [the multi-owner contract, MySQL migration and required tests](docs/MULTIPLE_BUSINESS_OWNERS.md). Superadmins and owners can add co-owners. Preserve the last active owner and the stable legacy business data key; do not restore the old one-owner index. Batch 2 is deployed.

## Business phone contacts — Batch 1, 21 November 2026

[Business phone contract and required checks](docs/BUSINESS_PHONE_CONTACTS.md): signup and superadmin business creation require a business number. Use `businesses.phone`, never an owner's personal phone. Superadmin business cards offer Call, WhatsApp, Copy and Add/Edit phone; owners edit their business contact from Settings. Existing missing numbers are flagged, not fabricated. MySQL is unchanged; new validation, isolation and frontend checks are mandatory in CI. Multiple owners and support login are implemented in Batches 2 and 3.

## Business lifecycle audit — 21 November 2026

[Audit fixes and required checks](docs/BUSINESS_LIFECYCLE_QA.md) cover business signup, manager/team access, provider directory isolation, venue assignment, account transfer and preserved customer history on team removal. Run `BusinessLifecycleTest.php` and the existing assignment/setup/account/venue-transfer suites on MySQL. No new database migration is required for these fixes. [Follow-up batches](docs/BUSINESS_MANAGEMENT_BATCHES.md) keep business phone collection, multiple owners and superadmin support login separate from this audit.

## Superadmin account and plan management — 16 November 2026

[Required deployment and account-management checks](docs/ACCOUNT_MANAGEMENT.md). My Team now includes Account security, complimentary Premium/Free management, website links and copies, account filters and country/venue access controls. Superadmin-only APIs enforce security and plan actions; logs retain actor and reason without passwords. Apply MySQL migration `2026_11_16_000002_add_business_plan_overrides`; `AccountManagementTest.php` is mandatory in CI. Complimentary Premium includes the configured Premium website booking rate, creates no payment record, and survives Stripe sync. Resolve active Stripe billing before manually overriding a plan. New team accounts have no shared default password. Access changes revoke sessions and custom permissions now round-trip correctly.

## 16 November 2026 — chat mentions, unread alerts and calendar density

[Chat alerts: deployment, configuration and required checks](docs/CHAT_ALERTS.md). Marketplace community/event chats now accept validated @mentions. Superadmin → Settings → Automated notifications has separate email/WhatsApp switches for direct messages, group messages and mentions. Customers have separate chat preferences; WhatsApp requires explicit opt-in. Railway simulates delivery and cannot send real messages. Apply the new MySQL migration and run the scheduled `chat:send-alerts` command in production. The new tests are mandatory in CI.

Calendar columns remain 240 px for one or two overlapping bookings, then expand by 120 px per simultaneous lane. Long chat threads return their newest messages in chronological order.

## 13 November 2026 — calendar, business onboarding and provider Stripe setup

See [provider payment setup and the wallet release checklist](PROVIDER_SETUP_AND_STRIPE.md) for booking and membership collections, Stripe settlement and Wise payout evidence.

Add business now creates an isolated Free website draft, then offers owner invitation or audited existing-account assignment. Business invitations cannot grant platform roles. Ownerless websites are scoped by business ID. Calendar overlap lanes expand and show customers; overnight bookings keep their full duration. The new MySQL migration and CI tests are listed in the linked guide.

# Promotions and comeback offers — 13 November 2026

**Latest owner-confirmed rules:** [Implementation, examples, deployment and mandatory evidence](docs/payments/PROMOTIONS_AND_COMEBACK.md).

- Provider promos discount the booking first; Bookboll's percentage is calculated from that discounted price. A configured fixed deposit remains fixed. Bookboll-funded promos/comeback offers are capped at the available platform share; provider revenue is untouched.
- The existing reminder command now issues a same-venue, single-use offer after the first marketplace session ends: default 10%, seven-day expiry, global/country/city controls, email/WhatsApp opt-in and duplicate prevention. Preview never sends marketing messages.
- Photo/video WhatsApp template upload and uncropped preview are supported. Membership discovery uses the listing's venue geography.
- Deploy the new MySQL migration with all frontends/backend. CI and runtime checks P25/P26 enforce these rules. Full-online provider settlement requires actual Stripe test-mode transfer evidence, not a wallet balance; see the linked guide's outstanding integration requirement.

# Current membership model — 13 November 2026

**Authoritative update:** Keep information-only customer discovery and offline enrolment, but provide private subscriber management for provider staff. [Manual member register: implementation and required checks](docs/memberships/MANUAL_MEMBER_REGISTER.md).

- Customers → Membership subscribers now supports manual enrolment, member contacts, membership dates/renewals, pause/cancel/reactivation, attendance and optional offline receipt records. No gateway, Stripe account, Premium or marketplace advertising subscription is required to use the register.
- No customer online enrolment, automated academy billing, membership wallet or Bookboll-managed academy payments. Offline receipts never enter platform financial analytics.
- Marketplace listing price remains USD 20/month by default with global/country/city overrides, separately on every plan. Premium still controls own-site public membership listings only.
- Listing forms now describe ongoing memberships, courses, lesson packs, camps and drop-ins with inclusions, audience, access and provider policies.
- The new MySQL register starts empty. Prior subscriber records are dummy data and are not imported. Historical membership preservation is no longer a rollout requirement. Unrelated booking/payment financial rules remain intact.
- P24 and CI enforce the manual register's business isolation, permissions, attendance, lifecycle and offline payment rules. Apply the 13 November migration and deploy the admin + public frontends with the backend.

The following 12 November section is superseded where it retired provider-operated subscriber and attendance tools; customer online billing remains retired.

# Current membership model — 12 November 2026

**Authoritative change:** Memberships are now academy contact listings. [Full implementation, API, billing and rollout guide](docs/memberships/CONTACT_LISTINGS.md).

- Marketplace: **USD 20/month per listing**, configurable globally and by country/city, charged separately on every business plan.
- Provider website: membership listings require an active paid **Premium** plan. Premium does not include marketplace subscriptions.
- Customers contact the academy by phone and pay it directly. Customer enrolment, subscribers, check-in and membership-wallet operations are retired; history stays intact.
- Admin/provider listing management, listing invoices, geography rate editor, marketplace detail, branded-site eligibility, navigation and business pricing copy use this model.
- Deploy all three frontends with the MySQL migration and backend. Marketplace visibility requires a verified paid period; no grace entitlement is invented. Real listing payments stay disabled in the Railway test workspace.
- **Mandatory P23:** CI and runtime release checks now require 23 rules, Stripe test-mode listing billing evidence and verified retirement of existing customer Stripe renewals. Never simply copy a database and enable live billing. Existing processor subscriptions must be ended/verified separately; no real customer charge or cancellation was performed here.

Earlier membership commission, wallet, trial and operational instructions below are historical and superseded by this section. Historical booking/payment rules remain in effect.

## Country supervision and editing flow — 12 November 2026

- Global overview separates marketplace fees, website fees, creation services and rewards, each with a direct edit entry. Country rows compare venue/business counts, booking rates, Free/Premium website rates and explicit override counts. Automatic website values are illustrated with the market booking rate and labelled; the actual listing override still applies.
- Default directory view is **Onboarded markets** (countries with a venue OR registered/operating business). All countries remains available. `GET /admin/geography/countries?view=onboarded|all|overrides` filters before pagination in MySQL. The overrides view covers country fee/service overrides, including 0% and disabled values; it does not imply a rewards or city audit. Existing country jurisdiction restrictions apply to every filter.
- Country management separates Fees & services, Cities, and Rewards. City filters expose fee/service overrides and disabled cities. Availability is separate from service creation permissions. Bulk availability is in a dedicated menu with its existing explicit scope confirmation.
- Fee/service editing opens the selected section. Changes across sections remain in one draft; before/after review lists all edits. Reset affects the current section only. Save is disabled when unchanged. Close/Escape/backdrop protect dirty edits. Failed city loads show retry rather than an empty-success view. Rewards split earning/redemption from customer tiers and protect unsaved edits.
- Required checks: `GeographySettingsTest` covers server-side directory filters and inheritance; `marketSettings.test.js` covers zero/false, section resets, formula previews, changed-source detection and validation across sections. Existing fee/checkout tests remain mandatory. This redesign does not modify saved rates or historical payments.

## Provider website fees — 12 November 2026

Implemented and enforced in MySQL/MariaDB. **Countries & cities → Global defaults / Edit country settings / City Settings → Provider website fees** controls the Free and paid Premium rates for **own-website venue bookings**. Membership commissions and event-seat fees retain their separate settings.

- `MarketSettings::SITE_KEYS`: `site_free`, `site_premium`, numeric percentages from 0 through 100. Stored in the existing `market_settings.values` JSON; no new schema migration or historical recalculation. Resolution: city override → country override → global value. Country/city `null` removes the local override. Zero is a real fee, never treated as missing.
- Global `null` means **automatic**, preserving existing behavior until deliberately changed: Free follows the applicable marketplace/listing commission; paid Premium uses half that commission. A custom website percentage replaces this automatic calculation, including when the listing has an explicit marketplace rate. Global changes leave explicit country/city overrides intact. Marketplace fees do not change with the business plan.
- GET/PUT `/api/admin/geography/settings/{scope}/{id}` returns and accepts both fields alongside the six original settings. An older editor omitting these fields preserves their existing values. Global updates require superadmin; scoped country/city authorization remains enforced. Changes are transactional and audited. Keep geography, checkout and admin deployments together.
- `CommissionPolicy::effectiveRatePct()` is authoritative. `quote()` uses it for both deposit and full online payments; `PaymentService`, storefront/catalog quotes and settlement snapshots share the result. The deposit is the platform fee included in the booking price; full online payment splits that same fee from the total. Do not charge the fee twice. Payout connection does not change the rate. Staff-created bookings keep their existing no-platform-fee rules.
- Paid Premium requires an active paid subscription, outside a trial and before expiry. Free, trial, past-due, canceled and expired subscriptions use the Free rate. Resolve an explicit venue `business_id` first, then legacy owner fallback, so the actual business's plan is used.
- **Historical records stay frozen:** a settings edit changes new quotes only. Existing bookings/payments settle using their recorded effective rate, fee and merchant share. Never use the current market rate to re-split historical records. Existing historical reconciliation rules and the live-payment release gate remain in force.
- Admin reference data exposes resolved `website_fees` on countries/cities. Listing examples and plan messaging must use those values, preserving null as automatic and zero as explicit; do not hardcode a universal 50% saving. The listing preview shows the actual Premium rate before upgrade.
- Required CI checks now include `GeographySettingsTest`, `OwnSiteCommissionPolicyTest`, `DepositFollowsSurfaceAndCommissionTest`, `CommissionSnapshotAndLedgerTest` and admin `listingPayments.test.js`: inheritance/reset, explicit zero, invalid bounds, old-client compatibility, plan eligibility, explicit business ownership, real catalog/deposit consistency, full-payment splits, unchanged marketplace fee and immutable recorded settlement.

## Countries, cities and rewards — 12 November 2026

Implemented in MySQL/MariaDB, with `GeographySettingsTest.php` in the required GitHub workflow. Deploy backend and admin together. Run migrations `2026_11_12_000001_create_market_settings` and `2026_11_12_000002_snapshot_booking_rewards` before accepting traffic (Railway startup runs migrations).

- **Inheritance:** `MarketSettings` is the common resolver: global → country → city. Explicit listing commissions and existing membership agreements remain higher-priority agreements. Global defaults require platform superadmin. Country admins can only edit their jurisdiction. Local `null` means inherit; **0% and false are real overrides**. GET/PUT `/api/admin/geography/settings/{global|country|city}/{id}` (global ID 0) accepts `values` containing all six fields: `facility`, `program`, `event`, `module_listings`, `module_classes`, `module_matchmaking`. All rates validate 0–100. Writes are transactional and audited.
- Existing country fees and city switches are preserved as explicit overrides, including disabled services. They are labelled as custom in the editor. Use **Use parent defaults for all** to intentionally reset a market; changing global settings does not silently replace its overrides. New cities inherit automatically. Module switches govern creation of new listings/programs/events, not removal of existing published records. Country/city availability is a separate control.
- **Real consumers:** customer booking and event court quotes, event seat rates, new membership program defaults and admin reference data use the resolver. Removed the hidden 20% membership floor and falsey-zero fallbacks. Provider users cannot lower their own program fee. Paid own-website plan discounts continue through `CommissionPolicy`. Saved booking/payment fee snapshots are never rewritten by a settings change.
- **Country directory:** counts are computed and sorted before pagination. Default sort is venue count descending, then business count descending, then name. Venues include registered active/inactive/draft records, with city fallback for missing country. Businesses count distinct registered businesses or businesses with venues in that country (explicit business link, legacy owner fallback). A business operating in multiple countries appears once in each applicable country. These are onboarded records, not marketplace-only counts.
- **Rewards choice confirmed by user:** replace fixed listing points with country/global earn rate. New eligible marketplace venue bookings snapshot `bookings.loyalty_policy`: country, rate, tier multiplier, expiry months, eligibility and net-booking-value basis. Award `floor(net total_price × earn_rate × multiplier)` on confirmation. Net total excludes discounts, including redeemed points. Staff/manual bookings, provider-site bookings, skipped-payment blocks, membership-session placeholders and hosted-event court reservations do not earn this venue-booking reward. Event activity bonuses are separate existing behavior.
- Rewards policies: `loyalty_programs.country_id = null` is the global policy. A country with no row or `inherits_global = true` inherits; an explicit disabled country policy stays disabled. Global tiers have `program_id = null`; countries with their own policy use their own active tier ladder. Tier selection uses that country's lifetime earned points. Retired tiers remain for historical references. Changing policy affects new bookings only; historical booking promises and point balances are preserved.
- **Expiry now enforced:** newly awarded booking rewards carry `loyalty_points.expires_at` from the booking's policy snapshot, measured from credit time. Zero months = no expiry. Historical credits without an expiry remain non-expiring. Country balance spends earliest-expiring lots first, expires only their unspent portion, and retains lifetime earnings for tiers. Checkout quotes and redemption enforcement use this same spendable balance. Customer ledger includes `expires_at`. Existing event/manual/import credits retain their existing non-expiring behavior.
- Acceptance: global/country/city save and inherit; 0%/false/reset; rate bounds; cross-country authorization; list counts/order; explicit listing rates; event creation guard; low membership rates; country rewards disabled/reset; inherited earning; tier multiplier; immutable reward promise; earliest-expiry balance without double-subtracting prior spending. Related deposit, fee-snapshot, country-ledger, redemption and geography soft-delete tests must continue to pass. No real Stripe charge is needed for these checks.

# Bookboll payments — current developer handoff

**Customer deposit confirmation (12 November):** A successfully paid deposit confirms the reservation immediately; the arrival balance stays pending. `initialBookingStatus()` and `autoConfirmBookingIfPaid()` enforce this for new payments. Customer booking responses expose `customer_status` and `status_label` for historical pending rows with paid deposit evidence; web/mobile clients must use this customer-facing status instead of the old raw `status`. Cancelled/completed bookings are never revived, and refunded/pending deposit rows do not count as successful deposits. My Bookings and checkout return use the same mapper and show the saved `due_amount` as due on arrival. No fee calculations or historical payment writes are involved, and no database migration is required (existing MySQL/MariaDB). Mandatory CI tests: `StripeMultiBookingSettlementTest.php` (settlement, remaining balance, replay, historical API projection, terminal/refund guards) and web `customerBookingPresentation.test.js` (customer labels and balances). Deploy backend and marketplace together; provider websites use the same marketplace bundle.

**Booking activity and records (P22):** [Required implementation and acceptance](docs/payments/BOOKING_ACTIVITY.md). Bookings and Analytics → **Bookings & activity** now share one complete, server-filtered query, with last month/custom dates, reservation date vs date booked, business/venue/listing filters, immutable staff/customer channels, full exports and repeat-booking metrics. Slot blocks, cancellations and refunds are distinguished from booking value; walk-ins do not inflate retention. Receipt amounts reuse the payment ledger rules. Provider business and listing access are enforced on reports, exports and CRM. Deploy both backend and admin frontend; no historical writes are needed. CI and runtime release evidence now require **22 rules**, including P22. Earlier counts of 21 below are superseded by this addition.

**Payment analytics (P21):** [Required implementation and acceptance](docs/payments/PAYMENT_ANALYTICS.md). Analytics → **Payments & revenue** now uses the same full authorized payment ledger, classification, filters and totals as Payments. External businesses received includes paid staff-added bookings; all external sales, staff collections and customer sales are separate labelled measures. Every chart/table must reconcile per currency. Runtime/CI checks now require **21 rules**, including P21, and current signed policy evidence. This is a read-only report change; do not rewrite historical payments to match a screenshot.

**Superadmin selected-payment actions (P20):** [Implementation and mandatory acceptance](docs/payments/BULK_PAYMENT_ACTIONS.md). Only platform superadmins can select payments, including **all filtered transactions across every page**, then preview offline collections or allocation corrections within the existing business. **Mark as paid must require Cash, Card terminal, Cheque or Bank transfer**, with nothing preselected. The chosen method must match the confirmed preview and be saved in the audit. Large selections preview all batches, save with progress, and stop on errors; completed batches remain saved and retries are idempotent. Apply the bulk audit migration. Keep audit history, enforce server authorization, conserve original receipts and require current evidence before saving. Stripe payments cannot be manually marked paid; staff bookings never gain fees. Policy/CI/runtime release checks require all **21 rules**, including the updated P20 and P21 and current policy checksum. No existing records are automatically changed by this release.

**Total sales and payment filters (11 November):** The first platform KPI is **Total sales · GMV** (`summary[].total_sales`): paid + pending reconciled payment allocations across every recipient, including external businesses and staff bookings. It includes fees plus venue/provider shares once, never the full receipt again. It excludes cancelled/refunded/skipped/unresolved records; the review notice discloses excluded records. It is not Bookboll revenue or profit. Existing received/fee/venue KPIs are unchanged. P13 and P15 now require these checks; changing the policy checksum invalidates older release evidence.

**Payment review actions:** [Required P19 workflow and acceptance](docs/payments/PAYMENT_REVIEWS.md). Platform admins can preview, confirm, annotate and reopen eligible review records. Apply the review-audit migration; preserve original receipts and enforce P19 in signed release evidence.

Updated 11 November 2026. This is the current entry point for the Payments rebuild and historical reconciliation. The previous README is preserved in the [historical implementation log](docs/payments/implementation-history-through-2026-11-11.md); its earlier rules, totals and preview restrictions may be superseded by later corrections. Do not use that log as a production deployment script.

## Before moving to the actual live database

**Migrate the approved rules onto the live records. Do not replace the live database with the corrected Railway snapshot.** Production has its own customers, new bookings, payments, credentials and processor events.

1. Follow the [production rollout and acceptance guide](docs/payments/PRODUCTION_ROLLOUT.md).
2. Use the versioned [rule inventory and exact historical exceptions](docs/payments/rules-v1.json) to check that every approved rule has an implementation and acceptance evidence.
3. Build and rehearse the production plan/apply/verify/reverse runner on a freshly restored copy of the live database. Compare row-level changes and per-currency totals before applying to production.
4. Apply only the reviewed plan, record every change, then verify totals, permissions, replay safety and new booking paths before reopening writes.

**Enforced release gate:** [Payment release checks](docs/payments/ENFORCED_RELEASE_CHECKS.md) now block production writes and processor mutations until externally signed evidence matches the code, policy, schema and database. Platform admins see the checks on Payments; there is no dismiss/approve button. Refund prerequisites are enforced separately. `php artisan payments:release-check` exits nonzero when blocked, and Railway startup runs the guarded workspace check.

**Still incomplete:** a portable production plan/apply/verify/reverse runner and fresh-live-copy rehearsal. These are explicit blockers, not completed checkboxes. The JSON inventory now supplies the gate's policy identity and required test coverage; it does not perform historical migration. Workspace correction commands remain restricted to the workspace database. Removing those guards is not a production implementation.

## Approved rules to preserve

**Checkout payments:** [implementation and mandatory acceptance](docs/payments/SHARED_ONLINE_PAYMENTS.md). A checkout with two slots now shows **one deposit payment and one remaining payment**: QAR 45 online (25 + 20 allocations), QAR 180 remaining (100 + 80 allocations). Use one checkout reference and one reference per phase; keep old per-slot IDs in the audit breakdown. Apply the new checkout-reference/collection-audit migration. New checkouts save a common reference; old ones require verified processor evidence. Remaining collection is one reviewed, atomic and replay-safe operation by the receiving business. Totals and CSV count allocations once. Enforced rules **P17_SHARED_ONLINE_PAYMENTS** and **P18_CHECKOUT_BALANCES** are mandatory; previous 18-rule release evidence cannot unlock this build.

Rates below describe historical policy, not a replacement for each booking's saved quote. Currency amounts must be calculated in integer minor units; never sum different currencies.

| Rule | Required treatment |
|---|---|
| Who created the booking | Use the recorded creator, creation history and entry point. The customer receiving a booking is not necessarily its creator. A later collector, current staff role or legacy `bookboll_web` label alone does not prove origin. Preserve uncertain origin for review. |
| External provider, customer deposit + arrival | The recorded online deposit is Bookboll's platform fee. The arrival balance belongs entirely to the provider. Provider cash/pending balances are neither Bookboll receipts nor a debt owed by Bookboll. Keep marketplace and provider-website channels distinct. |
| External provider, full online | Split the gross receipt into the actual saved Bookboll fee and provider share. Never count the gross again alongside those allocations. Allocation to a provider is not proof of a completed Stripe bank payout. |
| Own venue, customer booking | Separate the platform's internal fee from the venue's remaining revenue for online, deposit and full-arrival payment options. Deposit is platform fee and its arrival balance is venue revenue; full payment uses its saved quote. This is an internal split, not an external payout. |
| Own venue, missing historical customer split | Apply the owner-approved **20% platform / 80% venue** fallback only to the mapped historical customer cohort without a saved fee/split. Preserve existing quotes and deposit arrangements. Never use this as the rate for all new bookings. |
| Staff-entered bookings | **Zero platform fee.** An own-venue booking belongs entirely to Bookboll's venue business; an external-venue booking belongs entirely to that provider. Use the facility operator, not the staff member's employer, to decide the recipient. |
| Skipped payment | Availability block only. Do not infer receipts, earnings or pending money from its booking price. Existing posted money on a skipped booking is an exception to investigate, not silently delete. |
| Events and memberships | Event host/seat fees use their separately captured country-specific amount. Membership fees/shares use the saved business, channel and quote. Do not count an event fee as court revenue or each membership session as a new subscription payment. |
| Historical venue reassignment | Preserve existing external businesses. Keep both Bright Future venues and Al Sadd Bookboll-operated. Creating an external business without an owner account is valid. Snapshot IDs in the inventory must be matched to real production identities. |
| Historical arrival reconciliation | Only explicitly reviewed eligible customer arrival balances may be marked provider-direct cash. **Unpaid staff-added bookings stay pending.** Never mark pending online, cancelled, refunded, failed, disputed or skipped records as collected. |
| Landlord costs | Record fixed rent/revenue-share agreements and renewals with effective dates. Costs are separate from receipts and deducted once. External providers' arrival money is not a landlord obligation. |
| Unknowns | Unclassified receipts stay out of earnings. Confirmed own receipts with an unknown internal split count once in Bookboll received and remain separately disclosed as historical fee splits awaiting review. No guessed ownership or hidden balancing entries. |

**Bookboll received = paid platform allocations + paid own-venue allocations AFTER platform fees + confirmed own receipts still awaiting a split.** These buckets are disjoint. An own-venue receipt of 100 split into 20 platform + 80 venue contributes 100, never 120. A staff-entered own receipt contributes 0 + 100. An external staff-entered receipt contributes 0 to Bookboll.

These are receipt totals before landlord and other expenses, not accounting profit. Online versus on-site describes the collection method; it does not replace recipient or creator evidence. Payment status controls received versus pending. Full refunds remove both allocations from received totals.

## Implementation map

Paths below are relative to this repository. The rule inventory provides test traceability and the exact three retained-deposit corrections.

| Responsibility | Implementation |
|---|---|
| Creator evidence and staff correction | `bookboll-BACKEND/app/Support/BookingProvenance.php`; `app/Services/BookingCreatorReconciliation.php` under the same backend |
| Frozen ownership, channel and quote | `bookboll-BACKEND/app/Support/PaymentFinancialContext.php` |
| Own-venue allocation persistence | `bookboll-BACKEND/app/Support/OwnedVenueAllocation.php` |
| Classification, disjoint totals, filters and cache | `bookboll-BACKEND/app/Support/PaymentReportRules.php`, `PaymentReportTotals.php`, `PaymentReportFilter.php`, `PaymentReportCache.php`; `app/Services/PaymentReportService.php` |
| Transfer preview/apply and exclusions | `bookboll-BACKEND/app/Services/VenueTransferService.php`; `app/Support/LegacyReconciliation.php` — reconciliation version **3**, distinct from the outer contract version |
| Historical missing fee / original quote restoration | `bookboll-BACKEND/app/Services/HistoricalOwnedFeeReconciliation.php` |
| Three owner-confirmed retained deposits | `bookboll-BACKEND/app/Services/HistoricalRetainedDepositReconciliation.php` |
| Dashboard and transfer presentation | `bookboll-new-system/admin/src/lib/paymentReport.js`; `src/components/VenueTransfer.vue` under the admin app |
| Connected details, Stripe receipts and full refund operations | `bookboll-BACKEND/app/Services/PaymentDetailService.php`, `PaymentRefundService.php`, `StripeRefundGateway.php`; `app/Support/PaymentRefundAccess.php`; admin `src/components/PaymentDetails.vue` |

Existing commands, run from `bookboll-BACKEND`, are `bookings:reconcile-creators`, `payments:reconcile-owned-history`, and `payments:reconcile-retained-deposits`. They default to analysis and require `--apply` for guarded workspace writes. Their existing preview-specific eligibility makes them insufficient as a complete production planner. `payments:prepare-preview` is **not** a dry run: it mutates copied data, creates a preview administrator and deletes copied access tokens. Never use it or the snapshot-import startup script on production.

Schema changes and data corrections are separate. Review all pending migrations against the actual server before deployment; relevant files include:

- `2026_10_19_000010_add_operator_identity_to_venues_table.php`
- `2026_10_19_000011_create_venue_operating_agreements_table.php`
- `2026_10_19_000012_create_venue_contract_documents_table.php`
- `2026_10_19_000013_create_venue_transfer_tables.php`
- `2026_10_19_000014_add_record_purpose_to_bookings_table.php`
- `2026_11_10_000001_add_payment_financial_context.php`
- `2026_11_10_000002_create_payment_allocations_table.php`
- `2026_11_10_000004_record_booking_creation_provenance.php`
- `2026_11_11_000001_create_payment_allocation_corrections_table.php`
- `2026_11_12_000001_create_payment_refunds_table.php`

These are in `bookboll-BACKEND/database/migrations`. The intervening workspace-access migration is preview infrastructure, not production authorization policy. Do not run `migrate:fresh`, import the SQL snapshot, replace users/tokens or drop audit tables during cutover. Schema migration alone does not reconcile historical data.

## API and report contract

`GET /api/admin/payments/dashboard?report_version=2` returns server-derived perspective, paginated allocation rows, summaries per currency, review counts and filter options. Older responses without v2 must keep unreliable earnings summaries disabled in the frontend.

Search, multi-select status/method/category/channel/currency/source/location/listing/business, recipient scope, inclusive custom dates, amount bounds including zero, sorting and pagination must apply consistently to the whole authorized set. Resolve sibling receipts/allocations before filtering. The Payments report is uncapped by the separate Analytics activity page's 5,000 loaded-booking limitation. Report totals are not sums of the visible page.

- `listing_id` accepts comma-separated IDs (or an array), intersects `location_id`, and filters allocations before checkout grouping, summary and pagination. `filter_options.listings` contains `{value,label,venue_id,venue_name}` from the authorized ledger, independent of the active filters. The UI limits these to selected venues and removes incompatible listing selections; clearing venues preserves compatible listings. Provider requests cannot reveal foreign options or totals.
- Platform Business options start with `bookboll` / **Bookboll · own venues**. Match the historical `operator=bookboll`, not `recipient_kind=bookboll`: a fee from an external venue must not match this option. Multiple business choices form a union, e.g. `business_id=bookboll,7`. Keep frozen ownership after transfers.
- **On hold** and **Available for payout** are removed from the Payments filter. Wallet clearing (`wallet_transactions.status=on_hold`) is a separate process; do not delete or remap wallet records to implement this UI change. Payment filters retain Paid, Pending, Refunded and Cancelled.
- Cache namespace is now **v12**, so old cached rows without listing IDs are discarded. No historical payment amounts, fees, statuses or ownership are changed by this report update.

Historical operator/recipient, quote, currency and receipt links are server-owned snapshots. Current venue transfer, plan, commission or staff-role changes must not silently rewrite them. Provider historical ledger access must not expose another business's current booking details.

## Tests and remaining release work

**New payment details/refund workflow:** read [the refund implementation and deployment contract](docs/payments/REFUNDS_AND_PAYMENT_DETAILS.md). Full original Stripe refunds require platform `admin` / `super_admin`; provider identities never qualify. Confirmed refunds update all linked allocations together. Railway keeps real money movement disabled. Legacy provider-wallet credits without exact receipt/reversal links are explicitly blocked pending wallet reversal implementation; partial refunds and externally initiated refunds are not covered by this workflow.

Use a disposable `bookboll_test` database, never production, for Laravel integration tests. The inventory links the relevant tests for classification, creation evidence, saved quotes, transfers, permissions, report totals and historical corrections. Also run `php tests/payment-report-rules.php`, the admin tests and the admin production build. Archived test counts are evidence from earlier runs, not certification of a future production release.

Release work still required:

- Implement the production runner and release checks in the [rollout guide](docs/payments/PRODUCTION_ROLLOUT.md), including actual live identity/cohort mapping, complete audit, resume and compensating reversal.
- Exercise every live writer: marketplace web/mobile, provider website, admin, QR, events, subscription/manual membership charges and renewals. Preserve saved context and receipt links on later collection and webhook replay.
- Verify Stripe Connect in test mode, including actual fee/transfer behavior and ownerless-business eligibility. Railway's disabled integrations and wallet flags do not prove real payouts work.
- Replace any legacy settlement fallback to today's fee rates with saved evidence or explicit review. Audit remaining legacy due/reprice endpoints for raw receipt-plus-allocation double counting.
- Complete partial refund, refund-date adjustment, dispute/chargeback and processor-fee handling before claiming those reports are supported. Current full-refund handling is not a complete period cashflow or historical balance ledger.
- Validate provider/country/staff permission boundaries, consistent exports during concurrent writes, multi-replica shared cache/locking, and report invalidation after corrections. The separate Analytics activity endpoint still needs complete server-side aggregation.

## Railway reference only

Railway Stripe sandbox verification: browser reservation identity now uses a random `X-Bookboll-Hold-Token` instead of changing proxy IPs. Apply `2026_11_28_000001_preserve_slot_lock_expiry_on_refresh`; it prevents MySQL from expiring a refreshed hold through an implicit timestamp update. Required CI covers browser persistence, proxy changes, competing browsers and test-only Stripe isolation. See [conversion evidence](docs/BOOKING_CONVERSIONS.md) for the dedicated test pixel and actual payment results.

### Team, notifications and venue transfer update — 13 November 2026

- Transfer destinations must resolve active `owner` / `provider_admin` memberships as well as `businesses.owner_id`. Legacy admin-created businesses with an owner membership are not ownerless. The moved venue retains that owner's compatibility link, and any owner-membership change invalidates a prior transfer review. Covered by MySQL `VenueTransferTest`.
- Team permission labels refer to manual members and Stripe payment setup. Legacy withdrawal overrides remain stored for compatibility but are not offered as an active wallet control.

- Business invitations load server-authorized roles, venues and grantable capabilities from `GET /admin/businesses/{id}/invitation-options`. The POST persists account status, venue scope and permission overrides; foreign venues and platform-only grants are rejected. Team edit payloads must preserve `custom_permissions`. Updating venue pins clears the older membership pins so removed access does not remain effective.
- One owner per business: invitations and reviewed platform-account moves cannot replace an existing owner. First-owner assignment updates both `businesses.owner_id` and the canonical active `owner` membership inside a business-row lock. A changed owner invalidates an outstanding review. Assignment retry keys must belong to the same actor, business and preview token.
- Notifications now exposes active booking templates. Old customer membership auto-billing/trial/charge-retry templates are excluded even when saved in previous settings. Manual members are managed under `/subscriptions`; this register does not automatically send customer lifecycle messages. Marketplace listing subscriptions are a separate business expense. Comeback offer settings remain global/country/city rules, accessible directly from Notifications → Manage comeback offer.
- Run MySQL migration `2026_11_13_000004_add_transfer_arrival_policy.php`. Transfer reconciliation version **4** records `arrival_policy` in both preview and audit. New requests default to `keep_pending`; `confirm_cash` is an explicit alternative for confirmed customer arrival cash. Staff-added unpaid bookings always remain pending, with zero platform fee. The preview response must match the requested policy and any policy edit invalidates its token.
- Reconciliation retains per-payment fee/discount evidence. Excluded siblings receive a complete frozen ownership snapshot before the booking fallback changes, including records that previously had empty or partial snapshots. No additional receipts or payouts are created. Destination-owner changes require a fresh review. Full-online receipts without verified allocations remain excluded rather than guessed.
- Required regression coverage: `BusinessSetupAccessTest`, `BusinessAssignmentTest`, `LegacyStaffMembershipTest`, `VenueTransferTest`; admin `financeFlows.test.js`, `venueTransferView.test.js`, `notificationModel.test.js` and production build. These checks are included in the GitHub release workflow. Tests use the disposable MySQL `bookboll_test` database; never run destructive fixtures on Railway or production.

The working environment is an isolated, editable snapshot with real charges, Connect and outbound messages disabled. Use [the admin workspace](https://bookboll-admin-preview.up.railway.app/payments) to review the interface. Its corrected totals and test records must not become hardcoded production expectations.

Last recorded QAR verification: Bookboll received **824,736.40** = platform fees **156,638.70** + own-venue revenue **668,097.70**. Own pending **155,649.90** = pending platform **19,785.40** + pending venue **135,864.50**. Three cancelled legacy receipts remain in review and contribute no received or pending earnings. These figures refer to that snapshot and verification time only. The full history, including capacity recovery and earlier superseded totals, remains in the archived log.
