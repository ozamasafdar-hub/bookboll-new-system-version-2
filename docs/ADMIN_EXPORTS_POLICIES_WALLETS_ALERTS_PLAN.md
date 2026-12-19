# Bookboll admin improvements

**Planning baseline · 19 December 2026 · Railway preview**

**Roadmap** — Refer to this plan by name because earlier wallet and notification projects have their own batch numbers.

| Batch | Work | Status |
|---|---|---|
| 1 | Wallet summaries and adjustment records | Implementation and preview verification in progress |
| 2 | Payout bank drawer for both wallets | Planned |
| 3 | Platform staff alerts and action queues | Planned |
| 4 | Shared export controls and Bookings | Planned |
| 5 | Member register and Payments exports | Planned |
| 6 | Platform policy editor | Planned |
| 7 | Versioned agreements at sign-in | Planned |
| 8 | Complete preview checks and release evidence | Planned |

## What preview shows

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

Membership payments #24188 and #24199 show a reversal without a refund status. Verify the underlying processor records per allocation before labelling either as a lost dispute. The preview figures are a reference point and will change with activity.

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

- Add **Settings → Platform policies** for authorised platform users. Keep **Customer terms**, **Provider terms** and **Privacy** separately versioned. Add topic navigation, search, draft, English and Arabic previews, comparison with the published text, change summary, effective time, review and publish history.
- Proposed permissions give designated Platform Admins drafting rights and Super Admins final publishing rights. Require confirmation of affected audiences and surfaces. Keep every published version immutable. Correct a mistake with a new release. Have the actual policy wording reviewed before publication.
- Customer sections cover bookings, confirmation, cancellations, deadlines, deposits, non-refundable cases, refunds, credit, loyalty, memberships, recurring payments, hosting, invitations, joining events, account access, data and support.
- Provider sections cover listing accuracy, service delivery, platform and gateway fees, taxes, payout schedules and holds, cancellations, refunds, disputes, customer data and communication. Require providers to identify who cancelled, give the accurate reason and next steps, and avoid falsely attributing their own decisions to Bookboll.
- Populate monetary rules and time limits from the same configuration as checkout. Snapshot the resolved text for each published release. Flag discrepancies and require review when operational rules change. Editing a paragraph cannot change charges, refund eligibility or payout logic.
- Keep business-specific terms clearly labelled beside the Bookboll rules. Use a common published source for marketplace pages, provider websites, checkout links and dashboards.

**Pass when** draft edits stay private, scheduled publication appears at the same effective time on every surface, stale caches refresh and previous versions remain readable. Verify English and Arabic parity.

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
- Alerts — `Notifications.vue`, `NotificationCenterController.php`, `NotificationFeedService.php` and `PayoutNotifications.php`.
- Exports — `Bookings.vue`, `lib/bookings.js`, `Payments.vue`, the member register and existing server export routes.
- Policies — `Terms.vue`, `Privacy.vue`, `AuthGate.vue`, shared booking policies, provider site layouts, dashboard authentication and checkout.
