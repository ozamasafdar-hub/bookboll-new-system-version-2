# Online arrival collections — 10 December 2026

Scope: dashboard collection of an unpaid arrival receipt on a manually created booking or a booking with a paid online deposit. This does not add a charge to ordinary offline mark-as-paid actions.

## Rules

- Default collection commission: 5%. Listing > venue > business > city > country > global; explicit zero is respected. Superadmin-only changes use the existing review/audit workflow.
- The collection snapshots amount, currency and fee when the link is created. Subsequent fee changes do not rewrite that quote.
- Only a confirmed processor payment creates the paid online receipt, reduces the arrival receipt and credits the normal wallet settlement path.
- QAR 100 due / QAR 40 collected: new online receipt 40, original arrival balance 60, booking total 100.
- QAR 100 due / QAR 200 collected: new online receipt 200, original arrival receipt voided at zero, booking total 200 after payment.
- Actual gateway evidence supplies the AUD settlement and processing deduction. No assumed gateway charge or invented clearance is used.
- The collection fee has its own report/filter type: online_collection_fee.
- Existing booking-creation system fees are unchanged. Recording cash, card-at-venue, cheque or transfer does not add a collection fee.
- An active link must be closed before collecting offline, changing the booking or cancelling. Completed processor payments cannot be closed to allow a second payment.
- Manual arrival bookings are confirmed with payment pending. New manually recorded paid bookings only offer offline methods.

## Verification

- 64 focused backend tests passed (682 assertions): flexible collections, deposit balances, currency, fee inheritance and superadmin controls.
- Five collection/cancellation/replay tests passed (127 assertions).
- Full fee/allocation/status/promotion matrix: 235 passed (40,094 assertions). Corrected the pre-existing owned-venue commission-zero path exposed by this matrix.
- Admin fee-setting and status unit tests, payment policy checks and production build passed.
- Preview command: php artisan preview:arrival-collections prepares isolated, hidden QA bookings and real Stripe test Checkout sessions. --verify checks actual paid receipts, gateway evidence, wallet totals and replay protection. It refuses production, non-preview databases and live Stripe keys.

Railway sandbox results will be added after deployment and actual payments.
