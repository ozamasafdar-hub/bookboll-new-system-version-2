# Bookboll admin improvements

**Planning baseline · 19 December 2026 · Railway preview**

**Roadmap** — Refer to this plan by name because earlier wallet and notification projects have their own batch numbers.

**Current policy language decision · 20 December 2026** — Bookboll customer terms, provider terms, privacy, topic titles and change summaries are English only. Keep the policy text left-to-right and exclude it from automatic translation. The surrounding app and acceptance controls follow the site language. Record English for new acceptances. Preserve prior versions and agreement history. This decision supersedes the bilingual publishing plan and earlier test notes.

**Published on preview · 20 December 2026** — Version 1 of customer terms, provider terms and privacy is live in the main Railway preview workspace. Customer and authorised owner acceptance passed on desktop and mobile in both themes. Privacy did not trigger an agreement. See the [publication and verification record](ADMIN_RELEASE_CHECKS.md). Earlier unpublished status notes below describe pre-release checks. Production was untouched.

| Batch | Work | Status |
|---|---|---|
| 1 | Wallet summaries and adjustment records | Verified on Railway preview at `429d17cb` |
| 2 | Payout bank drawer for both wallets | Verified on Railway preview at `42b4ea77` |
| 3 | Platform staff alerts and action queues | Verified on Railway preview at `6f2be3c7` |
| 4 | Shared export controls and Bookings | Verified on Railway preview at `9140320d` |
| 5 | Member register and Payments exports | Verified on Railway preview at `32875c99` |
| 6 | Platform policy editor | Verified on Railway preview at `7d0a28d8` |
| 7 | Versioned agreements at sign-in | Verified on Railway preview at `a57f0305` |
| 8 | Complete preview checks and release evidence | [Corrections verified on preview](ADMIN_RELEASE_CHECKS.md) |

## Batch 1 results · 19 December 2026

Railway preview deployed `429d17cb0a6005f90d71341e7fd5ec4a369bd1a3`. Production was untouched.

- The [provider wallet](https://bookboll-admin-preview.up.railway.app/payment-setup?payouts=1&business=25&wallet=2) shows four matching cards, the next request date and any bank requirement. Open **Payout calculation → View cleared entries** for the cleared ledger. The duplicate period strip is gone.
- In [Bookboll balance](https://bookboll-admin-preview.up.railway.app/bookboll-balance), **Transactions → Adjusted payments** opens individual records. The normal statement still groups each checkout. The share reversed is already reflected in the net share. Adding the two figures as separate deductions would count it twice.
- The preview API returned 43 individual payments, 36 grouped rows and AUD 153.81 of reversed Bookboll share in both views. The difference was AUD 0.00. All nine open debt records were credit refund advances totaling AUD 41.90. Outstanding offline fees and missing Stripe evidence both counted zero.
- The two membership payments without a refund label had recorded processor dispute status `lost`. The Bookboll share reversed was AUD 4.17 for #24188 and AUD 41.66 for #24199. Verify the recorded status per payment when investigating future records. These amounts represent Bookboll’s share of each reversal.
- Local verification passed 484 admin tests, 397 wallet and accounting tests and 106 membership tests. The admin build passed. The zero-fee booking and membership checks used an isolated test database. No new financial transactions were submitted to preview for this display change.
- Chrome checks on preview covered the Bookboll balance, the administrator’s provider wallet and a provider account at 1474 and 390 pixels in light and dark themes. Payment search, individual details, pagination, reason filters, CSV export, recovery drawers, cleared and pending entries and payout history links passed. Existing balances and payout rules were left in place.

## Batch 2 results · 19 December 2026

Railway preview deployed `42b4ea77e2d8172eb542f57e55c0f042bc9f0750`.

- [Provider wallets](https://bookboll-admin-preview.up.railway.app/payment-setup) and [Bookboll balance](https://bookboll-admin-preview.up.railway.app/bookboll-balance) now use a shared side drawer. It opens full screen on phones. Country selection controls which fields appear. Review masks the account number and requires confirmation before saving.
- Chrome checks passed for both wallets at 1474 × 1050 and 390 × 844 in light and dark themes. Checks covered Australian and Qatari fields, clearing incompatible details on country change, Back, cancellation, keyboard focus, visible actions and horizontal overflow.
- Bookboll linked a QA recipient from the Wise sandbox, showed it as already linked, added a second test account and changed the default on mobile. Cancelling removal preserved both accounts. Removing the two temporary links restored the original empty list, default and balances. No Wise recipient was deleted and no transfer was initiated.
- Preview rejected an invalid provider BSB and an unconfirmed update. The empty provider account used a simulated successful response to avoid leaving a bank behind. A separate QA provider owner re-saved the existing test bank on mobile through the real preview API. One save was submitted. The destination, automatic request setting and balances stayed unchanged. The save updates the audit trail.
- Provider accounts could not access the company Wise directory. Staff, viewer and support sessions could not change bank details. Browser tests simulated a timeout, empty directory and unavailable route, then retried against the sandbox. The admin build, 489 admin tests and 397 backend tests passed. Production was untouched.

## Batch 3 results · 19 December 2026

Railway preview deployed `6f2be3c7b4c8af340cc884fb9fd3e105b12d3b3b`.

- **Where to look** — Open the bell → [Needs attention](https://bookboll-admin-preview.up.railway.app/notifications?tab=operations) for outstanding reviews. Expand a group and choose **Review** to open that submission or payout. The list refreshes every 30 seconds while visible, on returning to the tab and on demand. Reading a notification leaves the work open.
- **Who sees what** — Reviewers need the listing approval permission. Their assignments limit the venues, listings and programs they can see. Only global reviewers see business applications. The company payout queue stays with active global Super Admins with wallet access. No new approval permissions were granted. Personal inbox settings retain the previous combined preference when first split.
- **How to route alerts** — Open [My alerts](https://bookboll-admin-preview.up.railway.app/notifications) to choose signup, venue, listing and program alerts. Under **Defaults → Platform team**, Super Admins allow optional email by category. Email requires a verified address, a matching inbox preference and a personal opt-in. Dispatch rechecks access and submission state. Required payout alerts and one inbox reminder per UTC day for open reviews aged 48 hours or more are locked.
- **Preview reconciliation** — 15 business applications, 5 venues, 6 listings and 2 programs matched the 28 records in Approvals. Payouts #7 and #8 were processing. [Payout #9](https://bookboll-admin-preview.up.railway.app/payment-setup?payouts=1&business=42&wallet=15&reviewPayout=9) required transfer review. No request awaited initial approval. All 29 open actions were over 48 hours old at verification. A transfer uses its status history for age, falling back to submission or creation time when necessary. A Wise sync alone cannot restart the clock.
- **Test evidence** — The admin build, 489 frontend tests and 126 backend tests passed. [PlatformActionsTest](../bookboll-BACKEND/tests/Feature/PlatformActionsTest.php) covers duplicate prevention, preference migration, scope changes, revocation, escalation and payout transitions. [Preview rehearsal](../bookboll-BACKEND/app/Console/Commands/VerifyNotificationDelivery.php) uses rollback fixtures for applications, listings and payouts. The Railway rollback checks passed. External email delivery was disabled on preview.
- **Browser checks** — Chrome at 1474 × 1050 and 390 × 844 in light and dark themes verified My alerts, Defaults → Platform team, the bell count, the expanded action list, all 29 link destinations and refresh. Opening one representative record per populated group in each layout passed 20 detail checks. Arabic Operations and Platform team layouts passed at 320 and 1474 pixels in both themes. Controlled responses tested an unavailable queue, an empty queue and a new payout awaiting approval. Enter and Space expanded and collapsed the review group. The source refresh returned to the real queue.
- **Access and safety** — Preview denied queue access to the provider owner, restricted staff, a platform account without review permissions, support mode and the customer. Invalid or stale shared settings updates were rejected. The scope reassignment and permission removal checks ran in the isolated local database. Bookboll totals remained unchanged. No existing application was decided and no transfer was submitted. Production was untouched.

## Batch 4 results · 19 December 2026

Railway preview deployed `9140320da6e3390d4db1e2cdac1e0f2d93d38f85`.

- Open [Bookings](https://bookboll-admin-preview.up.railway.app/bookings) and choose **Export**. Current filters include all matching pages. **Selected rows** lets staff pick bookings on the current page. Changing these controls leaves the table unchanged. Contact details are optional. Only column keys are remembered locally, scoped by account, business, role and report.
- The [shared drawer](../bookboll-new-system/admin/src/components/ReportDrawer.vue) receives an authorised field list, count, defaults and masked sample. The [booking report](../bookboll-BACKEND/app/Services/BookingReport.php) uses the dashboard query. Resource and add-on quantities stay in one row per booking. **Booked by** uses recorded evidence, with **Unknown** for missing roles. Payer account IDs are separate. Dates and creation times use venue time, falling back to the application time zone. Amounts are in the recorded currency.
- [ReportController](../bookboll-BACKEND/app/Http/Controllers/ReportController.php) checks scope and plan on each step. Files up to 500 records use a direct download after preparation. Larger exports run in batches of 500 while the drawer stays open. The single-use ticket and encrypted cache entries expire after 15 minutes. Closing the drawer stops further batches. A fresh download requires current access and matching records. The audit log records the requester, time, scope, format, columns and count. The existing workbook endpoint directs large requests to the drawer.
- **Local checks** — The admin build, 493 frontend tests and 17 backend tests with 203 assertions passed. [BookingExportTest](../bookboll-BACKEND/tests/Feature/BookingExportTest.php) covers spreadsheet text safety, Arabic and accented text, numeric Excel cells, multiple resources, tenant isolation, transfers, expired plans, stale tickets, legacy endpoints and revoked access. The isolated local database was removed after shutdown.
- **Wallet references** — For a global platform administrator with wallet permission, the Bookboll balance ID identifies the recorded account. The transaction reference identifies either a projected receipt or a ledger entry. The numeric entry ID stays blank for projected receipts. The booking attached to a credit-use entry takes priority over the original funding payment. Otherwise an entry could appear under the wrong booking.
- **Browser checks** — Chrome at 1474 × 1050 and 390 × 844 in both themes covered all scopes, field search, group selection, restore defaults, masked preview, remembered fields, closing with Escape, CSV, XLSX and the Free provider upgrade prompt. Arabic right-to-left checks covered 320 and 1474 pixels. Export file headers use English. Empty filters that match no records disable downloading. The API denied forged fields, unavailable selections, stale counts, duplicate columns, incomplete downloads, replayed tickets and unauthorised accounts.
- **Preview comparison** — The 34 filtered bookings for business 25 matched the dashboard in order, references, currency and totals. Each workbook contained the two selected IDs. Across 125 December records, 53 had provider wallet entries and 62 had recorded Bookboll wallet references. Of those 62, 24 also had numeric treasury entry IDs. A larger export returned 4,097 distinct bookings in nine batches including a retry. The preview accounts used for provider checks were on the Free plan. Successful Premium exports and expiry were exercised in the isolated database. No account plans or financial records were changed for these checks. Production was untouched.

## Batch 5 results · 19 December 2026

Railway preview deployed `32875c99a4f7d695a52ca9eb0b9f99034d1ec4a1`. Production was untouched.

- Open [Member register](https://bookboll-admin-preview.up.railway.app/subscriptions) or [Payments](https://bookboll-admin-preview.up.railway.app/payments) and choose **Export**. The shared drawer starts with the current filters across all pages. Staff can select all accessible records or choose rows from the current page. Detail layouts use the full filtered or accessible set. Search fields, select groups, restore defaults and download CSV or Excel. Field preferences are separate for each role, business and layout. File headings use English.
- The member summary has 29 selectable fields for a fully authorised account. Collections use one non-voided receipt per row with the member, period and charge reference. The summary subtracts reversals when calculating the amount paid. The collection report keeps collections and reversals in separate columns.
- Payments offers 67 fields for a fully authorised account. The payment reference links each checkout to separate allocation and refund reports. Sum monetary columns within a currency. A sale paid in multiple instalments or with multiple methods can have several receipts. The original price and discounts are labelled per sale and should be counted once per sale. Exchange adjustments and additional refund fees use settlement currency. Wallet account IDs and ledger entry IDs have separate fields.
- The server checks export rights, the provider plan, business and location access, customer fields and financial permissions. Only permitted global platform roles can export internal allocations and Bookboll balance references. The shared download workflow checks the visible record set before releasing the file. Large reports use encrypted temporary pages of up to 500 rows and expire after 15 minutes. The payment cache reuses column names and avoids decoding a second copy of the history on its first load.
- **Local tests** — 495 admin tests, the admin build and 66 backend tests passed. Local fixtures covered a Premium provider, downgrade, split card and credit payments, partial refund tax, repeated batches and multi-booking checkouts. The isolated test database was removed. The available provider account on preview was on the Free plan and the preview register had no account-credit tender rows. No plans or financial records were changed for verification.
- **Preview checks** — Chrome at 1474 × 1050 and 390 × 844 in light and dark mode covered both drawers, layout changes, field search, restoring defaults, remembered preferences, CSV across pages and Excel for two selected rows. The Free provider received the Premium prompt on both pages. Arabic field search and right-to-left layout passed at 320 and 1474 pixels. Raw filter values may appear in English. Free, restricted team and customer accounts could not export. The server rejected forged fields, stale counts, duplicate columns, out-of-scope IDs and reused tickets.
- **Reconciliation** — The full export after deployment contained 22,493 unique payment references in 45 batches. The December filter returned 206 payments including 12 split bookings. All payment totals matched their 389 allocations by reference and currency. Both exchange adjustments matched payment cost details and had provider wallet links. The refund report returned 52 rows including 9 partial portions. Twelve sampled refund breakdowns matched the payment drawer. The register contained 106 enrolments. All 76 collections reconciled to 53 members with receipts, including 12 with multiple receipts. The filtered fee report returned 160 entries.

## Batch 6 results · 20 December 2026

Railway preview deployed `7d0a28d8646243e05a5bef033c9c6074a57e574e` for the editor and API. The shared reader shipped at `b9c47ee99b2785982bbcd3757498d1d9fb3169bd`. Production was untouched.

- Open [Settings → Platform policies](https://bookboll-admin-preview.up.railway.app/platform-policies). Super Admins can publish. A Platform Admin needs **Draft platform policies** to edit. Provider roles, platform staff and customers cannot edit policies. Each document has an independent private draft. A stale revision or changed checkout configuration blocks submission.
- Search 16 customer, 17 provider and 12 privacy topics. Edit English text, preview resolved values and compare with the last release. On the first release compare with the original using **View live page**. Save a change summary. Review the terms and checkout rules and confirm the audience and surfaces. Publish immediately or schedule using local time. The API stores UTC and immutable snapshots with the editor, publisher and change summary. A scheduled version locks editing until it takes effect.
- Existing pages remain in place until the first release. The English starting drafts need review, particularly for payout schedules, refund choices, provider loyalty and invitations. Review all English topics and change summaries before publication. No general release or sign-in prompt was issued.
- [Customer terms](https://bookboll-marketplace-preview.up.railway.app/terms), [provider terms](https://bookboll-business-preview.up.railway.app/terms) and [privacy](https://bookboll-marketplace-preview.up.railway.app/privacy-policy) use a common public reader. Existing checkout links retain topic anchors. The reader refreshes on return to the tab, at a known effective time and once per minute to detect new releases. Historical links use `policyVersion`. Published text does not change financial logic.
- Local checks passed for the admin build, 495 frontend tests and 31 backend tests with 246 assertions. The backend suite includes the opt-in drafting permission, denied publication, immutable history, conflicts, language validation, rule changes, UTC scheduling and preview isolation.
- Railway preview browser tests used Chrome at 1474 and 390 pixels in light and dark mode. Arabic checks covered 320 pixels in dark mode and 1474 in light mode. Search, keyboard navigation, language switching, value insertion, saving, comparing, review, publishing and history passed without layout overflow or browser errors. Tested the shared reader in both languages on all three pages, including an open tab switching at the scheduled time, a previous version, customer terms in both themes and provider-branded terms on desktop and mobile.
- Six restricted accounts received denials for editor reads, saves and publishing. The provider dashboard also hid the editor. The separate drafting grant and support-session restrictions were checked locally through tests or code inspection. Preview releases used synthetic text in disposable namespaces. All rehearsal records were removed. Normal public pages retained their original wording. Available, under process, in transfer and statement totals were unchanged.

## Batch 7 results · 20 December 2026

Railway preview deployed `a57f03052b23740f64aa965cb2a017323071eb68`. Production was untouched.

- The customer prompt covers [marketplace accounts](https://bookboll-marketplace-preview.up.railway.app/account) and branded provider sites. Open **Account settings → Agreements** to review an accepted version or resume after choosing **Not now**. Acceptance is per customer account across sites. A separate provider acceptance belongs to the business resolved by the authenticated dashboard session. Open the [dashboard](https://bookboll-admin-preview.up.railway.app/bookings) account menu and choose **Agreements**. Only a verified business owner can sign. Staff see that an owner needs to act.
- Only effective customer and provider terms trigger a decision. Privacy notices and marketing permissions stay separate. The dialog shows the latest summary, earlier missed changes, the full version in English, and links for support or sign-out. Write the summary in English. The user can defer. New bookings, participation, membership purchases and protected business changes require the applicable version. Existing records, cancellation and refund routes remain accessible under their ordinary permissions.
- A protected request from an outdated session receives HTTP 428. The app requests the current version and asks for a manual retry after acceptance to avoid repeating a payment or other write. A stale decision receives HTTP 409 and refreshes the prompt. The database keeps the first decision for each subject and immutable release, including the signer, role, business if applicable, language, surface and UTC time. No previous purchases or marketing choices were changed.
- Both frontend builds passed, along with 495 admin and 295 marketplace tests. The focused backend suite passed 35 tests with 278 assertions. Preview checks used authenticated test accounts and private rehearsal versions. They covered three concurrent submissions, stale versions, skipped summaries, a privacy-only release, separate customer and business decisions, owner approval, staff restrictions and branded site acceptance carrying over to the marketplace.
- Chrome preview checks passed using both sign-in forms and fresh sessions after acceptance. For both customer and provider prompts the English matrix covered 390 and 1474 pixels in light and dark, and Arabic covered 320 pixels in dark and 1474 in light. Tested keyboard access, history, reading earlier versions, deferral, sign-out, a new version published while the prompt was open and first-visit location picker behavior. Final runs reported no layout overflow or page errors.
- All test releases and linked agreements were removed. Available, processing, in-transfer and statement totals were unchanged. No general terms were published. Before a general rollout, review the English text and approve the intended documents. No production deployment or approval is implied.

## Batch 8 results · 20 December 2026

See the [release checklist, deployment IDs, verification matrix and rollback guidance](ADMIN_RELEASE_CHECKS.md). The English-only policy update uses `569b915eb44d` on all three preview services.

- The [policy editor](https://bookboll-admin-preview.up.railway.app/platform-policies) has one English field per topic. The earlier bilingual tests below describe the original Batch 8 implementation.
- Verified desktop, mobile, narrow screens, light and dark themes, Arabic reading direction, touch and keyboard use. Fixed provider terms dark mode, language menu contrast and timestamps in Arabic.
- 795 frontend tests passed. All 3,302 backend cases passed across the full run and rerun of 17 affected suites. Test policy versions and associated agreements were removed. Wallet balances were unchanged.
- Corrected online event payments, host credit, explicit agreement and privacy wording in both languages, including the public pages shown before the first release. Reran 795 frontend and 82 focused backend tests. Verified the editor, public pages and isolated acceptance on preview. No general policy release or production change took place.

## Original investigation before Batch 1

- **Bookboll balance** counts individual payments where some of Bookboll’s share has been reversed. The statement groups payments from one checkout. On preview, 43 affected payment records appeared in 36 statement rows. Four rows combined multiple payments. This is a historical count, so the number alone gives no indication that staff action is needed.
- **Offline fee warning** uses a separate count of nine uncollected debt records. The query includes several debt types, including advances for credit refunds. The current commission policy sets the offline sale rate to zero. The banner cannot establish that any of those nine items are old fees. Verify each debt type before deciding its display.
- **Notifications** already has personal inbox switches for business signups and listing or program submissions. The Defaults tab covers customer and team messages. Payout requests use the bell for active, global Super Admins with wallet access. Other staff can miss the distinction between a message and an outstanding task.
- **Exports** on Bookings and Payments use fixed columns. Bookings already handles filtered or all results. The member register needs a matching action. Apply permissions to existing downloadable routes too.
- **Policies** currently include terms page content and live booking rules. An editor needs to preserve the connection between what a user accepts and what checkout actually enforces.

| Preview payment type | Fully refunded | Partially refunded | Reversed with no refund label | Total |
|---|---:|---:|---:|---:|
| Booking | 19 | 9 | 0 | 28 |
| Membership | 5 | 3 | 2 | 10 |
| Event | 5 | 0 | 0 | 5 |
| **Total** | **29** | **12** | **2** | **43** |

The two initially unlabelled reversals were resolved in the Batch 1 investigation above. The preview figures are a reference point and will change with activity.

## Batch 1 · Clear wallet summaries

Comments 5, 6 and 10

- Use the Bookboll balance layout for the provider’s **Available for payout**, **Under process**, **In transfer** and **Owed to Bookboll** cards. Use consistent icons, spacing and action links. Show the next scheduled request date and any bank setup requirement in the first card. Make clear that a request date is separate from a bank deposit date.
- Remove the repeated payout period strip. Keep cleared entries accessible from the payout calculation and frequency, period dates and transitions under Payout schedule. Preserve the twice-monthly rules.
- Replace the generic warning with a quiet **Adjusted payments (43)** link to the exact underlying payment records, searchable by ID and filterable by reason, status and date. Show customer refund, effect on Bookboll’s share and related checkout separately. Make it easy to open the matching statement entry.
- Classify debt by source and remaining amount. Show advances under recoveries. Keep historical fee records traceable in details. Reserve warnings for action, with a reason and a direct route to resolve it.

**Pass when** the list count and affected amounts reconcile to the same snapshot. Verify the two unlabelled reversals and all nine debt sources. Confirm a fresh offline booking and membership incur zero system fee, a credit advance triggers no offline warning, and balances, payout dates and reserves are unchanged.

## Batch 2 · One payout bank drawer

Comments 7–9

- Replace the centred dialogs with one shared side drawer for provider and Bookboll wallets. Use full width on phones, a fixed title and actions, a scrollable form, clear Back and Close controls, and keyboard focus restoration.
- **Choose destination** — Show the wallet and environment. Offer **Use saved Wise recipient** only for an eligible Bookboll account. Offer **Add bank account** to permitted users. Never expose the company Wise directory to a provider.
- **Bank details** — Country first, then currency and route, account holder and only the fields required for that route. Use short inline errors, helpful icons and masked identifiers. Keep entered values when stepping back safely. Revalidate dependent fields after a country change.
- **Review and save** — Confirm the masked destination, warn about duplicate or already linked recipients, show the default account clearly and prevent duplicate saves. Saving a bank must never initiate a transfer.

**Pass when** Wise sandbox linking, empty directory, duplicate, unsupported route, validation, timeout, retry, cancellation and default selection work. Verify provider owner, restricted staff, support session and platform access separately.

## Batch 3 · Actionable platform alerts

Comments 11 and 12

- Add **Needs attention** to the bell and Notifications → Operations. Show counts, age, business and **Review** links for new businesses awaiting checks, listing and program submissions, pending payout approvals and transfer exceptions. Separate new signup notices from businesses that actually need a decision.
- Add **Platform team** under Defaults for routing. In My alerts show **New business signups**, **Listings awaiting approval**, **Programs awaiting approval** and **Payout requests** with channel choices where permitted. Show mandatory alerts as locked and explain who can act.
- Reuse the existing notification delivery and retry system. Route by capability and country or business scope. Keep payout approval rights unchanged. Staff may see only the queues they are authorised to view. Recheck access on opening a link and on action.
- Generate one alert per submission or request revision. Keep the task open after a message is read. Resolve it on decision, withdrawal or completion. Surface overdue tasks once per escalation window and handle resubmissions cleanly.

**Pass when** a new record opens the correct queue, repeated events do not duplicate alerts, an action clears stale counts for other users and a removed permission hides the record. Compare totals with source queues. Follow the [notification roadmap](NOTIFICATIONS_PLAN.md) and keep customer reviews paused.

## Batch 4 · Export controls and Bookings

Comment 1 and the shared foundation for 2 and 3

- Use the same prominent blue **Export** button and drawer on all three pages. Start with **Current filters** and show filter chips and the matching count across all pages. Offer **All accessible records** and **Selected rows** when applicable. Changing export scope leaves page filters intact.
- Offer a search box, grouped checkboxes, **Select group**, **Clear**, **Restore defaults**, selected count and a small masked preview. Start with a compact set and keep contact details optional. Offer CSV first and XLSX for workbooks. Remember field choices per user, business, role and report without storing exported rows.
- Enforce Premium for providers plus the relevant export permission. Authorised platform accounts use role and data scope. Apply these checks on the server to field lists, counts, previews, existing endpoints, generation and downloads. Reject forbidden columns even in manually submitted requests. Never send Bookboll balance IDs or private platform figures to providers.
- Stream small files. Queue large exports with a short-lived private download, recheck access, expire files and audit requester, scope, columns, time and row count. Protect spreadsheet cells from formula execution and preserve reference numbers, accents and Arabic.
- Bookings use **one row per booking**. Offer booking and payment references, customer contact, business, venue, listing, resources, add-ons, creator role and creation channel, booking and payment status, service start and end, creation date and time, timezone, price, discount type and amount, promo code, loyalty, tax, total paid, payment method, refunds, currency, provider wallet and entry IDs. Separate the creator from the person who paid. Mark unknown historical creators as unknown.

**Pass when** filtered totals match the page across pagination, multiple resources never multiply booking amounts, and forged requests, expired plans, cross-business access and revoked download rights are blocked.

## Batch 5 · Member register and Payments exports

Comments 2 and 3

| Export | Default row | Additional selectable fields |
|---|---|---|
| Member register | One enrolment | Member and membership IDs, customer details, plan, venue, start, expiry, renewal, pause, status, attendance allowance and usage, amount paid, outstanding balance, discounts, payment references, collection method, creator and created time |
| Payments | One checkout payment | Payment and gateway references, related booking, membership or event IDs, customer, seller, creator, channel, record and service dates and times, resources, add-ons, status, method, discounts and codes, loyalty, tax, card and credit portions, amount paid, refunded to card, remaining refund credit, total refunded, provider share, commission, gateway cost, fee payer, exchange adjustment, settlement currency and permitted wallet references |

- Put the register button beside Refresh. Show a clear Premium explanation for providers who lack the plan. Reuse the shared scope and column picker.
- Distinguish wallet ID from ledger entry ID. Keep internal platform allocations and Bookboll wallet references restricted to permitted platform users. Show providers their own share and applicable costs only.
- Offer linked detail rows separately for payments split across bookings, instalments, renewals and partial refunds. Retain the parent reference. Keep checkout totals and allocation subtotals separate. Group totals by currency and label timestamps with their timezone.

**Pass when** a multi-booking checkout, mixed card and credit payment, renewal, partial refund and exchange adjustment reconcile to payment details and wallet entries without duplicating any total. Verify platform, Premium, basic plan and restricted team accounts.

## Batch 6 · Platform policy editor

Comment 4, publishing

- Add **Settings → Platform policies** for authorised platform users. Keep **Customer terms**, **Provider terms** and **Privacy** separately versioned. Add topic navigation, search, draft, English previews, comparison with the published text, change summary, effective time, review and publish history.
- Proposed permissions give designated Platform Admins drafting rights and Super Admins final publishing rights. Require confirmation of affected audiences and surfaces. Keep every published version immutable. Correct a mistake with a new release. Have the actual policy wording reviewed before publication.
- Customer sections cover bookings, confirmation, cancellations, deadlines, deposits, non-refundable cases, refunds, credit, loyalty, memberships, recurring payments, hosting, invitations, joining events, account access, data and support.
- Provider sections cover listing accuracy, service delivery, platform and gateway fees, taxes, payout schedules and holds, cancellations, refunds, disputes, customer data and communication. Require providers to identify who cancelled, give the accurate reason and next steps, and avoid falsely attributing their own decisions to Bookboll.
- Populate monetary rules and time limits from the same configuration as checkout. Snapshot the resolved text for each published release. Flag discrepancies and require review when operational rules change. Editing a paragraph cannot change charges, refund eligibility or payout logic.
- Keep business-specific terms clearly labelled beside the Bookboll rules. Use a common published source for marketplace pages, provider websites, checkout links and dashboards.

**Pass when** draft edits stay private, scheduled publication appears at the same effective time on every surface, stale caches refresh and previous versions remain readable. Verify identical English policy content under English and Arabic site settings.

## Batch 7 · Acceptance on the next login

Comment 4, agreements

- At the next sign-in after a published update, present the applicable version with **What changed**, a full text link and **Accept and continue**. For existing sessions check again before the next protected action. Avoid bulk emails and prompts for dormant users.
- Prompt once per applicable published agreement version. A customer who accepted on a provider site should see the same acceptance on the marketplace. Handle dual-role accounts separately. Record provider acceptance against the business by an authorised representative. Staff without signing rights should see who needs to act.
- Keep privacy notices separate from contractual acceptance and optional marketing consent. Allow reading terms, signing out, contacting support and accessing existing records and refund routes if acceptance is deferred.
- Enforce current versions on the server. Record account, business where relevant, role, version, locale, accepted time, surface and exact text reference. Make duplicate submissions harmless. Show agreement history. Never backdate acceptance or silently change the rules attached to earlier purchases.

**Pass when** repeat login, another device, multiple businesses, a new published version, concurrent acceptance, decline, a stale page and a user returning after several releases behave correctly. An unrelated audience update must not cause a prompt.

## Batch 8 · Preview sign-off

All comments

- Test each batch on Railway preview before starting the next dependent batch. Finish with full desktop and mobile checks in light and dark themes, English and Arabic, including right-to-left layouts, keyboard use, focus, touch controls and narrow screens.
- Cover Super Admin, scoped Platform Admin, platform staff, provider owner, manager, restricted staff, basic and Premium plans, support session and customer. Exercise denied API requests as well as hidden controls.
- Use sandbox accounts and isolated policy audiences for tests. Do not prompt unrelated preview users or send external messages. Compare wallet totals before and after. Remove only the test data created for this work.
- Record the preview revision, test results, unresolved issues and evidence links under each batch. Keep production unchanged pending separate release approval.

## Implementation starting points

- Wallet — `BookbollBalance.vue`, `ProviderWalletOverview.vue`, `BusinessWallet.vue`, `CompanyPayoutBanks.vue`, `PayoutRecipient.vue`, `BookbollBalanceController.php`, `BookbollWallet.php` and `CommissionPolicy.php`.
- Alerts — `PlatformActions.php`, `PlatformActions.vue`, `Notifications.vue`, `NotificationCenterController.php`, `NotificationFeedService.php` and `PayoutNotifications.php`.
- Exports — `Bookings.vue`, `lib/bookings.js`, `Payments.vue`, the member register and existing server export routes.
- Policies — `Terms.vue`, `Privacy.vue`, `AuthGate.vue`, shared booking policies, provider site layouts, dashboard authentication and checkout.
