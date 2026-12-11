# Final refund audit — 12 December 2026

## Two remaining failures

The booking and membership cases in `WalletDeepAccountingAuditTest` expected a direct Stripe refund from `PaymentRefundService`. That expectation predates the credit-first refund policy. Both now explicitly prohibit `StripeRefundGateway::create()` and verify a successful Bookboll-credit refund with no Stripe refund ID.

The tests retain their original ledger/status checks and add native currency, settlement backing, provider debt and replay assertions. The QAR 100 membership refund restores QAR 100 of customer credit backed by AUD 42; its provider wallet ends at -AUD 6.33. The AUD 100 booking refund restores AUD 100 of credit and leaves -AUD 13.00 owed. Repeating either request produces one credit, one refund and no additional wallet entries. Refunding without a cancellation request leaves the booking confirmed while resetting its paid status.

This changes tests only. The deployed credit-first runtime policy is unchanged.

## Local regression

**208 tests / 1,639 assertions passed**, with no skipped cases, across:

- PaymentDetailsAndRefundTest
- NativeCustomerCreditTest
- CustomerCreditPayoutTest
- AccountingCreditRefundTest
- SettlementWalletTest
- PlatformAccessFoundationTest
- ProviderAccessFoundationTest
- WalletDeepAccountingAuditTest
- CustomerBookingCreditTest
- TransactionsBenchmarkGuardTest

The complete deep accounting audit separately passed **21 tests / 85 assertions**. Wallet formatting and settlement estimate JavaScript tests passed **11/11**.

## Preview verification

Preview is on successful deployment `1adab08f-cdc4-4a24-af7b-429807a24ce4`, application commit `df75f137ac5770b7b7aec844b0cb6f26ee9bed9e`. No application deployment is needed for these test-only corrections.

The fresh actual-account API matrix passed **175/175 checks** across Owner, Manager, Supervisor, Staff and Viewer. Wallet display checks passed on twelve screens at 1,440, 390 and 360 pixels, plus two mobile detail views. Original checkout currency appears above wallet currency, including CAD grouped payments, refunds and Bookboll debits. No horizontal overflow or JavaScript errors were reported; the grouped CAD breakdown was visually inspected.

Independent venue/listing/membership scope checks passed **72/72**. Mobile direct links, collection actions, refund permissions and export permissions passed **100/100** at 360 × 800. The Manager collection screen was visually inspected. No mobile JavaScript errors or overflow were found.

Existing refunded provider and Bookboll membership payments (25504 and 25505) each passed two live replay attempts: the original refund ID was returned, native QAR 100 credit was reported, and the customer's credit balances were unchanged. The historical acceptance artifact used the old AUD backing amount; this new check compares the refund with its native QAR invoice. Fresh membership refund execution is covered by the local regression; the live membership check covers replay safety.

Fresh booking credit-refund checks passed **9/9**, using bookings 21733–21737. Default denials, explicit refund grants, exact credit restoration, duplicate requests and an excluded-listing denial all behaved correctly. Actual XLSX reconciliation passed **3/3**: exports include only assigned records, customer totals match those records, and refunded credit is not counted as outstanding.

The preview audit therefore passed **361 API, scope, mobile, refund and export checks**, in addition to the wallet screen checks. Railway log searches from 01:13 to 01:24 Qatar time found no matching application ERROR/Exception/undefined-array messages and no HTTP 5xx responses. Expected permission-denied responses were part of the access tests.

## Cleanup and limits

**38/38 cleanup checks passed.** The three unpaid bookings (21730–21732) and two memberships (2124–2125) were cancelled. All 21 current/historical credit-refund fixtures are cancelled. Audit listings 388–390 are hidden and inactive; venue 2308 is inactive. Four temporary role accounts are inactive and login attempts are rejected. The existing QA business owner remains unchanged.

No real Stripe refund, production payout or external customer message was sent. Fresh live refund round trips use preview customer credit; Stripe success/failure/timeout behavior is covered with synthetic gateway responses in the local regression.

Evidence is stored in [the audit evidence directory](evidence/final-refund-audit-2026-12-12/).
