# Bookboll service rules and policy plan

## Scope

Use this roadmap for work on booking, membership and event rules, regional rates and provider exceptions. The [earlier admin plan](ADMIN_EXPORTS_POLICIES_WALLETS_ALERTS_PLAN.md) covers the original policy editor and acceptance rollout. Policies remain in English. Railway preview is the only release target for Batches 1 through 8.

## Batches

| Batch | Work | Completion check |
| --- | --- | --- |
| 1 | Audit published terms and correct misleading ownership, rates, deadlines and refund wording. Rename the Payments navigation item to Payment Records. | Rehearse publication, verify version 3 for both audiences and preserve earlier signatures. |
| 2 | Centralise settings and checkout previews for bookings, memberships and events. Show who controls each rule. | Platform staff can preview the customer experience without saving. Providers can read the applicable rules. |
| 3 | Add platform-managed regional and business exceptions for eligible rules. | Show the inherited value, any override, the effective date and who approved it. Test activation, expiry and fallback across countries, cities and businesses. |
| 4 | Give providers a read-only view of their applicable commercial terms. | Show the source of each fee by channel, including venue and listing exceptions. Keep rates separate from customer deposits and provider tax. |
| 5 | Make checkout, booking details, cancellation previews, receipts and messages consistent on both storefronts. | The displayed cutoff, currency and refund outcome agree with the recorded booking. |
| 6 | Target material updates to the affected audiences. | Scope acceptance to the correct customer or business and version. Cover active sessions, other devices and team access. |
| 7 | Protect historical terms and financial calculations when rules change. | Record the resolved rule source, version, time zone and values. Verify refunds, fees and payouts against the original transaction. |
| 8 | Rehearse migration, regression checks and rollout. | Compare a recent copy before and after, verify old links and agreement history, and document rollback. Production requires separate authorization. |

## Batch 1 audit

On 20 December 2026, the starting copies on preview were customer v2 (16 topics), provider v2 (17 topics) and privacy v1 (12 topics). All 45 topics were checked. The editor had no pending changes. Ten topics changed in v3.

| Area | Finding and correction |
| --- | --- |
| Customer bookings, payments and refunds | Bookboll sets venue cancellation rules on both storefronts. Checkout shows the applicable hold and payment deadlines. My bookings shows the refund deadline in the venue’s time zone. Direct payments stay with the provider. Eligible card payments can have a choice in My Wallet. The portion funded by credit returns as credit. |
| Customer offers and events | Points belong to the participating business. The event fee depends on location. The private invitation exception remains distinct from paid public spots. |
| Provider fees, wallets and Premium | Removed universal rates, the fixed hold period, old offline fee and wallet rollout language, and the static subscription price. The actual fee depends on the service, channel and applicable overrides. |
| Provider website and cancellations | Venue rules cannot override the Bookboll cancellation rules. Providers must honour each booking’s deadline. Distinguish direct repayment from a Bookboll refund. |
| Privacy | No version or acceptance change. |

### Operating rules checked in code

- [Booking settings](../bookboll-BACKEND/app/Support/BookingPolicies.php) supply the current platform defaults. Preview uses a 10-minute slot hold, a 10-minute payment deadline, a 2-minute staff processing grace period and a 48-hour cancellation window. These are configurable values. The [booking model](../bookboll-BACKEND/app/Models/Booking.php) records the window and time zone. [Customer cancellation](../bookboll-BACKEND/app/Services/CustomerBookingCancellation.php) includes the exact cutoff. Legacy bookings missing the snapshot fall back to the current setting. Review this case before regional rollout.
- Eligible online full and balance payments qualify by the venue deadline. Customer cancellation forfeits online deposits. Membership terms follow the selected plan. [Event participation](../bookboll-BACKEND/app/Services/EventJoinPaymentService.php) has a separate 48-hour credit rule for full payments. Player cancellation forfeits a deposit. Whole-event cancellation returns eligible online payments including deposits.
- [Commission resolution](../bookboll-BACKEND/app/Support/CommissionPolicy.php) checks listing, venue, business, city, country, then global rates for the applicable channel. A zero override is valid. New offline sales carry no platform charge. The [event host flow](../bookboll-BACKEND/app/Services/CustomerGameService.php) uses event geography. The one-tenth minimum spot price is a price floor.
- The customer refund arrival estimate of 5–10 business days, the 30-day privacy response period and the 12-month provider liability reference are separate from booking cutoffs. The optional no-show and membership trial notices and the event cancellation window are still resolved at publication.
- The [English defaults](../bookboll-BACKEND/resources/policy-sections.json) and [required placeholders](../bookboll-BACKEND/app/Support/PlatformPolicies.php) apply to new drafts. Compare any existing draft with the current release before editing. Retired placeholders must be removed before publishing. Preserve custom edits and earlier signed snapshots.
- The [shared checkout notices](../bookboll-new-system/shared/bookingPolicies.js) display current timings. Changing general agreement text does not change the underlying payment, commission, refund or access rules. Regional cancellation overrides are future work.

## Batch 1 Railway preview verification

The preview branch `codex/payments-railway-preview` deployed application commit `a717d8e7` to the admin, marketplace and business services. The first admin build encountered HTTP 429 from the base image registry. Retrying the same commit succeeded.

| Release on 20 December 2026 | Effective time in UTC | Outcome |
| --- | --- | --- |
| [Customer terms v3](https://bookboll-marketplace-preview.up.railway.app/terms?policyVersion=3) | 08:03:09 | Five updated topics. One acceptance per customer. |
| [Provider terms v3](https://bookboll-business-preview.up.railway.app/terms?policyVersion=3) | 08:03:11 | Five updated topics. One owner acceptance per business. |
| [Privacy v1](https://bookboll-marketplace-preview.up.railway.app/privacy-policy?policyVersion=1) | Unchanged | No acceptance prompt. |

- Before publishing, 126 backend tests across eight relevant suites and 795 frontend tests passed. All three frontend builds succeeded. An isolated preview rehearsal checked publication and reacceptance. The temporary releases and decisions were removed.
- Chrome checks used 1474 px desktop and 390 px touch emulation in light and dark themes. Payment Records opened at the existing `/payments` route for QA platform and provider accounts. The booking settings preview showed the configured window and the zero and one-hour cases without saving changes.
- After publication, every customer and provider topic matched the reviewed English text. The previous version links still opened v2. The privacy text matched v1.
- Both QA accounts were blocked before acceptance. Protected reads and writes returned HTTP 428. Escape and clicking the backdrop left the prompt open. The customer and business owner each accepted once. Fresh sign-ins restored access without prompting again. Staff saw the owner’s business acceptance. The history viewer matched all three signed versions, including their effective times.
- No layout or script errors appeared in these checks. Four company balance totals stayed unchanged. No production settings, financial records or signed copies were edited. The QA accounts retain their legitimate preview v3 acceptance history.

## Batch 2 · Service rules

Open **Settings → Service rules** at `/service-rules`. Old General settings links for policies lead here. This page controls the working rules. **Platform policies** remains the separate editor for signed documents. Changing a service rule does not republish or rewrite an agreement.

| Service | Platform controls | Other decisions |
| --- | --- | --- |
| Bookings | Slot hold, online payment deadline, internal payment grace, refund deadline and no-show notice. | The venue deadline applies to new bookings on both storefronts. Customer cancellation forfeits an online deposit. The processing grace is visible only to authorised platform admins. |
| Memberships | Separate guidance for paid enrolment and free trials. | The selected plan sets the price, trial length, renewal method, pauses and when access ends. The preview uses examples. The customer's actual plan determines checkout and existing enrolments keep their terms. |
| Events | Time to hold the host's venue and a notice for paid players. | Hosts set spot prices, payment options and joining deadlines. The host's booking follows the venue rules. The player refund deadline stays fixed at 48 hours for full payments. A player who leaves loses their deposit. A whole-event cancellation returns eligible deposits. Private invitations require no payment. |

Only a global Platform Admin or Super Admin with platform administration access can change these settings. Providers can inspect the rules and switch between examples. A business support session cannot edit them. Previewing a change does not save it. Save reviews the changed fields in the selected tab. Switching tabs with edits offers to keep or discard them.

- [Service rules page](../bookboll-new-system/admin/src/pages/ServiceRules.vue) and [checkout messages](../bookboll-new-system/shared/serviceRules.js) share wording with the customer screens.
- [Rule resolution](../bookboll-BACKEND/app/Support/BookingPolicies.php) serves the dashboard at `GET /api/admin/service-rules` and the public checkout at `GET /api/marketplace/booking-policies`. [Settings writes](../bookboll-BACKEND/app/Services/SettingService.php) validate the submitted values, enforce edit permissions and synchronise the older slot lock key.
- Batch 3 extends these controls to countries, cities and businesses.

### Preview verification for Batch 2

- Railway preview deployed `d7eae5d5` to all three services and `a684074b` to admin and marketplace for layout and contrast. The rule, checkout, cancellation, membership and event suites passed locally with 341 backend tests. The admin and marketplace builds passed with 500 admin tests and 295 marketplace tests.
- Railway preview returned the same public rules to providers and customers. Only the platform admin response contained processing grace. Invalid values were rejected and provider updates were denied. The exact editor save API is the bulk settings endpoint. Railway preview blocks the single-setting URL containing `membership_checkout_notice` because its integration guard matches `checkout` in the path. The editor uses the working bulk route. Both write paths were tested against a disposable local database.
- Platform admin and provider owner accounts checked all ten preview scenarios at 1474 and 390 pixels in light and dark mode in Chrome. Also checked the menu at 320 pixels, validation, unsaved edits, reset, discard and the confirmation review. Browser-only save responses tested failure and retry without changing shared settings.
- Customer checks used a preview venue listing, paid plan and cancelled deposit event. Browser-only holds and optional sample notices allowed tests without reserving inventory or publishing messages. Browser fixtures also covered full payment for an event, expiring and automatically renewing trials, and switching to paid enrolment. The booking terms link measured 7.34 to 1 in light mode and 7.20 to 1 in dark mode. No purchase, enrolment, join or payment was submitted.
- Existing customer and provider v3 documents remain in force. Both QA accounts still had access without a new acceptance prompt. Four Bookboll wallet totals were unchanged. No policy was published or accepted as part of this batch. No production changes.

## Batch 3 · Country, city and business overrides

In **Settings → Service rules**, open **Platform defaults** to find a country, city or business by name or ID. Choose Bookings, Memberships or Events. Each field shows its inherited value. Choose **Override** only for fields that need a local exception. **Use inherited** returns the field to its parent on save. A zero refund window and an intentionally empty notice both count as explicit overrides.

The first active value wins for each field in this order.

1. Business operating the service
2. City of the service
3. Country of the service
4. Platform default

A business exception applies across its venues. A city supplies its country when the venue has only a city. If neither is known, the business country can supply the country. A service with no known region skips the regional levels. **Preview venue** changes the location used for inherited values. Providers can inspect their own venues without editing or browsing other businesses. Public details carry only the applicable notices and timings, resolved on the server from the listing, membership operator or event. The customer's browsing location does not choose the rules.

| Module | Eligible fields |
| --- | --- |
| Bookings | Checkout hold, payment deadline, cancellation hours and no-show notice |
| Memberships | Paid checkout and trial notices |
| Events | Venue hold while hosting and the paid spot notice |

The platform's internal payment grace, signed event cancellation cutoff, prices, commissions, plan terms and host choices stay as before. New bookings save the cancellation window and payment deadline at creation. Legacy records without those snapshots retain their previous platform fallback.

### Scheduling and approvals

- Blank start means immediately. Blank end means ongoing. The editor displays browser-local times and sends UTC. An override applies from the start until, but excluding, the end. After expiry the current parent value applies automatically.
- An authorised platform admin confirms changes. You can schedule a new exception for a future start. Changing or withdrawing an active exception takes effect immediately. The editor shows the approver and dates for the selected scope. Cancel a scheduled exception before it begins or return an active exception to inheritance. Withdrawals preserve the original approval.
- Writes to one target run in a transaction. Overlapping schedules and stale edits are refused. Refresh the page to see the latest approvals before retrying.
- [Resolver](../bookboll-BACKEND/app/Support/ServiceRuleOverrides.php) · [Dashboard API](../bookboll-BACKEND/app/Http/Controllers/ServiceRuleController.php) · [Regression tests](../bookboll-BACKEND/tests/Feature/ServiceRuleOverridesTest.php)

### Batch 3 verification on Railway preview

Application commit `02dee61b` deployed to the admin and marketplace services. The admin service also runs the API and received the target isolation fix in `81dfa453`. Railway skipped the unchanged business shell. Both frontend builds passed. The regression runs passed 347 backend tests across 16 suites, 505 admin tests and 295 marketplace tests.

- Admin and provider accounts checked the rules in Chrome at desktop (1474 × 980) and mobile (390 × 844) viewport sizes, each in light and dark mode. Each of the three scopes and modules was previewed. The provider could read effective values but could not select another business or submit changes.
- Confirmed schedule validation, cancellation before activation, immediate changes, return to inheritance and provider visibility. The customer booking, membership and event screens passed in the same four layouts. Customer tests used a browser-only venue hold, a paid plan and an existing cancelled deposit event. No reservation, payment or enrolment was submitted.
- Two simultaneous business overrides exposed a lookup that matched the scope alone. The corrected query requires the scope and the exact target ID. A regression test also covers identical numeric IDs across different levels.
- Retested with two countries, Doha and two businesses at once. The booking inherited the Qatar notice, the event inherited the Doha notice and the paid membership used its own business notice. The membership venue lacked region data and used the platform default before its business override. All twelve customer combinations passed with overrides active.
- Verified timed activation, automatic expiry and fallback to the current parent. Restored the original values, confirmed no test overrides remain active or scheduled and checked that all four Bookboll wallet totals stayed unchanged. Approval and withdrawal history remains. No signed policy, commission rate, global setting or production data was changed.

## Batch 4 · Provider commercial terms

Open **Settings → Commercial terms** in the provider dashboard. Choose a venue, then Bookings, Memberships or Events. Start with the defaults or select an individual listing. The exceptions list jumps directly to the affected item. For an item exception the page shows both the current rate and the rate the venue would otherwise supply. Use **Refresh rates** to read the latest values.

- **Bookings and memberships.** Read marketplace, website, online collection and offline rates separately. A marketplace exception does not change the website rate. Booking and membership collections have independent schedules. The offline commission for new sales is zero, even on records with historical offline overrides.
- **Events.** The court uses the listing’s marketplace booking rate. The paid spot uses the event location’s rate and affects the host’s proceeds separately. A website override does not count as an event exception.
- **Inheritance.** For each channel the first configured rate wins, including an explicit 0%. Check listing or membership, venue, business, city, country and platform default in that order. The customer’s deposit and provider tax are separate from the commission rate.
- **Access.** Provider users need access to view payments or wallets. Venue, listing and membership assignments still apply. The [read-only API](../bookboll-BACKEND/app/Http/Controllers/ProviderCommercialTermsController.php) derives the business from the authenticated account. It has no editing endpoint. The platform fee editor remains separate.
- **Scope.** The [dashboard](../bookboll-new-system/admin/src/pages/CommercialTerms.vue) uses current [checkout rates](../bookboll-BACKEND/app/Support/CommissionPolicy.php) for new sales. Use Payment Records for historical deductions. This release does not recalculate transactions, change fees, edit signed terms or require new acceptance.

### Batch 4 verification on Railway preview

- The dashboard and API were deployed together in `6d3de04b`. The mobile tab layout and exception selector were refined in `d4059509`. No marketplace or business shell code changed.
- Local regression runs passed 624 backend tests across 22 suites and 509 dashboard tests. The dashboard build passed. Coverage includes permission revocation, venue and item assignments, transferred venues, zero rates, unassigned memberships and separate collection rates.
- Compared 332 rates and their sources with the preview admin schedule for QA business 25. This covered 15 booking listings, 64 memberships, two venues, four defaults per service per venue and four listing or membership channel exceptions. Checked the venue commission and paid spot fee separately in Events.
- Chrome used desktop (1474 × 980) and mobile (390 × 844) viewport sizes with light and dark themes. Checked the controls, venue changes, individual rates, exceptions, help, refresh, provider access and platform exclusion. At 320 pixels also checked a failed request and retry, a 0% exception and searching many exceptions with browser-only responses.
- The tests used the QA provider’s existing rates and made no fee edits, bookings, payments or transfers. The before and after fee schedule and all four Bookboll wallet totals matched. Production remained untouched.

## Batch 5 · Customer terms across storefronts

The Railway preview API runs `750bbda7`. The storefronts run `53e8f1c8`. Both include the initial changes in `0283a8c7`. This release leaves signed agreements, refund processing, commission rates and payout calculations unchanged.

### What customers see

- **Venue bookings** use the same deadline calculation for the checkout quote and cancellation estimate. Each selected slot has its own deadline in the venue’s time zone. My bookings uses the recorded window and currency. The cancellation preview distinguishes an online refund from credit returning to My Wallet and explains any retained deposit. Customers arrange repayment of money paid directly at the venue with that venue.
- **Memberships** distinguish immediate cancellation, the end of a paid period, commitments, instalments, trials and unused visits. Ending access and requesting a refund are separate actions.
- **Events** show the deadline for a full online payment or explain that the player loses their deposit if they leave. Cancelling the whole event covers online deposits and removes instructions to pay on arrival. Player messages use the recorded payment method. Provider event links open the corresponding Bookboll event because the marketplace processes event registration and payment. Private player tokens stay in the URL fragment.
- **Receipts and messages** use the booking, enrolment or event payment details. New documents show cancellation terms in a full-width section. Existing documents and their links remain intact. PDF downloads are generated on demand.

### Verification

- Two local runs covered 689 backend tests with 6,772 assertions. All 299 storefront tests passed and the web build succeeded. Checks included a zero-hour exception, different slots, a daylight-saving transition, the exact cutoff, currencies with zero to three decimal places, saved terms after an override changed, receipt rendering and accounting.
- Chrome checked desktop (1474 × 980) and mobile (390 × 844) in light and dark mode on Railway preview. The provider sites use a fixed brand background. The dark tests changed only the browser’s copy of that background, leaving provider settings unchanged.
- Verified full and deposit quotes on both storefronts, distinct deadlines for two non-adjacent court slots, membership checkout, and the event link from a provider site to Bookboll. Checked the payment notices for overflow and contrast. The browser simulated slot holds while the quote requests used the preview API.
- The signed-in QA account’s saved deadlines matched the cancellation estimates. Membership confirmation dialogs matched the account cards. Checked existing signed links and generated PDFs for a booking invoice, booking receipt and refund receipt. The available event was cancelled. Active player cases used browser-only examples for early departure, late departure and a deposit, including a paid currency different from the public offer.
- No purchase, cancellation, refund, payout or outbound customer email was submitted. Production remained untouched.

## Batch 6 · Targeted acceptance

Railway preview runs `2112cc45` with backend corrections `0bc93072` and `3913f158`. Global customer and provider terms remain at v3. Privacy remains at v1. Production is unchanged.

### Choosing who signs

- For a written change, a Super Admin opens **Settings → Platform policies**, chooses customer or provider terms and selects the audience. Use the global document only for terms that apply to everyone. Choose a country, city or business to write a separate English addendum. Review the audience and summary, then publish immediately or schedule it.
- Global terms and each local addendum have independent versions. A person covered by several addenda accepts each current edition once. The previous signed text stays available in Agreements. Public terms pages never serve private additions.
- Customer matching uses recorded bookings, memberships, hosted events and joins. A first checkout can also establish the service location. Booking records and membership collections use account IDs. Class subscriptions, hosts and joining players use account UUIDs. Changing a language, browsing city or IP address does not select an agreement.
- Provider agreements belong to the business. An owner signs once for the team. Staff must wait for the owner and cannot sign or read a private rate change. Active devices check on focus, navigation and every 15 seconds. The server returns HTTP 428 while the applicable signature is missing. A blocked purchase is never replayed automatically.

### Commission changes

- Edit percentages using the existing fee controls. Saving a change compares the effective rates of existing booking and membership listings before and after the edit, including marketplace, provider website and payment links. A country, city, business, venue or listing edit only prompts owners whose rates actually change.
- A specific exception that keeps the same percentage needs no signature. Unseen changes for a business appear together. Restoring the original rate before the owner signs removes that change. Event participant fees apply to hosts separately from the venue provider’s commission.
- A saved fee change takes effect for new quotes under the existing pricing rules. Acceptance controls provider dashboard access. It does not delay the price change or recalculate older transactions. Merely editing a service notice or deadline does not publish a legal update.
- The deposit scenario in **Service rules** and the expanded booking policy at checkout explain that a customer who cancels forfeits the online deposit even before the refund deadline. A player who leaves forfeits the deposit too. If the host or Bookboll cancels the whole event, the existing player refund rule still applies.

### Verification

- Local regression runs covered 432 distinct backend tests in 17 suites and 808 frontend tests. Both frontend builds passed. The tests include cross-business access, a refunded balance separate from a retained deposit, changes hidden by a local rate, first-time checkout, stale signatures and matching UUIDs with a shared numeric prefix.
- The Railway preview editor exercised draft, review, publication and the online deposit scenario at 1474 × 980 and 390 × 844 in light and dark mode. Read-only cancellation checks showed zero refunded for three existing deposits, including an early cancellation.
- Isolated releases tested country, city and business terms for customers and providers. Two versions per scope preserved earlier signatures and rejected cross-account access. Independent Chrome sessions for one customer on two devices, one owner on two devices and a staff session verified mandatory prompts, agreement history, automatic unlock, and the absence of layout overflow or script errors.
- The preview fee rehearsal compares proposed rates in memory. It covers an unchanged listing, a different percentage and an unsigned proposal returned to the original rate. The initial rehearsal kept a stale prompt after reversal. The fix retires that proposal, with a regression test for both the isolated proposal and persisted local database changes.
- Compared the affected fees in the review and the private agreement for one membership, 76 venue entries and 77 business entries. Each listing, channel and before/after rate matched. The second business and the customer had no commission prompt. The stored rate revisions and company wallet totals stayed unchanged.
- Provider-site signatures were recorded as provider-site decisions. The QA brand uses a fixed light background. For the dark run, Chrome applied a dark background to its copy of the brand response. No site settings changed.
- Rehearsal versions and signatures were removed. The original v3 signatures and global releases were checked after cleanup. No new charge, cancellation, refund, transfer or real rate change was made on preview.

## Batch 7 · Historical prices, commissions and refunds

Railway preview revision `e61f60e7`. New transactions keep the effective service rules alongside the agreed price and fee data. Each rule records its source and applicable override ID. The snapshot also includes the time zone, a version derived from the effective terms and the UTC capture time. No schema change, historical rewrite or new policy acceptance was required.

- **Bookings.** Keep the quoted fee, its source, the checkout deadlines, payment grace period and cancellation window. When reconstructing a rate from a recorded fee, use the saved discounted amount before tax. Missing commission evidence requires review. If a paid reservation needs a refund decision and its original deadline cannot be verified, stop the cancellation for review and leave the booking and money unchanged.
- **Memberships.** Preserve the enrolment terms, time zone and commission through payment, renewal and collection. A separate payment link may have its own agreed fee. For older paid orders that predate configurable commissions, the existing historical rate is 10%.
- **Events.** A reserved spot keeps its price, payment method, host share, commission and departure deadline even if the public offer changes. For an older event without captured times, use the original 48-hour rule with the event's local start time. A missing historical time zone can still require the venue time zone.
- **Deposits.** A customer cancelling a reservation or leaving an event gets no refund of the online deposit. If the host or Bookboll cancels the whole event, players get their online deposits back.

### Verification on 20 December 2026

- The final results across 28 backend suites were 771 passing tests. All 509 admin and 299 storefront tests passed. Both frontend builds completed.
- Railway ran the wallet rehearsal inside a transaction that rolls back. A QAR 40 booking kept its 10% commission and 31-hour cutoff after the test listing moved to QAR 75 and 22%, the exception was revoked and the venue time zone changed. The rehearsal also changed a membership price and commission, then checked a paid event spot against a different offer and start time.
- Before and after deployment, the selected financial and status fields matched for 69 bookings, 38 memberships and one archived event. The provider fee schedule and all four Bookboll wallet totals matched. Three deposit cancellation previews showed zero refundable. English v3 and earlier acceptance history remained intact.
- Chrome at 1474 × 980 and 390 × 844 in light and dark mode passed 24 storefront and 16 history and cancellation checks. The provider site routes event details to the marketplace. The browser intercepted slot holds, used real preview quotes and applied a dark background locally for the fixed-light QA brand. No site settings changed.
- The provider view checked 332 rates, including 79 overrides, and refreshed the selected venue. The admin payment drawers matched the refund totals for a booking, a membership, a full event payment and an event deposit in all four layouts. No new charge, cancellation, refund, bank transfer or shared rate change was made.
- Traced the event payments to the corresponding cancelled events in the moderation register. The QAR 20 deposit on event 162 remained in customer credit. The QAR 50 full payment on event 161 had been returned to card with no credit left. Both host credits had been reversed.

## Batch 8 · Migration rehearsal and release preparation

**Initial rehearsal passed. Production release is on hold.** The five membership references identified here were resolved in the historical recovery follow-up below.

### What ran

- Tested revision `a8b17fd5` in the Railway preview workspace on 20 December 2026. The admin service hosts the API. Both storefronts used their existing builds. Production was outside the test scope.
- Applied the full migration set on disposable MariaDB. Confirmed the last three migrations by name, rolled them back in reverse dependency order, reapplied them and ran the migrator again. All 276 migrations were present and the last run had no work.
- `php artisan preview:rehearse-service-rules` requires the preview flags, the named database and the completed import marker. It takes a repeatable, read-only snapshot of the preview data. Only a temporary SQLite database in memory receives the migration commands. The test copies the policy, signature and override rows and the selected financial and document columns. It compares ordered digests after installation, rollback and restoration. This covers the service rule release. A full recovery of a production backup remains a separate release requirement.
- The first preview run rejected a locking statement in the report. The credit pool report now reads all backing from the same snapshot. Wallet operations still lock credit, payments and uses during a transaction. The owner permission test now checks the required agreement first and then confirms that the owner still cannot edit a platform commission.
- Local regression results across the final run of each suite were 1,072 backend tests across 44 suites and 813 frontend tests (509 admin, 299 marketplace, five business). Admin, marketplace and business builds passed.

### Historical checks and reconciliation

All selected values and row counts matched after each migration step. The checks covered 19 tables, including 19,214 bookings, 94 membership collections, 76 membership receipts, 13 events, 25 join requests, 22,654 payments, 21,850 allocation rows, 45 refunds, 245 document records, 10 policy records, seven agreements and 37 rule overrides.

| Preview history | Evidence requiring review |
| --- | --- |
| 2,358 fully paid online bookings | 2,340 lacked the original cancellation window and 2,340 lacked the time zone. Of the rows marked pending or confirmed, 2,330 lacked at least one of these fields. The stored fee check flagged 2,197 missing or inconsistent rates. |
| 70 paid membership collections | 24 lacked the recorded rate and 45 lacked a time zone in the sale or service terms. |
| 5 event join payments with a paid or refund status | All five recorded the fee. All five lacked a complete original start time and time zone. |

These groups overlap. A missing field can require evidence from an older receipt. Status alone does not identify future reservations. The rehearsal left existing rates and deadlines unchanged.

- Protected credit was AUD 254.94. Pending refunds were AUD 0.00. The wallet, credit activity, credit categories and reserves each reconciled to AUD 0.00 difference. No unverified refunds or unmatched returns were found. Simulated transfer holds were separate at AUD 246.20 for providers and AUD 79,331.00 for Bookboll.
- Of 16,511 allocation groups, five need review. Payments 28225, 30792, 30855, 30918 and 30980 were cancelled online membership records with QAR 0.00 and no card charge. Each pointed to a credit payment for which the check found neither a membership collection nor a matching account credit payment for that customer and currency (`membership_credit_payment_unmatched`). The initial receipt check flagged all five. There was no evidence of a cash shortfall in the pool calculation.
- The preview readiness response had 25 unmet production checks out of 29, including receipt verification, the production runner flag, shared locks, restore evidence, signed approval, webhook recovery and processor configuration. Preview can run with these checks open. Leave production blocked. The runner exists in code but the release policy still marks it unready.

The preview startup script runs the rehearsal automatically. Check the four `Service rules rehearsal` log entries for deployment `e6795952`. A successful command confirms the migration comparison. A separate `review_required` flag reports reconciliation exceptions. Compare digests across runs only when the source rows are unchanged.

- Policies, signatures and overrides · `6bd6c090f8d15443730c8270ed67a71e13e8daef1eadce1eb58a93502e4df349`
- Selected historical fields · `4992d9033b79de0bb05678ffb79ea7a404576ba2cfe58f32385b952b616b559a`

### Browser and account checks

- Chrome ran 24 storefront checks and 16 history and cancellation checks at 1474 × 980 and 390 × 844 in light and dark mode. Checked booking quotes and deadlines, deposits, membership offers and cancellations, and the archived event through both storefronts. Event links lead to the marketplace. The QA provider brand forces a light background. The browser adjusted its own copy of that background for the dark tests and intercepted slot holds. Checkout and cancellation were never submitted.
- Reopened four signed customer documents across deployment. Each rendered the same content. Compared seven published customer, provider and privacy releases and both account histories. Customers and providers retained their signatures for versions 1 through 3. Followed the previous and current version links in each browser layout.
- The same 69 bookings, 38 memberships, archived event, provider rate schedule and four company wallet amounts matched across the rollout. All three deposit estimates returned zero for customer cancellation. On two events cancelled as a whole, QAR 20 remained in customer credit and QAR 50 had returned to card. Both host credits were reversed.
- Checked service rules, the policy editor, credit pool, provider terms and payment detail screens. A login request returned HTTP 502 during an earlier restart. The provider check passed after startup and compared 332 rates including 79 overrides. No change to shared rates, policies, acceptances, funds or transfer instructions was requested by the test clients. No new processor transaction was used.

### Release decision and recovery

Hold the production release. The preview readiness check permits sandbox traffic only. The [payment gates](payments/ENFORCED_RELEASE_CHECKS.md) require target-specific evidence. No production backup, signing key, processor setting or release approval was accessed.

1. The preview follow-up below resolved the five payment references. Keep the allocation check enabled. Reconstruct missing historical terms only from verifiable contemporaneous evidence. Keep ambiguous transactions under review. Rerun the receipt and credit checks before considering a correction complete.
2. Rehearse on a recent authorised production backup in a separate environment, prove the restore, compare agreement and document history, and review any proposed historical changes before applying them. Verify the runner against the approved policy, locks, webhook recovery, payout evidence and the exact release identity. Get separate authorisation for production.
3. For a preview regression, stop the rollout and revert application code to the previously healthy preview build (`e61f60e7` for Batch 7). Preserve the policy and agreement tables, financial records and document generations. Never run a down migration on shared signed history. Check the service health endpoint, old links, agreement history, four balance amounts, credit reconciliation and receipt exceptions before reopening. If a data mismatch appears, preserve the evidence and rehearse recovery in a separate copy first.

## Follow-up · Historical recovery on Railway preview

### Scope and evidence

The 20 December 2026 investigation used the imported test database, its November reconciliation audit, original payment allocations, booking edit histories, the encrypted sandbox cleanup backup and the service code in effect at the time. Production was excluded. The recovery did not contact a processor or initiate a booking, cancellation, refund or payout.

| Area | Evidence and action |
| --- | --- |
| Five membership references | Online payments 28225, 30792, 30855, 30918 and 30980 were cancelled QAR 0.00 placeholders. Each was paired with a refunded account credit payment in the original cleanup backup. The archived order IDs, customer, currency, credit amounts and returned credit uses matched. The correction preserved the cancelled payments and archived ten zero allocation rows and the stale pointers. The independent receipt check remains enabled. |
| 1,909 bookings | Recovered the approved 20% internal allocation from the two sides of each original receipt. Two bookings had more than one payment. The fee is the sum of the recorded platform amounts. |
| 288 bookings | Verified 285 retained deposits against the deposit and remaining balance receipts. The other three matched the exact deposit receipts and amounts approved on 11 November. Each keeps its fixed fee without an inferred percentage. |
| 11 price edits | These bookings are included in the groups above. The booking history confirms the change from the amount collected to the later booking price. The saved evidence links to the price edit. The correction used the original receipts and left the later prices alone. |
| 2,340 missing cancellation windows | The owner chose a 48-hour fallback for the preview copy. Each entry is labelled with the later decision and the venue time zone, Asia/Qatar. Only the preview workspace can use that fallback. Completed refund decisions remain unchanged. When a customer cancels a booking, the online deposit remains non-refundable. |
| Membership terms | Matched 24 missing rates against the original charge, payment, member and both recorded allocations. Restored 45 time zones from member access terms or the historical Asia/Qatar application default for the two test venues without a time zone override. These groups overlap. |
| Five refunded event joins | Events 161, 162, 218, 234 and 411 were already cancelled. Recovered the start time and time zone from the matching court reservation and the original 48-hour event rule. Kept the original fee and refund destination. |

### Controls and recovery

- The dry run applied the proposed rows to a private SQLite copy and verified rollback. Plan digest `83ab05068c095e4f9560c35e3021c524d952707365839b5ebb7481b59a232e77`. The write ran in a single transaction guarded by the Railway preview project, environment, database, import marker, exact plan and expected counts.
- Each changed record has an encrypted before-image and an after-image digest in `preview_reconciliation_audit` under `preview_recovery_2026_12_20`. The batch completion marker prevents repeat application. The temporary apply command was removed from startup after verification.
- For recovery, use an isolated copy. Check the batch marker and compare each current row with its after-image digest before restoring the recorded fields. Restore the archived zero allocations only with their placeholder references and matching cleanup history. Stop on intervening changes. Compare the original snapshot digests and run the receipt and wallet checks again. Keep the audit and all policy signatures.

### Verification

- Preview repair build `1ea21db0` ran on the admin service and marketplace. Build `bd5c5778` restored the previous startup script and added read-only checks of the fallback. The provider website uses the same API. The post-repair historical digest is `6f5712c461ddab26505b21b266cc89bb84df6304070402e8c442358771f5ffec`. The policy and signature digest remained `6bd6c090f8d15443730c8270ed67a71e13e8daef1eadce1eb58a93502e4df349`.
- All 2,358 fully paid online bookings passed the commission check. The customer deadline and label checks passed for 2,340 fallback bookings. All 70 paid membership collections and all five event payments in scope have the reviewed fields. The labels explain that the fallback was added later. It provides no evidence of original acceptance.
- All 16,506 receipt groups passed. The total fell by five because the retired placeholders no longer have empty splits. The 22,654 payments, 45 refunds, 50 credit records and 245 document records remained in place. Protected credit stayed at AUD 254.94 and pending refunds at AUD 0.00. The wallet, credit activity, credit categories and reserve differences were zero. No unverified refunds or unmatched returns remained.
- The 69 booking and 38 membership samples retained their recorded amounts and statuses. The public event sample, four signed document links, seven policy releases, two acceptance histories, provider fee schedule and all four Bookboll wallet amounts matched. All three customer cancellation estimates returned zero for online deposits. Two whole-event cancellations kept their respective QAR 20 credit and QAR 50 card returns and reversed host credits.
- Local regression testing covered 1,072 existing backend tests. Targeted reruns included six new regression tests. All 813 frontend tests and all three builds passed. Chrome checked both storefronts and the admin screens at desktop and mobile sizes in both themes. The account sample had no matching fallback row, so a browser-only flag on a 48-hour estimate exercised the new notice. The fixed-light QA brand used a local dark background override. Some public requests timed out during the final admin restart. The affected checks were repeated after the service became healthy. Slot holds were intercepted and the checks submitted no cancellations or payments.
- The receipt allocation release check now passes. The preview environment still has 24 unmet production checks out of 29, including release evidence, backup and processor requirements. Production remains on hold.
