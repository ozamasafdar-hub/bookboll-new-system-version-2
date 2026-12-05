# Transactions breakdowns and navigation

December 5, 2026.

## Changes

- Transactions replaces the Payments destination label in navigation, breadcrumbs, page heading, home shortcuts and feature search.
- Platform navigation shows the existing authorized Payout requests destination instead of a duplicate Online wallet item. Provider wallet navigation and direct authorized wallet links remain available.
- Total Sales separates bookings, memberships, events and unclassified-purpose sales. Bookboll Fees separates platform fees and offline system fees. Bank Charges separates payment gateway fees and confirmed processing costs retained on fully refunded payments.
- Existing financial totals are unchanged. Breakdowns use the same allocations, currency precision, refund exclusions and business scope; parent receipts and wallet charges do not count as additional customer sales.
- Cancellation costs are a classification of recorded processor costs, not a new charge. Partially refunded payments remain in the gateway-fee bucket; no undocumented proportional cancellation cost is invented. Missing fee evidence remains qualified.
- Sales and revenue cards open payment analytics with the current filters and period.
- Transaction/fee rows use accessible coloured icon actions. Payment details separate the amount, refund outcome, customer contact and allocation breakdown; refund attribution remains available in a disclosure.
- Removed the requested date/ledger explanations and the Historical cancellation fee filter option. Historical financial records themselves remain intact.

## Verification

- Production admin build passed.
- Totals/outcome tests: 6 passed, 38 assertions.
- Payment report, cache and payment details/refund regressions: 77 passed, 1,355 assertions.
- Provider and platform local browser checks passed, including analytics filter handoff, icon actions, wallet navigation, desktop/mobile refund details and mobile overflow.
- Removed filter is excluded even when returned by the API; saved obsolete filter selections are cleared.
- Processing-fee regression: 33 passed, 221 assertions.
- Railway preview deployed at 973287ab. Provider and platform browser checks passed for the deployed interface, navigation, analytics filter handoff and desktop/mobile payment details.
- Live all-time breakdowns reconcile for the provider's QAR records and the platform's AUD, PKR and QAR records. Filtered analytics totals also reconcile.
- Provider example: QAR 375 bookings + 4,505 memberships = 4,880 sales; QAR 467.75 platform fees + 15 system fees = 482.75 Bookboll fees; QAR 261.25 gateway fees + 96.17 cancellation costs = 357.42 bank charges; net revenue is QAR 4,039.83.
- Preview verification was read-only. No payments, refunds, messages or payout requests were created.
