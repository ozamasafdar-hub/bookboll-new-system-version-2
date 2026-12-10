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

## Railway sandbox evidence

Deployment c839cb34 succeeded. Two actual Stripe test-card checkouts completed in the browser; the deployed verifier reconciled receipts, settlement evidence and provider wallet 1231:

| Booking | Payment | Collected QAR | Remaining QAR | Booking total QAR | Collection fee QAR | Gross AUD | Gateway AUD | Bookboll AUD | Provider AUD |
| --- | --- | ---: | ---: | ---: | ---: | ---: | ---: | ---: | ---: |
| BKN_2026_12_00058 | PAY-027008 | 40 | 60 | 100 | 2 | 16.66 | 1.21 | 0.83 | 14.62 |
| BKN_2026_12_00059 | PAY-027009 | 200 | 0 | 200 | 10 | 83.31 | 4.88 | 4.17 | 74.26 |

- Both customer return pages displayed the exact amount collected and remaining arrival balance.
- Repeated fulfillment did not duplicate either receipt. Settlement deductions use actual Stripe balance transactions, including conversion costs and tax.
- Dashboard shows the first booking as confirmed / partly paid, with separate QAR 40 paid-online and QAR 60 due-on-arrival receipts.
- Browser testing exposed the preview middleware blocking dashboard collection links. Added the exact POST route to the existing sandbox-only allowlist; live keys, non-preview databases and copied dashboard accounts remain blocked. Ten middleware tests passed (54 assertions).
- No real payout or artificial clearing was performed.
- Deployment 77ac9c3b enabled link generation from the collection screen. Created a QAR 20 link against the remaining QAR 60: the UI showed QAR 1 commission and QAR 40 left, displayed the QR, and prevented offline collection while the link was active. Closing the unpaid link restored the offline choices.
- Recorded the QAR 60 remainder as cash using the dashboard. Booking 00058 then showed confirmed / fully paid, with its original QAR 40 online receipt and QAR 60 cash receipt. The wallet still contained only AUD 14.62 for this booking; the cash action created no additional wallet credit or collection commission. Total wallet balance for both tests was AUD 88.88 under process, with Stripe availability 16 December.
- Corrected the provider wallet breakdown label to Online collection platform fee and its source to Dashboard.
- Desktop collection layout was visually inspected. The browser viewport capability did not apply the requested 390px override (the document stayed 1474px), so a true mobile screenshot was not verified in this session; temporary overrides were reset.
