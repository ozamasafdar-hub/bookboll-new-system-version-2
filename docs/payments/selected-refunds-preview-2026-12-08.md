# Selected refunds and credit fee advances — 8 December 2026

## Decisions implemented

- Staff select an entire checkout or one booking's receipt allocation to refund. Cancelling one booking never refunds its siblings.
- Refund and cancellation are separate choices. Staff explicitly check which refunded bookings to cancel; unchecked reservations remain active, including after a full refund.
- Customers and providers cannot refund online deposits. Cancellation retains the deposit. Platform staff can make an explicit deposit-refund exception. A cancellation alone also retains deposits paid with customer credit.
- Instant credit restores the original checkout currency and amount. Receipt ownership is reserved while Stripe funds clear. Subsequent provider earnings cannot be paid out before the original backing clears.
- Bookboll advances only the original provider-paid processing-fee shortfall from its own available, unreserved AUD funds. The original fee payer owes that advance. Future cleared provider earnings recover it exactly once; recovery is not new revenue.
- Already paid-out principal, insufficient Bookboll cover, uncertain settlement, and financial handovers require review. This advance does not silently authorize an underfunded bank refund. Existing Bookboll-funded native-credit FX protection remains in place.

## UI and statement changes

- Platform payment records show Bookboll net earnings after allocated fees and refunds, with pending/review states.
- Booking details show booking and payment status together, cancellation actor, and an explicit explanation when a refunded reservation remains active.
- The back-to-payment link is aligned above the booking title, including on mobile.
- A refund action covering several bookings is one provider-wallet statement row with all linked bookings. Different refund actions and separate FX adjustments remain separate. Grouped native-currency estimates are preserved. Underlying journal entries and balances are unchanged by display grouping.

## Automated validation

- Refund, wallet, native-credit, payout and cancellation regression run: **158 tests, 991 assertions passed**.
- Follow-up credit-deposit and refund run: **50 tests, 452 assertions passed** (overlaps the preceding run).
- Accounting journal, report and wallet checks were also run during development; the only failing fixture used a provider as a customer and was corrected to an explicitly linked customer. No application access restriction was weakened.
- Booking status JavaScript tests: **2 passed**. Admin production build passed.
- Regression scenarios include separate refunds against one charge, explicit cancellation selection, deposit authority, repeat submissions, fee-advance debt and once-only recovery, payout reservations, failed/unknown refunds, and membership reversal/dispute accounting.

## Actual Railway preview / Stripe sandbox evidence

Isolated QA customer 41840, business 1213, payments 26209/26210, bookings 21196/21197. No user payment was refunded by these checks.

1. Created an actual Stripe sandbox CAD 50 charge shared by two CAD 25 bookings. Stripe initially omitted its balance-transaction breakdown; a subsequent sync supplied verified AUD settlement.
2. Refunded booking 21196 as CAD 25 credit, with its cancellation checkbox selected. Customer immediately received exactly CAD 25; booking 21196 cancelled, sibling 21197 stayed confirmed. Repeating the request did not issue more credit. Stripe's refunded amount remained zero.
3. The first booking's verified backing was AUD 26.67: provider share AUD 24.00 and Bookboll share AUD 2.67. Original provider-paid processing fee AUD 1.61 was advanced once. Bookboll available funds decreased from AUD 446.80 to AUD 445.19. A recoverable provider debt was created once.
4. Refunded only booking 21197 through actual Stripe sandbox, with no cancellation selected. Stripe refunded **CAD 25 only**. Repeating the request did not refund again. Booking 21197 remained confirmed, visibly marked refunded/adjusted. Customer credit remained CAD 25. The original provider's final AUD 3.23 negative balance reflected the two original processing costs, rather than duplicated principal.
5. Spent the actual CAD 25 credit in rollback-only tests on an external-provider booking and a Bookboll-owned booking. Each spend used CAD 25 once, each cancellation restored CAD 25 once, and destination balances reconciled after reversal. The external provider's amount was under process and its month-end payout request was blocked because the original Stripe backing was still pending.
6. Actual existing wallet 719 now shows one +AUD 44.70 checkout row and one -AUD 47.93 refund-action row for PAY-025750/025751, each linked to both bookings. The separate -AUD 0.01 FX adjustment remains visible. The company statement also groups the related two-booking deposit correctly.
7. Browser checks verified Bookboll net earnings, the one-booking CAD 25 selector, separate cancellation checkbox, enabled instant credit on PAY-026069, and mobile refund/booking layouts. PAY-026069 was inspected only, not refunded.

## Evidence boundaries

The CAD charge and CAD 25 bank refund above are actual Stripe **sandbox** operations. Credit spending and payout-eligibility checks used real pending sandbox backing with rollback-only booking fixtures. No synthetic Wise-clearing evidence was added for these tests, and no external Wise payout was executed. Existing preview Bookboll available balances include earlier QA settlement fixtures, so these results are not proof of production treasury liquidity. Historical PAY-025750 is already bank-refunded and must not receive a second credit refund.

Settlement evidence is still required before promising a funded AUD reserve. A brand-new Stripe payment can briefly be unavailable for credit until Stripe supplies its balance transaction; this is distinct from waiting for Wednesday settlement.
