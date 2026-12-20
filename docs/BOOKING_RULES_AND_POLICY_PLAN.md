# Bookboll booking rules and policy plan

## Scope

Use this roadmap for work on booking rules, regional rates and provider exceptions. The [earlier admin plan](ADMIN_EXPORTS_POLICIES_WALLETS_ALERTS_PLAN.md) covers the original policy editor and acceptance rollout. Policies remain in English. Railway preview is the only release target for Batch 1.

## Batches

| Batch | Work | Completion check |
| --- | --- | --- |
| 1 | Audit published terms and correct misleading ownership, rates, deadlines and refund wording. Rename the Payments navigation item to Payment Records. | Rehearse publication, verify version 3 for both audiences and preserve earlier signatures. |
| 2 | Centralise the platform booking settings, checkout preview and explanation of who controls each rule. | Platform staff can preview the customer experience without saving. Providers can read the applicable rules. |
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

## Railway preview verification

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
