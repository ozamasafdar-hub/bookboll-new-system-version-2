# Provider setup, calendar and Stripe connections — 13 November 2026

## Business onboarding

Team → Add business uses Business / Team access / Review. Creation makes one active, Free business and a branded website draft by default. Publishing is an explicit choice. No synthetic owner or shared password is created. Creation is idempotent.

Invite the owner first, then invite staff. Invitations accept only provider roles, enforce business/country scope and reject a second owner. Existing accounts use the audited assignment preview/commit flow, which strips platform privileges. A new invite gets a random inaccessible password; the email points to the existing Forgot password / verified email code flow. Preview never sends mail. Delivery failures are reported without creating duplicate users.

The business ID is the website/catalog boundary. Ownerless sites must not fall through to the marketplace catalog; legacy owner IDs are a fallback only for venues with no business ID. Ownership assignment must preserve that boundary. Owners can manage their brand; managers reach only their business's venues/bookings. There is no permission to make invited provider staff into platform staff.

## Calendar

Busy venue columns expand to maintain 184px per simultaneous booking. Each booking remains individually clickable; no striped aggregate blocks. Cards show customer, listing and time. Missing customer data is explicitly labelled. Overnight bookings add a day to their end time and extend the grid; clicking after midnight sets the next date. Customer names come from the dashboard booking serializer's eager-loaded user.

Calendar, booking details, table status filters and activity charts use the same paid-deposit confirmation rule as customer bookings. An old pending booking with a paid deposit is displayed as confirmed while its remaining payment stays pending. `recorded_booking_status` preserves the historical value; reading reports does not rewrite bookings or receipts. Refunded deposits do not confirm a booking, and cancelled/completed bookings keep their terminal status.

Calendar layout regression checks: closed bands, hover bands and hour lines must be absolutely positioned inside the time body. Special-day notices use a zero-height wrapper, and venue headers/time-gutter corners share one height; neither may shift a column's time origin. The initial scroll follows the first daytime booking among selected venues after data loads (or the earliest booking when there are only early bookings). An explicit early-booking count links to pre-dawn records, and Go to time keeps the full 24-hour schedule reachable. Stale date responses are ignored.

Before releasing calendar changes, inspect all venues together and a busy single venue in the browser: verify hour lines align with booking start/end times, closed shading stays behind bookings, customer/court/time labels are readable, and an 11pm–1am booking spans two hours into the next-day grid. Check 15/30/60-minute views, horizontal/vertical scrolling and week/month switching. Helper tests alone do not verify CSS positioning.

## Online wallet and release verification

Use Payments for customer records and Online wallet for provider balances in Stripe's settlement currency. Full online bookings credit the provider after the saved Bookboll fee and Stripe's actual processing cost. For deposit and arrival bookings Bookboll receives the deposit and covers processing. External staff-created bookings use the saved offline fee.

Membership sales on the marketplace, provider website and dashboard links carry 10% plus Stripe's actual fee. Staff-recorded offline membership collections incur 4% once per collection. A free trial creates a member record without a charge.

1. Verify Stripe test-mode payments on both storefronts and a dashboard QR link. Match the charge, currency, processing fee and net wallet movement. Replay the webhook and verify balances once.
2. Check provider-requested and platform refunds, offline fee conversion and voids, and booking and member detail links under each role.
3. Reconcile the 14-day hold, the estimated month-end balance and the reserved payout. Verify Wise approval, processing, cancellation, return and receipt in sandbox with a bank-details snapshot.
4. Run `php artisan payments:release-check --scope=refunds`. Attach signed release evidence for `membership_management`, `provider_wallet_settlement` and `wallet_payout_reconciliation` alongside the existing release requirements. Keep live transfers disabled during testing.
