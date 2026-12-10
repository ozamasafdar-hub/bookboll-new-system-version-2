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
