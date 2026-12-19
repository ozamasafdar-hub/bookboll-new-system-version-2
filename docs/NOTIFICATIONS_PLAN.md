# Bookboll notification plan

19 December 2026 · Implementation roadmap · Preview baseline `1c2a7d71`

**Goal**  A customer knows what happened and what to do next. A provider can see who receives each message. Platform staff can identify and fix a missed delivery without repeating a payment, payout or refund.

## One place to manage notifications

Use **Settings → Notifications** at `/notifications`. Remove the duplicate editor in General. Redirect existing settings links and search results to the right tab. The bell opens the inbox and links to settings. Customers use **My Account → Notifications**.

| Who | What they see |
|---|---|
| Provider team member | **My alerts** for their own permitted dashboard alerts and optional email. A team member can edit their own preferences without permission to edit customer messages. |
| Business owner or authorised manager | **Customer messages** for service templates and reminder timing. **Team alerts** for routing by role, person and assigned venue, listing or program. **History** for permitted delivery records. |
| Platform | **My alerts**, **Defaults**, **Operations** and **Delivery history**. Set required messages, defaults, sender rules and exception routing. Apply existing country and permission limits. |
| Customer, including an event host | **Bookings**, **Memberships**, **Events**, **Wallet**, **Messages** and **Offers**. Show hosting options only to hosts. Offer preferences remain separate from service messages. |

The home view shows a search box, category icons and one short line per message. Open a row to see recipients, trigger, timing, channel, preview, test and reset. Show inherited settings and overrides. A locked **Always sent** label explains essential notices. Show **Connect WhatsApp** only where available. Hide SMS until it works. Use accessible text labels alongside colour, full-width controls on phones, and one save action with a clear unsaved state.

Example rows

- **Booking reminder** · Customer · Email · 24 hours before · On
- **Payout sent** · Owner and authorised finance contacts · Email · Always sent
- **Renewal payment failed** · Member · Email and inbox · Always sent

## Baseline before the rollout

- [ProviderNotifications](../bookboll-BACKEND/app/Support/ProviderNotifications.php) and [General settings](../bookboll-new-system/admin/src/pages/Settings.vue) contain personal preferences. The four provider switches cover new bookings, cancellations, payments and memberships. [AdminAlerts](../bookboll-BACKEND/app/Support/AdminAlerts.php) checks them per recipient.
- [Automated notifications](../bookboll-new-system/admin/src/pages/Notifications.vue) uses [platform defaults and business overrides](../bookboll-BACKEND/app/Services/NotificationTemplateService.php). Its [template catalogue](../bookboll-new-system/admin/src/lib/notificationTemplates.js) lists six types, including review requests. [The dashboard sender](../bookboll-new-system/admin/src/customer/notificationDispatch.js) resolves the owner for provider delivery. SMS has no live transport. A saved template alone does not establish delivery.
- Booking notices exist on the server and in dashboard actions. [The older reminder sweep](../bookboll-BACKEND/app/Services/NotificationSweepService.php) expects a dashboard caller. No active call to its browser runner was found in the inspected source. [The scheduled booking command](../bookboll-BACKEND/app/Console/Commands/SendBookingReminders.php) currently issues comeback offers. Validate actual delivery per trigger before migrating switches.
- Reuse [customer document snapshots](../bookboll-BACKEND/app/Services/CustomerDocuments.php), [provider payout reports](../bookboll-BACKEND/app/Services/ProviderWalletReport.php), the existing bells, hosted-event notifications and current wallet decisions.

## Batch 1 audit · 19 December 2026

**Status**  Batch 1 passed Railway preview verification on 19 December 2026 at `960ad2d6`. Batch 2 delivery changes are ready for preview verification. The two settings screens stay separate until Batch 3. Production is unchanged.

**Verification record**

- 477 dashboard tests passed and the build succeeded. 211 targeted backend tests passed with 2,102 assertions. Local fixtures verified a past visit, a future booking reminder, disabled transport validation and restoration of archived provider and platform templates.
- Railway preview passed 48 Chrome layout checks at 1474, 390 and 320 pixels in both themes. Platform admin checked the template editor, approvals and payout calculation overview. Provider checked the editor and personal preferences. A signed-in customer checked home, listing 177 and My bookings. No page errors or horizontal overflow were recorded. These are browser viewport checks.
- The eight signed-in review endpoint probes and the signed-out index returned 404. Home, listing search and listing details returned 200 without review fields. The platform and business templates and provider personal settings matched the baseline digest. A stale review acknowledgement was suppressed. Workspace guards blocked recipient-free email and WhatsApp probes with 409. External delivery was not tested.
- Batch 2 should also reconcile the platform General switches for new bookings, failed payments, signups and daily summaries. The dashboard saves them, but no corresponding backend reads were found outside settings metadata. Refresh dashboard tabs opened before this release so automated sends include event keys.

### Delivery inventory

This traces first-party code paths. A configured transport or existing database record alone cannot prove delivery to a recipient.

| Trigger and owner | Current path and recipients | Finding or follow-up |
|---|---|---|
| Provider and platform bell | BookingObserver, PaymentObserver and ClassSubscriptionObserver → AdminAlerts → AdminAlert database channel. NotificationFeedService shows the last 30 and counts unread alerts. ProviderNotifications applies the four personal switches. | Venue targeting, personal choices and mandatory notices need to survive the move. A bell alert and an email are different channels. |
| Booking created, changed or cancelled | BookingService, helpers and CustomerBookingCancellation use Laravel mail and database notifications. BookingService can also send venue push through OneSignal. BookingCreatedAdminNotification is queued. | NewBookingDrawer, BookingDetailModal and Bookings.vue can separately issue confirmation, change, receipt or cancellation through notificationDispatch. Trace shared booking IDs and revisions in Batch 2 to prevent duplicate emails. |
| Business automation | NotificationTemplateService reads platform settings and business overrides. The browser merges these with defaults. NotificationEmailController → MarketingMailService uses provider or platform mail. WhatsappController uses platform WhatsApp with a template fallback. | “Team” sends to the owner contact only. Missing phone numbers can skip delivery. SMS is a stub. Browser errors are swallowed. There is no common proof of delivery. |
| Reminder and review | NotificationSweepService and notificationSweep.js use notification_log. No active dashboard call to runNotificationSweep was found. Subscription sweep returns an empty list. | The editor offers 3 and 12 hour lead times but the sweep validates whole days. The sweep records a send without awaiting transport success. It has no dedicated review queue job. Suppress stale review items at scheduling, dispatch, transport and log boundaries. |
| Comeback offers | The minute schedule called send-booking-reminders issues first-visit offers. DeliverComebackOffer is a unique queued job with consent and per-channel state for email and WhatsApp. | This is a marketing offer. It does not send a pre-booking reminder. Preserve consent and avoid retrying uncertain sends. |
| Payments, refund receipts and memberships | AppServiceProvider and MembershipCollections → DocumentDelivery after commit for eligible payments, successful refund records and member receipts. Mail is attempted on application termination, subject to recipient and workspace guards. | Checkout and period receipts have overlap controls. Dashboard payment emails may overlap receipt mail. Preserve snapshot links and optional in-memory PDF generation. Renewal sync and link expiry do not establish that a reminder was sent. |
| Payout and wallet | WalletPayoutService sends legacy wallet alerts. The current business-wallet request schedule runs hourly and Wise sync runs every five minutes. Refund sync runs every minute. | No full provider payout email chain or customer choice reminder was found in these paths. Build against the current wallet state in Batches 4 and 6. |
| Games and invitations | CustomerGameService, GamePlayerLinks and EventJoinPaymentService → hosted-event mail and database notices to hosts or players. DeliverGameInvitation handles invitation delivery. Waitlist offers expire every minute. | Keep invite links private. Check for overlap between join and payment callbacks. No active import of the older dashboard eventNotify helper was identified. |
| Approvals and access | BusinessService, ListingDashboardService, ProgramSaveService and ApprovalsDashboardService route submissions and decisions through AdminAlerts. BusinessTeamInviteService, UserService, BookingClaimService and EmailVerificationService handle access email. | Preserve country and role routing. Account, approval, OTP and claim messages remain independent of customer reviews. |
| Chat, community and campaigns | ChatAlertService processes unread email and WhatsApp every minute. CommunityNotifier and CustomerMessageService target push through OneSignal. SendMarketingCampaign and SendNewsletter use separate queued pipelines. | Keep personal chat and campaign consent controls separate from service alerts. Exclude diagnostics and manual test sends from automatic delivery counts. |

### Pause and verification

- The server switch `CUSTOMER_REVIEWS_ENABLED` defaults to false. No review table, historical helpful vote, delivery log or saved review override is deleted. The public and account review routes are absent. Home and listing data omit ratings. The editor and sender require an explicit server capability. Generic settings cannot overwrite templates.
- Older untyped dashboard sends fail closed. Refresh existing dashboard tabs after deployment. No first-party customer star widgets, rating filters or review pages were found in the current marketplace or provider site source. Matchmaking skill ratings, site approvals and financial reviews are separate.
- Before deployment, the preview home data endpoint and public review index returned review fields. The test provider had 30 recent bell items covering payments and bookings and no due items. Compare a digest of saved non-review templates and personal preferences after deployment. Never commit message bodies, contact details or tokens.
- Check the platform and provider editor, expanded variables, ordinary reminders, approvals and payout screens, customer marketplace and old API links at desktop and phone widths in both themes. Use isolated test bookings for yesterday and tomorrow, stale payloads and saved overrides. Keep external transport blocked on preview.
- Reopening reviews requires a deliberate product decision. Before enabling the flag, check old template content, link destinations, route authentication and reminder cutoff. Rebuild configuration and route caches together and restart workers. Do not replay paused visits.

## Rollout

### Batch 1 — Inventory and pause customer reviews

Trace every real sender, template, preference, queue, scheduled task and recipient. Record which channels work and identify duplicate sends. Capture baseline settings and sample deliveries. Disable customer reviews behind a reversible switch. Remove review requests, templates, variables, scheduled and queued sends, ratings, public review links, review counts, filters and prompts. Disable public review access and submissions, including old direct links. Keep historical data and unrelated approval, payment and payout reviews.

**Pass when** a completed booking triggers no review message, a stale queued request is suppressed, and approval and payout workflows still work. Existing user choices remain intact.

### Batch 2 — Reliable delivery and permissions

Create a shared list of supported events and one server-side delivery path per event. Record each event when its business transaction commits. For each recipient and channel, use a unique key including the record, event, occurrence or revision, and recipient. Deduplicate dashboard actions, API calls, scheduled jobs and webhook retries. Retry temporary failures with limits. Handle uncertain delivery separately before resending. Do not replay old events when enabling the service.

Resolve scope before sending and again when a link is opened. Respect account, provider, venue, listing, program and country permissions. Restrict payout details to finance-authorised contacts. Never give a support session additional access. Keep security notices, financial facts and action links under Bookboll control. Providers can customise greetings, instructions, branding and optional reminder timing. Personal preferences can mute optional alerts. Marketing requires an eligible audience and channel consent.

**Pass when** duplicate and out-of-order events, failed jobs, disabled users and permission changes cause no duplicate or unauthorised delivery. A failed email never repeats a financial operation.


### Delivery changes in Batch 2

- [NotificationOutbox](../bookboll-BACKEND/app/Services/NotificationOutbox.php) records new booking confirmations, changes, cancellations and reminders, plus payment, refund and membership document delivery. No backfill. Receipt preparation can resume after a crash. Browser send and reminder sweep endpoints are retired. Existing in-app notices, event workflows and marketing jobs remain separate.
- [NotificationAudience](../bookboll-BACKEND/app/Services/NotificationAudience.php) checks current customer identity, provider ownership, account status, business access, scope and preferences again at dispatch. Provider email currently routes to the eligible owner. Team routing belongs in Batch 3. Wallet alerts require wallet access.
- Reminders use venue time and a lead of 3, 12, 24, 48 or 72 hours. New bookings inside the window receive a confirmation only. The worker checks the current booking before handoff. Required customer emails use Bookboll messages. Platform General no longer offers four switches without working senders. Existing values remain stored. Provider personal preferences are unchanged.
- Run `php artisan notifications:deliver` every minute. Railway preview uses a separate loop and suppresses outbound transport. Run `php artisan preview:verify-notifications` only in the isolated preview workspace. Its QA transaction rolls back.
- For a delivery problem, inspect the reference, state, reason, attempts and due time in `notification_deliveries`. Temporary rejections retry after 1, 5 and 30 minutes. After fixing a definite failure, run `php artisan notifications:deliver --retry-failed=ID` once and recheck the state. An interrupted send or ambiguous result becomes `uncertain`. Check sender evidence before taking action. The retry command refuses these rows. Never repeat a payment or refund to resend a message. Accepted means the sender took the message. Preview verifies routing without contacting a recipient.

### Batch 3 — Unified settings and inbox

Build the role-specific tabs above, redirect old links and preserve saved personal choices, provider templates and platform defaults. Default optional settings conservatively. Show the actual recipient list before saving a team rule. Add sample previews, test sends to a verified test recipient, reset to default, and an inbox with **Action needed**, **Unread** and **All**. Each notice links to the relevant record. Marking it read must leave any pending task open.

**Pass when** users can find their own alerts, identify who receives a booking and restore defaults on mobile. Test provider owner, manager, staff, viewer, platform staff, admins, restricted users and support mode.

### Batch 4 — Payouts and reports

| Trigger | Provider message and action |
|---|---|
| Eligible for the next scheduled request | Optional **Ready for payout** with cleared amount and request date. Respect the wallet schedule, minimum, pauses, holds and pending requests. If blocked, show one actionable reason instead. |
| Request created or under review | Inbox status with period and reference. Notify the platform approver. Escalate a hold or missing bank details to the right owner. |
| Bookboll approves the payout | Email **Payout approved** with amount, period, masked destination and **View payout report**. If approval and submission happen together, combine them. |
| Wise sends the transfer | Provide the transfer reference and receipt or tracking link when available. Verify native recipient emails with Wise sandbox and existing recipient records. If unavailable, send a Bookboll update based on the verified Wise status. Avoid two identical confirmations. |
| Cancelled, failed, bounced or returned | Explain the actual state, the next action and any amount still under review. Confirm a wallet restoration only after the matching ledger entry posts. Escalate discrepancies to platform finance. |

Use the saved payout snapshot and payout ID, including carry-forward, reservations, adjustments, fees and exact transaction references. Never substitute a monthly statement. Use **View report** for the full list, **PDF summary** for one page, **Detailed PDF** and **CSV** for the complete record. Allow an authorised finance recipient to opt into a generated PDF attachment. Mark reconstructed older reports clearly.

Wise distinguishes [sent, bounced and refunded transfers](https://docs.wise.com/guides/product/send-money/tracking/transfer-statuses). Sent does not prove a bank deposit. Check [Wise recipient email behaviour](https://wise.com/help/articles/2978030/i-entered-my-recipients-email-incorrectly) for the actual integration before promising a Wise email.

**Pass when** both payout periods, existing and new Wise recipients, delayed status changes, cancellation, a return and duplicate callbacks produce correct messages. Each report must reconcile to its own payout and no other business can open it.

### Batch 5 — Bookings, memberships and receipts

- **Bookings** cover requests, approval or decline, payment links and expiry, deposit and balance due, confirmation, rescheduling, venue changes, reminders, cancellation and receipts. Combine confirmation and receipt for a single successful checkout. Send a separate receipt for a later collection. Show paid and remaining amounts.
- **Memberships** cover enrolment, trial ending, renewal timing, automatic charges versus manual payment links, successful or failed payment, recovery, pause, cancellation and expiry. Cover provider and Bookboll memberships. State the next charge date or access end date.
- **Reminders** run on the server in the venue or membership timezone. Suggest 24 hours before bookings and three days before renewal. Allow provider timing where appropriate. Cancel stale reminders after payment, rescheduling or cancellation. Keep comeback offers in marketing.

**Pass when** marketplace, provider website and dashboard bookings all work with the dashboard closed. Test multiple bookings per checkout, offline collections, late payments, timezone boundaries and scheduled renewals.

### Batch 6 — Refunds and My Wallet

Use the current refund decision and original payer. Show **Choose your refund** only when a real choice exists. Link to the authenticated wallet. Include the eligible amount, any actual deadline and the applicable outcome. Handle partial refunds, credit accepted, card requested, sent, delayed, failed, recovered and reversed. Show the latest cumulative card refund, remaining credit and total refunded without double counting. Identify original checkout currency and use wallet currency separately for provider impact.

Distinguish credit from a customer payment, a restored credit purchase and host earnings. Never offer a card refund for host earnings, reused credit or credit already accepted under the current policy. Notify the provider only of their own effect. Send unresolved decisions and failed delivery to authorised platform staff. A notice must never create a refund entitlement.

**Pass when** Stripe sandbox retries, mixed tenders, repeated partial refunds, a failed card refund and a second click leave the correct choice, credit pool and wallet totals.

### Batch 7 — Events, invitations and requests

Cover private free invitations with automatic or manual approval, public paid joins, decisions, waitlists, spot offers, payment deadlines, confirmations, reminders, changes and cancellation. Keep private links out of public messages. Warn hosts when an action is required. Distinguish a player leaving from the whole event being cancelled. Apply the actual deposit and 48-hour rules from the booking system. Distinguish event-only cancellation from cancellation including the venue. Notify the host when earnings become available as booking credit.

Include business, venue and listing submissions, change requests, team invites, access changes and pending approvals. Use one clear action and a short reason. Keep chat preferences linked from the same settings area.

**Pass when** a host, invited player, paying player, waitlisted player and venue receive only their updates. Test logged-out invitation links, duplicate approvals, cancellations and deadlines.

### Batch 8 — Platform operations and rollout

Show delivery history for eligible staff with event, reference, recipient, channel, time, status and next action. Distinguish queued, accepted by sender, delivered when confirmed, suppressed, bounced and failed. Limit resend rights, mask contact details and log changes. Group routine alerts into an optional digest. Escalate failed payouts, refund delivery problems, reconciliation differences, overdue approvals and broken senders. Keep operational alerts separate from marketing.

**Pass when** preview tests cover desktop and mobile, light and dark, both English and Arabic layouts where supported, real test accounts and controlled email capture. Reconcile expected and actual messages. Verify every link, cross-business denial, retries, exports and storage growth. Enable one category at a time with a rollback switch. Production requires a separate decision.

## Document and storage rules

- Default to a short email with one secure link. Show the original transaction facts from an immutable snapshot, including tax and discounts, even after settings change.
- Require sign-in and current finance access for payout records. Use scoped customer links for receipts, with a recovery path for expired links. Preserve existing customer links.
- Generate PDFs on demand or in memory at send time. Queue document IDs, never PDF bytes. Store delivery status, template version, reference, timestamp and minimal evidence. Keep generated files and full message bodies out of routine logs. Preserve necessary historical evidence.
- Preview must use controlled recipients or a mail capture service. Verify external delivery only when the integration supplies evidence. No real payments, transfers or messages to customers.
