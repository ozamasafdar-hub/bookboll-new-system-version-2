# Receipt-backed credit refunds and event follow-up — 7 December 2026

## Approved behavior

Customer credit refunds retain the original checkout currency and amount. Verified pending receipt proceeds can be reserved for that credit and spent before settlement. This reallocates an existing entitlement; it creates neither a second cash receipt nor Bookboll revenue. Receiving provider and Bookboll payout balances stay under process until the source settlement has the required Stripe and Wise evidence.

Original processing fees stay with their recorded payer. Already-paid earnings, insufficient remaining receipt backing, or a processing-fee shortfall require cleared, unreserved cover from the responsible owner. Otherwise the credit refund requires admin review; the review itself does not cancel a booking or move money. Customer agreement remains required. No automatic platform advance was enabled.

## Preview evidence

- PAY-025750 remains paid and unchanged. Its grouped statement contains one payment and two booking links. AUD 44.70 displays approximately CAD 41.96 using the whole checkout's recorded CAD 50.00 / AUD 53.26 conversion basis.
- The refund dialog correctly offers CAD 50.00 for the complete checkout. Credit requires review because the provider lacks cleared cover for its original processing fee. No refund was executed against this user receipt.
- Actual Stripe sandbox Checkout session `cs_test_a0kP4Frv2FXo0EW3ySbXfn3EPFQdbD9gDPD96N4tGOZ8t1GITlmb94h4E0` had currency CAD, a CAD 5.00 deposit and description: `Subtotal: CAD 50.00 | Total: CAD 50.00 | Deposit due: CAD 5.00`. The unpaid session was expired afterward and temporary booking records rolled back.
- Deployed event default is 10%. A 100-unit full-online spot allocates 10 fee / 90 host credit. A 50-unit deposit on a 100-unit spot allocates 10 fee / 40 host credit / 50 on arrival. Existing market overrides and frozen event terms remain applicable.
- Adding a player to a published QA event created one accepted, payment-not-required participant and no payment record. Repeating the request was idempotent; adding over capacity was rejected. Fixtures were rolled back; invitations were not sent.
- Desktop and 390px mobile hosting banners were inspected. The mobile document had no horizontal overflow.

## Automated verification

- Backend regression suite: 108 tests, 752 assertions, passed before the final statement-label follow-up.
- Final targeted refund and shadow-journal rerun: 45 tests, 415 assertions, passed. This includes pending credit spending, provider payout hold, settlement release, duplicate requests, cancellation restoring credit once, and both provider/Bookboll statement statuses.
- Admin settlement-estimate tests: 5 passed; marketplace event-summary tests: 6 passed.
- Admin and marketplace production builds passed. The final admin label rebuild passed.

Settlement arrival and payout-release regressions use controlled test evidence; this run did not send a real Wise transfer or test a new bank-funded payout. The external check above created an actual Stripe sandbox Checkout session but did not charge it.
