# Staff booking and mobile collection — 10 December 2026

## Changes

- Booking creation uses Venue → Times → Customer → Payment. Customer defaults to a walk-in booking without contact details; a claim invitation is an explicit alternative.
- Selected times persist across dates. Weekly recurrence checks each date's actual availability and price; unavailable times are listed rather than silently booked.
- Multi-slot creation is atomic, with an actor-scoped batch identifier to prevent duplicate bookings after a response is lost. A conflicting slot rolls back the whole batch. Invitation delivery is deferred until commit.
- Slot requests ignore obsolete responses and display failures with a retry action.
- Offline arrival collection accepts partial or increased amounts. A partial collection creates a paid receipt and reduces the original pending receipt. An increased collection updates the booking total and base-price breakdown. An expected-balance check rejects duplicate/stale submissions.
- Collection has colored fee labels, amount and remaining-balance controls for both methods, an internal scroll area, larger mobile controls, and a compact payment-link/QR section. The detailed platform-fee calculation remains in Payments and Wallets.
- Promo entry is in the offline collection flow; the online flow continues to use the existing payment-link pricing policy.
- Walk-in invitation and customer information share one card. Phone entry includes a region-based country selector.

## Automated validation

- 201 fee/reporting/payment-sync tests passed (39,999 assertions).
- Final targeted batch, offline partial/increased, and online collection tests: 7 passed (168 assertions).
- Recurrence/date-specific price tests: 3 passed.
- Admin production build passed. Existing large-chunk/i18n warnings remain.

## Railway and browser validation

Chrome responsive emulation at 390 × 844 and 320 × 740; these are browser viewport checks, not physical iOS/Android device tests.

- Created nine QA bookings in the hidden `QA Arrival Collections · sandbox only` listing: two times every Monday on 1, 8, 15 and 22 March 2027, plus a separate time on 2 March. References `BKN_2026_12_00061`–`00069`; no customer/contact required, all confirmed for payment on arrival.
- Empty slot submission displays the error above the scrollable form and highlights/focuses the times section. Fixed a stale error banner that remained after selecting a valid time.
- Customer screen supports skip, existing/new customer, and explicit email/WhatsApp claim invitation. The phone selector uses browser-region fallback for this country-less QA venue.
- `BKN_2026_12_00061` / booking 21346: collected QAR 40 in cash (`PAY-027159`), reducing the original arrival receipt (`PAY-027150`) from QAR 100 to QAR 60.
- From the same mobile collection dialog, created a QAR 40 Stripe sandbox link and completed payment using the test card. `PAY-027160` is paid online, wallet entry `8411` is linked, and the original arrival receipt is now QAR 20. Booking shows QAR 80 paid / QAR 20 due. Stripe return page also shows QAR 40 paid / QAR 20 remaining.
- A browser check caught collection styles in the printable invoice's stylesheet rather than the screen stylesheet. Moved the rules to the actual component CSS so fee tags, link card, narrow layout and walk-in card take effect.
- Fixed an in-flight polling race: closing a collection and opening another booking now rejects late responses belonging to the previous booking.
- `BKN_2026_12_00062` / booking 21347 / `PAY-027151`: recorded QAR 200 by card at venue against an original QAR 100 due. The preview correctly warned about the QAR 100 increase; saved base price and total became QAR 200, paid QAR 200, no outstanding collection button. An earlier request during Railway restart returned an explicit server error; after reload the receipt was still pending QAR 100, and retry succeeded once.
- Provider wallet entry 8411 reconciles the actual Stripe sandbox evidence: AUD 16.65 received − AUD 0.83 Bookboll fee (QAR 2 / 5%) − AUD 1.21 processing = AUD 14.61 added. Wallet balance changed from AUD 88.88 to AUD 103.49. The entry is under process, with Stripe availability 16 December; no offline collection proceeds were added to the online wallet.
- Final 320px layout stacks fee choices, keeps a fixed header and scrollable body, and provides usable copy/open buttons plus a fully visible 180px QR code. At 390px, choices sit side by side; collection body clientWidth and scrollWidth both 355px. Fee tags have the intended green/amber backgrounds. Copy link displayed `Copied!`.
- Created then closed an unused QAR 20 link to verify link controls on the final build. The original pending balance remains QAR 20; this link was not paid.
- Source fixes deployed as `71a942b6`, `f943c6ee`, and `ec3a3c82`. Browser viewport restored and temporary QA tabs closed.
