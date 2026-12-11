# Refund policy regression and preview recheck — 12 December 2026

## Result and change

The remaining 23 failures in `PaymentDetailsAndRefundTest` are resolved. The complete file passes **67 tests / 635 assertions**, with no skipped cases. These were stale tests and incomplete settlement fixtures, not a need to restore the superseded direct-bank-refund workflow. This change modifies tests only; the application keeps the credit-first policy already deployed in `c50780ff`.

The report and evidence from the 11 December accounting/export follow-up were pushed with the user's explicit approval (`7dfc437b`).

## Coverage retained and corrected

- Payment-page refunds issue native customer credit once. They preserve original receipt amounts/timestamps and collected cash, and cancel only explicitly selected bookings. Credit refunds do not invent a Stripe refund receipt or call the bank-refund gateway.
- Pooled-charge tests use explicit proportional original settlement evidence. Customer cancellations refund eligible full/remaining payments as credit, respect the exact venue-local deadline, retain non-refundable deposits, and leave sibling bookings unchanged until separately cancelled.
- Original legacy Connect/direct-allocation records still display their recorded split and receipt links. Without verified pooled wallet ownership, credit issuance is refused and records/balances remain unchanged.
- Pending, failed, timeout and replay cases now exercise the actual Customer Wallets bank-refund route after issuing credit. Failed bank refunds restore available credit; uncertain submissions keep it reserved; replay never sends a second refund. Processor-event tests invoke both handlers used by `StripeService`.
- Provider/non-admin roles cannot convert customer credit to a bank refund. Provider-initiated credit refunds retain the platform fee, including when that fee becomes owed. Customer-initiated refunds do not impose that extra provider fee.
- The fee/debt fixture has AUD 40.00 gross, AUD 4.00 platform fee and AUD 2.00 original gateway costs. A provider refund with no spare funds therefore requires AUD 6.00 advance; after payout the full AUD 40.00 is owed. Repeated refunds and later debt collection must not duplicate either amount.
- Missing settlement evidence fails before changing the booking, credit or payment; a blocked refund does not prevent legitimate collection of the unchanged arrival balance.

## Verification

The combined refund, native credit, payout, accounting-credit, settlement and platform/provider-access regression passed **167 tests / 1,396 assertions**. No cases were skipped. This includes the seven accounting cases repaired in the previous follow-up.

Preview deployment `174eb82f-6d08-407d-9cc8-2187ba80249c` remains successful at application commit `c50780ff`. There is no runtime change to redeploy: the corrected tests exercise this same deployed application behavior.

The fresh actual-account role/API matrix passed **175/175 checks**. Independent venue/listing/membership restrictions passed **72/72**. Mobile direct links, action permissions, refunds and exports passed **100/100** at 360 × 800 with separate Owner, Manager, Supervisor, Staff and Viewer sessions. No horizontal overflow or JavaScript errors were found. Manager collection and Viewer membership screenshots were visually inspected.

Credit-refund round trips passed **9/9 checks**. Five fresh QAR 10 credit-paid bookings (21704–21708) tested default denials, explicitly granted refunds, exact restoration, replay safety and an excluded-listing denial. No duplicate credit was issued. These live round trips cover booking refunds; membership refund execution is covered locally, while the live membership audit verifies permission and program scope.

Actual XLSX reconciliation passed **3/3 checks**. Booking and payment rows contained only the assigned listing; customer counts, paid amounts and outstanding amounts matched those scoped records. Refunded credit payments were excluded from amounts due.

The preview remained healthy. Deployment logs contained no ERROR, undefined-array or exception matches during the audit window starting at 00:30 Qatar time on 12 December.

Machine-readable results, local test summaries, deployment evidence and mobile screenshots are saved in the [evidence directory](evidence/refund-policy-recheck-2026-12-12/).

## Cleanup

**33/33 cleanup checks passed.** Unpaid audit bookings 21701–21703 and memberships 2065–2066 were cancelled. All sixteen current/historical credit-refund fixtures are cancelled. Listings 388–390 are inactive and hidden, venue 2308 is inactive, and temporary accounts 44060–44063 are inactive with logins rejected. The existing QA business owner account was preserved.

No real Stripe refund, production payout or external customer message is part of this verification. Local gateway responses and settlement data are synthetic. The live refund round trips use preview customer credit only.
