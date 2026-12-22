# Bookings & events · Batch 01 compatibility baseline

Captured from `e03f3090` before replacing checkout, navigation or joining. All receipts and links in the tests are synthetic. Tests use the existing customer router in memory, isolated page logic and simulated responses. They make no live requests.

| Existing journey | Behaviour to retain |
| --- | --- |
| Customer account | English and Arabic links currently open separate My bookings and My events pages. When Batch 03 merges these, update the destination assertions to check the Events filter and the legacy rollback state. Keep game, request, tournament and community detail routes. |
| Provider sites | Preserve the provider scope on bookings. Pass eligible event links to the marketplace without provider parameters. Keep private player tokens in the fragment. A restricted account embed must stay inside the account. |
| Payment return | Both booking IDs and checkout session returns reach the confirmation page. The URL alone proves no payment. Cancellation returns to the existing retry flow. Booking claims and shared payment links have separate destinations. |
| Receipts and admission | Both wallet paths preserve the refund query. Older invoices open their original document. The existing `/pass` redirect belongs to memberships. A booking reference or wallet record grants no participant access. |
| Prior terms | A saved QAR 12.50 deposit with QAR 37.50 due at arrival stays a deposit even if the offer changes. A QAR 50 full payment with an eligible deadline keeps the inclusive cutoff. Missing deadlines prompt a support check. These examples only cover historical purchases. |
| Wallet history | Retain the venue balance and original currency, pending earnings and completed card returns. Existing wallet references use six digits, so payment ID 9 displays as `PAY-000009`. |

Run from `bookboll-new-system/web` before changing the links or receipt behaviour.

```sh
node --test tests/bookingEventBaseline.test.js tests/customerTerms.test.js tests/personalBookings.test.js tests/myWallet.test.js tests/eventFeeSummary.test.js tests/bookingConversionFlow.test.js tests/customerBookingPresentation.test.js
```

Batch 01 local result on Node 24.16.0 was 40 passes across seven files, including six new baseline checks. Server authorisation and live financial reconciliation require separate checks.
