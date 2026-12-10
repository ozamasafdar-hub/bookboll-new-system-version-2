# Shared arrival-payment links — 10 December 2026

## Delivered workflow

- Successful staff-created pay-on-arrival bookings offer an optional sharing dialog. Providers choose which bookings to include, then one combined checkout or separate links. Nothing is sent automatically.
- The dialog shows the effective collection fee, copy/open controls, and a Not now action. Bookings remain confirmed with payment on arrival until checkout succeeds.
- Links open the Bookboll payment page. Walk-in customers must sign in or sign up before checkout; booking, payment and invoice ownership is assigned to the account. Existing claim-contact restrictions remain enforced.
- Existing Collect payment links and QR codes use the same flow. Merely creating a link does not prevent offline collection. Once checkout starts, its payment lock must be closed before collecting offline.
- Group settlement checks currency, amount, customer, current outstanding balance and session identity. It is atomic and replay-safe, with separate per-booking allocations under one gateway charge.
- Link and collection expiry use DATETIME, avoiding MySQL's implicit first-TIMESTAMP auto-update behavior that could expire offers when their status changed.

## Automated checks

- Fee/reporting baseline: 178 cases passed; the seven affected collection cases initially failed and were corrected, then rerun in the targeted suite below.
- Final shared-link, deposit, flexible-collection, stale-balance, authorization, rollback and replay checks: 13 passed / 303 assertions.
- Claim and payment-sync regression: 31 passed; one legacy dashboard claim fixture needed the current cash method and deferred-delivery response. Its corrected rerun passed / 9 assertions.
- Admin and marketplace production builds passed. Existing large-chunk warnings remain.

## Railway preview evidence

Application commit: `75f706df99581b9045b6a6291e65e220dda9e439`. Backend/admin and marketplace deployments succeeded.

All browser payment checks used Stripe Sandbox and the isolated `QA Arrival Collections · sandbox only` listing (273). No real payment or invitation was sent.

1. Created three walk-in bookings on 5 April 2027, references `BKN_2026_12_00070`–`00072`. Selected only the first two for one QAR 200 checkout.
2. Signed-out payer saw two bookings and **Sign in to pay**. Signing in connected both bookings to the customer before Stripe checkout. A successful sandbox card payment created paid QAR 100 receipts `PAY-027302` and `PAY-027303`; both bookings are confirmed and fully paid, with zero remaining.
3. Wallet 1231 entries 8807–8812 reconcile the single charge: AUD 83.27 received, minus AUD 4.16 Bookboll collection fee (5%, QAR 10), minus AUD 4.88 actual gateway fees, yielding AUD 74.23 provider net. Both receipts share the same charge and balance transaction. All six entries require gateway settlement before withdrawal.
4. The unselected booking `00072` stayed confirmed, walk-in, QAR 100 due. Created an optional link from its existing Collect payment screen, then recorded QAR 40 cash without starting checkout. Receipt `PAY-027304` is paid; original `PAY-027301` is pending QAR 60. Booking details correctly show **Confirmed · Partly paid**, QAR 40 paid and QAR 60 due.
5. Created two additional walk-in bookings on 6 April 2027 (`00073`, `00074`) and chose **Separate links**. The dialog produced two distinct QAR 100 links, each associated with its own booking. Both bookings remain confirmed and unpaid; their links were not charged.
6. Inspected combined/separate selection, generated-link cards, login gate and collection UI at 390px and 320px responsive widths. Dialogs use internal scrolling and reachable actions; link text is contained, and fee tags remain readable. These are browser viewport checks, not physical-device tests. Temporary QA tabs were closed after testing.

## Scope

Combined checkout accepts bookings for the same customer and currency. Each booking retains its own payment allocation, so later per-booking reconciliation/refunds do not rely on treating the whole charge as one booking. Existing direct `/pay/:id` behavior is preserved; the new shared route is `/pay-booking`.

## Confirmation design follow-up

- Arrival payment now uses an amber clock notice: **Payment pending — No payment received. Collect when the customer arrives.** It no longer uses a paid-looking green check or claims the unsaved booking is confirmed.
- The post-creation dialog first shows reserved slots, references and total due. **Create payment link** opens booking selection and combined/separate choices. **Done** skips link setup.
- Preview checks on `BKN_2026_12_00077`–`00078` (7 April 2027, isolated QA listing) verified both stages at 390px and 320px. Back navigation preserves selection and sharing mode. No links or payments were generated in this design check.
- Fixed an empty-selection navigation edge case: opening setup depends on eligible bookings, while generating a link depends on selected bookings. Deselecting all and returning to confirmation no longer disables reopening setup.
- Admin production build passed after the follow-up changes.

## Custom amounts and booking-detail follow-up

Application commit: `6bcf3c99143fed0cf88ee44516e17aa2eecff0af`. Railway backend/admin deployment `6e24595d-36db-4c45-90da-5c2dec83a4b4` and marketplace deployment `037043ac-5a53-4087-8df5-a040c4a1dfa0` succeeded.

- Combined links allocate a custom total proportionally to outstanding balances, in currency minor units with largest-remainder rounding. Separate links accept an amount for each booking. The form previews the amount, unpaid remainder or increased total for each booking. Invoice totals increase only after a successful payment.
- Stale outstanding balances and invalid currency precision are rejected. Existing offers are reused only when their allocations match. Pooled checkout validates the gateway minimum on the combined charge, rather than incorrectly applying it to every allocation.
- Walk-in customer assignment updates only the selected booking, its receipts and invoices, and closes stale invitations. Active checkouts block reassignment. Reservation edits check capacity atomically and regenerate the invoice while preserving the agreed price.
- Booking details have an editable reservation card and walk-in customer action; duplicate status/duration fields were removed. Customer payments is now Booking payments. Mark as paid has no fee badge, online fees have a clearer badge, promo is collapsed by default, and zero remaining amounts are hidden. Customer payment-link heading is Payment pending.

### Automated validation

15 payment-flow cases passed, 342 assertions: partial and excess combined amounts, rounding, invoices, stale totals, customer assignment, occupied slots, authorization, rollback, replay, deposit and arrival collection. Admin and marketplace production builds passed (existing chunk-size warnings only).

### Railway preview checks

- Inspected reservation and collection screens at 390 x 844 and 320 x 740 browser viewports. No horizontal overflow in the booking drawer; collection controls remain readable with internal scrolling. This is responsive-browser validation, not physical-device testing.
- Assigned isolated QA booking `00077` to Preview Admin and rescheduled it from 18:00 to 20:00 on 7 April 2027. Both updates saved; total remained QAR 100. The occupied 19:00 slot was disabled.
- Created isolated QA bookings `BKN_2026_12_00091` and `00092` on 8 April 2027, 18:00 and 19:00, QAR 100 each. Confirmation first showed the summary, then optional link setup.
- Separate mode preview accepted QAR 200 for the first booking and QAR 40 for the second, showing the future QAR 200 invoice and QAR 60 remainder. Switched to combined mode and generated one QAR 80.01 link: QAR 40.01 + QAR 40.00 allocation, QAR 59.99 + QAR 60.00 remaining.
- Completed that combined checkout in Stripe Sandbox. Customer success page and provider booking details showed the exact allocations and remainders. No real charge or invitation was sent.
- Saved receipts: pending `27507` QAR 59.99 and `27508` QAR 60.00; paid `27509` QAR 40.01 and `27510` QAR 40.00. Both booking totals stayed QAR 100. Both booking invoices passed `invoiceIsCurrent`, including usable PDF existence.
- Wallet entries `9337`-`9342`: AUD 33.30 received, AUD 1.66 collection fee and AUD 2.13 gateway fees, AUD 29.51 provider net. All six retain the gateway-settlement requirement. Per-booking allocations remain available beneath the pooled payment.
- Temporary QA tabs were closed and viewport overrides reset. Excess-amount settlement/invoice behavior was covered by automated integration tests; the new preview charge specifically exercised the partial combined case.
