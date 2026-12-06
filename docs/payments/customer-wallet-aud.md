# AUD customer booking credit

Customer credit is a non-withdrawable AUD liability, separate from loyalty points. Only full online event receipts fund it: 80% of the confirmed AUD settlement belongs to the host; Bookboll pays processing costs from its 20%. Deposit-mode events create no host credit for money collected directly at arrival.

## Release and spending

- Release requires both event completion and the exact charge/balance transaction in a paid, reconciled automatic Stripe payout matched to a received Wise deposit.
- Cash remains pooled. Spending transfers ownership from customer credit to the saved booking business and Bookboll fee accounts; it never creates another cash receipt.
- AUD bookings use 1:1 conversion. Other currencies use a saved 15-minute internal quote based on an actual AUD Stripe settlement reference no older than 72 hours. The interface identifies this as a reference, not a new Stripe FX trade. Missing reference means online payment remains available but credit conversion is disabled.
- The server rechecks the actual checkout total, user, currency, expiry and available credit under locks. Concurrent reservations cannot spend the same balance. A mixed checkout charges Stripe only for its unpaid remainder.
- Credit is supported on current pooled-wallet venue bookings. Legacy Connect bookings do not accept this tender.
- Loyalty remains a separate discount capped by the eligible Bookboll fee. Credit is applied after the loyalty discount as payment, not as an additional discount.

## Refunds and payouts

- A refundable cancellation returns the original AUD credit amount, without another currency conversion. Any card-funded amount follows the original Stripe refund path.
- Customer-cancelled non-refundable deposits remain retained. Venue/platform cancellations can return credit deposits.
- Recipient allocations reverse once. A refund remains unspendable while either recipient lacks cleared funds, including while a payout reservation prevents recovery. An unpaid debt cannot fund restored credit.
- Source refunds/disputes hold or remove the related credit; already-spent losses create customer recovery exposure and reduce Bookboll withdrawal availability.
- Providers receive their earned AUD share, eligible for the existing month-end request and superadmin approval workflow. Customers cannot request a payout.

## Oversight and verification

The platform-only Customer Wallets dashboard shows available, pending, reserved and pending-refund balances; source receipts, linked booking payments and Wise evidence; and audited pause/release controls. It offers no arbitrary balance top-up or cash withdrawal.

`preview:verify-customer-wallets` is restricted to the isolated preview database. It exercises credit allocation, mixed payments, conversion, refund recovery and month-end payout reservation against deployed services. All synthetic rows roll back; it calls no payment provider and does not prove external bank settlement. Separate browser/API and sandbox payment checks are required for end-to-end acceptance.

The central journal remains in shadow mode. Credit posting imports must reconcile captured ownership and bank evidence before spending; restored-credit imports fail closed until recipient recovery has been posted.
