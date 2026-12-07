# Optional Bookboll credit refunds

Status: implemented and deployed to Railway preview, 7 December 2026. Owner approved fully funded credit only, recorded customer agreement, direct provider-owner/admin refunds within policy with platform review for exceptions, and optional event cancellation preference with bank refund as default. [Acceptance evidence and external limits](credit-refund-e2e-2026-12-07.md). No production release authorized.

## Customer outcome

Eligible refunds can be delivered either to the original payment method or to the customer's existing AUD Bookboll credit wallet. Credit is a payment tender backed by funds, not a promotion or loyalty discount. On subsequent eligible bookings it reallocates existing cash to the new provider and Bookboll according to that booking's saved fee agreement. A Bookboll-owned booking allocates the full credited payment to Bookboll. No second Stripe charge is created for the credit portion.

Keep loyalty separate and capped at Bookboll's eligible fee. Keep the current credit spending scope (eligible venue bookings), AUD denomination, nonwithdrawability, local-currency estimates, and saved checkout quotes. A refund of a later credit-funded booking restores the exact AUD spent, subject to funding; it never becomes a cash refund. No expiry is introduced.

## Approved choices

1. **Funding (approved):** instant issuance only when the responsible provider and Bookboll can fully cover their amounts from cleared, unreserved funds. When that is unavailable, retain the ordinary online-refund option. Alternative: a separately tracked advance from Bookboll's own cleared money, with provider debt and recovery; this must never borrow another provider/customer's funds. The alternative is more complex and is not assumed approved.
2. **Customer agreement (approved):** customer selection or recorded customer agreement before staff issue nonwithdrawable credit. Staff choosing a refund initiator is not consent. Preserve the bank-refund option. Existing cash-refund workflows should not be delayed indefinitely while waiting for a choice.
3. **Provider authority (approved):** keep platform correction permissions separate and add a new scoped capability for provider owners/admins to refund their own eligible, funded receipts. Out-of-policy, unresolved, inherited-owner or unfunded exceptions go to platform approval. Ordinary provider staff do not acquire refund power implicitly through generic edit permissions.

4. **Event cancellation preference (approved):** an optional, unchecked checkout preference records the joiner’s agreement. Bank refund is the default and the fallback when credit is not fully funded. Voluntary cancellation remains nonrefundable.

## Cost and ownership rules

Refund initiator, original financial owner, original fee payer, and any temporary funder are distinct fields. Keep the already approved fee-payer rule regardless of who clicks refund:

| Cost | Bookboll credit | Original-payment refund |
| --- | --- | --- |
| Refunded customer principal | Full approved refundable amount converted to AUD using that receipt's saved gross settlement | Approved amount in the original payment currency |
| Original processing cost | Remains with its recorded payer; issuing credit does not undo the original charge | Remains with its recorded payer unless the processor actually returns it |
| Additional refund-processing cost | No new bank refund transaction; no additional Bookboll credit-refund charge | Record only a verified processor charge, assigned to the original fee payer |
| Bookboll commission on refunded portion | Reversed into customer credit funding | Reversed under existing refund rules |
| Provider share on refunded portion | Removed from that original owner's entitlement | Removed under existing refund rules |
| FX | Use original verified AUD settlement; no new refund-side conversion | Actual refund settlement gain/loss follows original fee payer |

For provider full-online bookings/memberships, the provider usually pays processing under the saved policy. Bookboll pays where the saved policy already assigns it the fee, including Bookboll-owned venue receipts, applicable deposits, and new event spot payments. Initiating a refund on someone's behalf does not change these rules. Historical receipts retain their recorded policy. An exceptional Bookboll-funded goodwill payment must be separately approved and visible, not silently relabelled as a provider cost.

Example using the verified QA receipt: QAR 100 settled as AUD 41.71; Bookboll commission AUD 4.17, original processor cost AUD 2.59 paid by provider. A full credit refund issues AUD 41.71, debiting the provider's entitlement AUD 37.54 and reversing Bookboll commission AUD 4.17. The provider's original AUD 2.59 processing cost remains. Since the original provider net was AUD 34.95, that receipt alone does not fully fund the refund: another AUD 2.59 of that payer's cleared funds is required. This is why “no new bank refund fee” does not mean “all original payment fees disappear.”

The same ownership rule applies to admin-, provider- and customer-initiated refunds. Venue reassignment does not rewrite old receipt ownership without the separately approved financial handover.

## Money movement and safeguards

1. Calculate refund eligibility and remaining refundable amounts from immutable receipts and current policy. Lock source receipts, refund entitlement, payout owner, affected wallets and customer balance in the established order. Recheck authorization, consent, balances and fingerprint inside the transaction.
2. Reserve the exact refund entitlement across both methods. Credit issued/reserved plus bank refunds submitted/completed must never exceed the actual refundable customer payment. A pending or unknown Stripe refund blocks overlapping credit. A timeout is not permission to switch methods.
3. Verify original Stripe account, capture, receipt allocation, currency, AUD settlement and original fee payer. No guessed conversion, unrelated quote rate or future-dated evidence. Block disputed/ambiguous receipts for review.
4. Move the approved amount from original provider/Bookboll ownership to customer-credit liability atomically. Cash stays in the same Stripe/Wise location. Do not add income, a Wise deposit, or another settlement release. Persist one idempotent refund action, debit postings, funding evidence, credit lot and audit trail.
5. Mark credit spendable immediately only after its backing has been secured. If already cleared funding is reassigned, it does not wait for another Wednesday or month end. The original money cannot simultaneously remain available for provider/company payout.
6. A later booking consumes credit once and posts the new provider/company split using that booking's saved agreement. Existing cleared funding evidence carries through; no invented Stripe transaction or second gateway fee. Mixed checkout charges Stripe only for the cash remainder.
7. A later refundable cancellation restores the original AUD credit allocation; cash originally paid through Stripe follows the chosen eligible refund method. Existing promotional discounts or loyalty points never become cash-backed wallet credit. Restore/reverse loyalty separately under its existing rules.
8. Reconcile external refunds/disputes even after credit issuance. Stripe can still be refunded outside Bookboll. Detect overlap, prevent duplicate compensation, hold/revoke the affected unused credit with a visible review reason, and retain a traceable recovery obligation/withdrawal hold where credit has already been spent. Do not charge an unrelated provider.

Offline cash/arrival payments are excluded initially: Bookboll never received those funds. Supporting a credit refund of offline cash would require a separately funded transfer from the collecting business. Free or discounted value, unpaid promises and an unsent payout are not new cash sources.

## Existing code that must change

- `PaymentRefundAccess` / `PaymentDetailController`: scoped provider authorization and an explicit delivery method. The current endpoint only executes platform-initiated Stripe refunds.
- `PaymentRefundService` / `CustomerBookingCancellation`: one shared refund entitlement across delivery methods, immutable selected method, customer consent, per-receipt scope, and bank-vs-credit outcome fields. Existing whole-charge staff refunds must not accidentally credit unrelated bookings/customers.
- `CustomerBookingCredit` and its schema: generalize event-only credit into typed sources (`event_earnings`, `refund_credit`) with unique source-action identity. Currently `payment_id` is unique and `game_id`/`request_id` are mandatory; an event host's earnings and a joiner's refund can share the same original receipt but belong to different people. Do not reuse one lot or grant permission by email alone.
- Credit availability/reversal logic: current `loss()` revokes credit when its payment is refunded, and `ready()` requires a paid event source. Refund lots need source-specific validity and secured funding. Blanket reuse would immediately revoke legitimate refund credit.
- Provider/company wallets, membership reconciliation and Stripe synchronization: commercial credit refunds are distinct from processor cash refunds. A Stripe-paid status must not recreate provider earnings or erase an internally issued refund. A credit conversion must never be reported as a Stripe refund or a bank cash outflow.
- Payment/booking/membership detail screens, wallet history and analytics: show `Refunded as Bookboll credit`, native refundable amount, exact AUD credit, original fee payer, current refund/credit state, and direct links to the customer's credit lot and original owner adjustments. Show sales/refunds/credit redemptions without counting internal transfers as new cash receipts.
- Customer Wallets dashboard: support typed sources, funding/recovery states, actor and customer agreement evidence. Providers see only their own refund debit, customer-facing result and source receipt; not the customer's unrelated wallet balance or loyalty points.
- Shadow accounting: add explicit conversion and use events, with ownership transfer and no bank movement. Existing accounting remains the sole operational dispatcher; this feature does not authorize a journal cutover.

## Module coverage

| Flow | Expected behavior |
| --- | --- |
| Marketplace/provider-site booking, refundable full/remaining online receipt | Customer chooses delivery; staff use the same eligibility and funding checks |
| Nonrefundable deposit or late customer cancellation | No new refund right; do not offer credit as a way around the saved policy |
| Provider/platform cancellation eligible for refund | Either original-payment refund, or credit with customer agreement and funding |
| Membership receipt | Staff refund uses the same shared mechanism; membership access and future billing follow existing cancellation policy. Do not silently introduce customer self-service membership refund rights |
| Event joiner voluntary cancellation/no-show | Remains nonrefundable |
| Host/platform event cancellation | Eligible joiner may accept credit. Reverse the host's affected event entitlement first; never fund both host earnings and joiner credit from one payment |
| Mixed account-credit/card payment | Restore original credit exactly in AUD; choice applies only to the eligible online-funded remainder |
| Old/Connect/unknown-settlement receipt | Original supported refund path or review; no instant credit until account/ownership/backing can be verified |

## Interface specification

Use the existing Bookboll typography and surface system: white `#ffffff`, dashboard canvas `#f4f7f8`, dark text `#172b33`, teal `#0f766e`, blue `#245cf6`, and amber `#94600c` for eligibility notices. Use established provider brand tokens for the surrounding page. Keep refund-method semantics consistent across brands.

Desktop: focused dialog with the booking/payment identity, amount, two selectable options and one confirmation action. Mobile: stacked full-width choices, at least 44px touch targets, a scrollable body, visible focus, and a footer that does not obscure the consent control. No plain text button cluster, unnecessary paragraphs or color-only selection.

- **Bookboll credit:** `Instant`, exact `AUD 41.71`, `Use for future eligible bookings. No additional refund fee.` A visible line says it cannot be withdrawn as cash. Show local original amount and the saved conversion briefly.
- **Original payment method:** `Usually 5–10 business days`, exact `QAR 100.00`, `Returned to the payment method used for this booking.` Customers are not warned they will pay bank charges when the approved policy assigns those costs to provider/Bookboll.
- Staff only: collapsed `Refund breakdown`, displaying provider debit, Bookboll fee reversal, original processing fee/payer and any verified additional bank cost. Credit copy states zero additional credit-refund fee.
- Staff credit confirmation requires recorded customer agreement. Customer credit confirmation acknowledges the nonwithdrawable balance. Default to the original-payment method until a deliberate choice is made.
- Button labels: `Issue AUD 41.71 credit` / `Refund QAR 100.00 online`; customer cancellation equivalents explicitly say `Cancel & receive credit` / `Cancel & refund online`.
- Never display `Instant` as an available action when funding is missing. Give the customer a brief availability message; give authorized staff the exact reason and shortfall.
- On success, show the actual issued credit and a wallet link. On an ambiguous outcome, show processing/review status rather than a second action that could pay twice.

[Interactive design preview](credit-refund-design.html) uses sample amounts only and sends no requests.

## Required acceptance tests

1. All initiators, platform/provider ownership, full/deposit/remaining bookings, membership receipts, event refund exceptions, and both marketplace/provider-site entry points.
2. Exact native/AUD allocation, partial cumulative rounding, promotions/loyalty exclusion, same-currency and cross-currency refunds, mixed tender, and repeated cancellation of a credit-funded rebooking.
3. Missing settlement, missing Wise arrival, negative owner balance, payout reservation, provider already paid, refund-advance funding if approved, and fee shortfalls.
4. Credit-vs-bank concurrent requests; payout-vs-credit refund; duplicate request/webhook; expired preview; external Stripe refund/dispute after credit issuance; unknown cash refund status and verified failed-refund return.
5. No new Stripe refund call for credit issuance; no new gateway fee on credit spending; no second cash receipt/commission; all ownership and cash-location totals reconcile.
6. Unauthorized provider/cross-business access, custom staff permission escalation, consent evidence, account identity and financial handover history.
7. Mobile 320/360/390px and desktop, keyboard/focus/scroll, popup stacking, own-site branding, short amounts/long names, unavailable and success states.
8. Railway preview actual bank/card refund test, actual credit issue/spend/re-refund, exact owner ledger comparison, and the existing 169 rollback checks. Clearly distinguish simulated bank evidence from actual settlement as in the current E2E report.

## External wording references

Stripe describes card refunds as taking approximately 5–10 business days after initiation, with possible delays; seven days must not be presented as a guarantee. [Stripe refund timing](https://support.stripe.com/questions/how-long-refunds-take-to-process).

Original transaction processing fees generally are not returned, and additional refund fees depend on the applicable pricing schedule. A Bookboll credit conversion avoids a new bank refund transaction; it is not a Stripe refund to another destination. [Stripe refund fees](https://support.stripe.com/questions/understanding-fees-for-refunded-payments), [Stripe refund guide](https://docs.stripe.com/refunds).
