# Wallet and operations simplification plan

Prepared 6 December 2026 for the fifteen browser comments and updated with the user's confirmed promotion and handover decisions that day. This is a coordinated implementation plan, not approval of any particular venue's financial handover or production payout. Existing approved accounting decisions remain in force; the confirmed promotion and handover rules are recorded below.

The central rule is simple: **save who owns and funds each sale when it is agreed, record actual cash once, and reuse that allocation everywhere.** Current venue ownership, a display cache, or a pooled Stripe payout must never recalculate an old receipt.

## Verified balance and refund findings

The Railway preview API was rechecked at 04:13 Qatar time on 6 December. It returns a company deficit of AUD 34.79, no company payout reserve, and AUD 245.68 under process. This is preview/QA accounting, not a live-bank balance finding.

| Component of the AUD 34.79 | Amount | Saved payer and source |
| --- | ---: | --- |
| Separate Stripe dispute fee | AUD 25.00 | Bookboll; payment PAY-024199, company entry 27 |
| Original processing cost after the disputed owned membership receipt was reversed/held | AUD 2.59 | Bookboll; PAY-024199 |
| Original processing cost after an owned booking refund | AUD 3.16 | Bookboll; PAY-024153 |
| Original processing costs on nine refunded booking deposits | AUD 4.04 | Bookboll; PAY-024102, 024100, 024073, 024071, 024069, 024091, 024089, 024083 and 024081 |
| **Total** | **AUD 34.79** | Eleven receipt costs plus one separate dispute fee |

This is not a new debit charged each time the page loads. These costs currently exceed the company income that has reached available status. Only Bookboll's subsequently cleared entitlement offsets it; providers' pooled money must not cover a Bookboll withdrawal.

Replace the unexplained red sentence with **Costs awaiting coverage · AUD 34.79** and **View breakdown**. The drawer should reconcile the starting balance, each adjustment, cleared credits, reservations and result. Every row needs payment, reason, payer, settlement amount, status and linked record. Refunds, disputes and returned fees remain distinct.

**PAY-024179 has a genuine display mismatch.** Its saved processing cost is AUD 2.59 (approximately QAR 6.22). The report adds approximately QAR 60.01 of dispute cost, producing QAR 66.23, but the UI labels the combined amount “Payment gateway fee” and prints only AUD 2.59 underneath. The saved payer is the provider. This is a misleading combined label and mismatched currency comparison, not evidence that the same AUD cost was posted twice.

Show a common cost breakdown in payment details, booking/member records and wallet detail:
- Original processing fee: actual AUD amount and payer.
- Original fee retained after refund: a status of the original cost, not another debit.
- Additional refund fee: only when separately evidenced; otherwise show zero only if confirmed, or awaiting evidence.
- Dispute fee and actual fee return: separate linked movements.
- FX loss or gain: separate, following the saved fee payer.
- Refund principal, reversed company/provider entitlement and current net effect.

The refund initiator (“provider requested”) is not the cost payer. Use explicit text such as **Paid by QA Self Transfer 17 Nov**, not “original payer.” AUD is the settlement authority; any QAR equivalent must describe the same component and its saved conversion basis. Do not sum original-currency estimates into AUD totals.

Stripe confirms that original processing/conversion fees generally are not returned and that separate refund fees depend on pricing: [Stripe refund-fee explanation](https://support.stripe.com/questions/understanding-fees-for-refunded-payments).

Add **View membership** to membership payment detail headers and allocation cards, using the existing member ID and permission-checked member drawer route. PAY-024179 already returns member 54; this is a missing navigation connection. Reuse the same link in wallet details and return to the payment without losing filters.

## Faster page loading

Observed preview HTTP durations are diagnostic samples, not guaranteed benchmarks.

| Screen | Observed request duration | Main change |
| --- | --- | --- |
| Transactions | 11.38–12.49 seconds on five requests; 0.91 seconds on another | Query a saved report projection instead of classifying all payment history for every cold request |
| All-business wallets | 1.21–1.38 seconds | Batch wallet totals and paginate businesses |
| Selected wallet entries | 0.34–0.37 seconds, with three requests within about 1.2 seconds | Fetch the selected business directly and remove duplicate watcher requests |
| Bookings | 2.10–2.35 seconds | Separate table, compact totals, full analytics and booking-form lookups |
| Calendar | About 0.50 seconds; membership schedule about 0.10 seconds | Send selected venues, reuse reference data and fetch compact events |

Implementation:
1. Transactions: retain the existing tested financial classifier, but materialize its grouped receipt/allocation results into a rebuildable read model. Refresh affected shared-charge groups after committed mutations. Query indexed pages and calculate totals separately against the same revision. Never paginate raw receipts before assembling a shared charge.
2. Wallets: separate business selector, overview, selected summary, entries and payout history. Aggregate by wallet in batches; fetch bank-country options only when the form opens. One request key controls selection/filter changes, with debounce, cancellation and stale-response protection. Replace full-index polling every fifteen seconds with a lightweight visible-data revision check.
3. Bookings: show rows without regenerating full charts and all booking-form options. Keep the four summary cards in a separate scoped aggregate. Fetch form data on opening New booking.
4. Calendar: retain date-range filtering and parallel booking/class requests; add selected venue IDs server-side, abort obsolete requests and load full financial details only when an event opens.
5. Render content independently: rows do not wait for totals, and the page does not blank during a refresh. Display “Updating” and last update when serving a prior valid display snapshot.

Targets: one request per selection change; warm useful rows under one second and normal cold load under 2.5 seconds on the same preview dataset. Measure before/after p50/p95, query counts and response sizes. These are targets to verify. Permission changes must invalidate scoped caches immediately. Refund/payout execution still uses fresh evidence and locked accounting, never the faster display cache.

## Remove operating agreements

Retire agreement creation, uploads, editing, landlord hints and agreement-dependent warnings from the venue flow and related analytics. Remove normal write endpoints once callers are removed. The reviewed code does not use operating agreements directly to compute the company wallet.

Preserve existing contracts/version history as an archive/export and retain any actual recorded obligations. Do not erase contracts, payments or journal evidence, or turn their removal into an unexplained balance change. New venue creation should ask only for the operating business and the existing transaction fee settings. Tax and earned-income classification remain deferred.

## Venue reassignment

Rename **Facility ownership** to **Operating business**. Superadmin can use **Change business** on any venue, selecting another active business or explicit **Bookboll**.

The existing transfer endpoint cannot simply be exposed more widely:
- It records an effective date but changes the venue immediately.
- It forces the destination operator to provider.
- It mixes ordinary reassignment with a historical deposit/cash reclassification mode.
- Membership owner resolution can fall back to the previous program owner even after a venue becomes Bookboll.
- Remaining membership collections can use today's program business instead of the business that sold the original contract.

Recommended flow: **Destination → Effective date/time → Impact review → Confirm**. Use venue timezone, a saved ownership version and an auditable scheduled cutover. Financial changes require superadmin review; provider staff may request them.

The review shows existing future bookings, prepaid memberships, unpaid balances, independently operated programs, pending checkouts, subscriptions, refunds/disputes, campaigns and debt. Confirm which listings/programs actually move; venue location does not prove every program has the same operator.

Confirmed financial rule: allow a separately reviewed financial handover. Ordinary reassignment still follows these defaults until that specific handover is approved:
- New contracts after cutover use the new business.
- Existing bookings/membership contracts retain their saved financial owner, including later installments, remaining online payments, refunds, disputes and debt.
- New Bookboll-owned contracts allocate the whole net online receipt to Bookboll, with actual company-paid costs; there is no external provider share.
- Changing business itself transfers no cash, fees, debts or wallet balance.
- New operator gets only the fulfillment/attendance information required for an accepted handover. Old business retains access to its own financial and source records.
- Existing unpaid arrival balances require an explicit collection arrangement; an unresolved arrangement blocks the affected handover. The simple first-release default is collection by the original business. If a later reviewed arrangement lets the new operator collect on its behalf, record the actual collector and a liability to the original owner, never new-operator revenue or an online-wallet receipt. Do not silently net that cash against unrelated balances.
- Future optional renewals are new contracts and use the new owner after customer acceptance. Existing committed installments and already-agreed automatic recurring contracts retain their saved owner and terms. The next invoice is not a new contract merely because the venue changed; moving it requires a separately accepted contract transfer or cancellation and new enrollment.

### Separately reviewed financial handover

The transfer review has an optional **Include financial handover** action. It opens a distinct proposal; selecting a new operating business never moves money automatically.

1. Select the exact bookings, memberships and future collection rights to assume. Show unpaid arrival/installment amounts, remaining service obligations, prepaid entitlement, pending refunds/disputes, debt, promotion promises and any proposed compensation. Unselected contracts stay with their original financial owner. Record the accepting businesses, effective time, responsible actor and supporting agreement/customer acceptance where required.
2. Show before/after balances in each source currency and actual AUD settlement currency. Keep historical receipts, original fee payer, processor references and accounting entries immutable. Specify who bears post-handover refunds, disputes, processing/FX costs and customer service obligations; the original responsible owner remains liable unless the reviewed agreement explicitly transfers that responsibility. No blanket transfer of all business debt or unrelated wallet funds.
3. Superadmin approves the exact version of the proposal. The system revalidates contracts, liabilities, reservations, checkout states and balances atomically before activation. Material changes require renewed review. Unresolved amounts, disputed ownership or insufficient backing block the affected financial portion, without silently changing its owner.
4. Post linked, balanced handover entries against identified ownership lots and obligations; never edit an old payment's business field. Cleared unreserved entitlement can change beneficial owner within the same reconciled pool without creating bank cash or new revenue. Pending entitlement, if assumed, keeps its existing Stripe/bank evidence, holds and release conditions. Its transfer does not make it available or restart the Wednesday clock. If the old owner has already withdrawn the money, record a handover receivable/payable outside available cash; the new owner receives no spendable wallet credit until actual recovery or funding is verified. Unpaid arrival amounts likewise remain receivables, not online cash. Cross-currency assumptions require an explicit valued settlement, not an invented FX rate.
5. Refunding the customer still uses the original payment/charge. Keep the original refund/dispute evidence linked to it, and use the approved handover allocations to attribute the economic effect once to the responsible business. Subsequent collections follow the accepted contract version; paid/processing checkouts retain their captured allocation, with any approved economic change recorded separately. Unknown or in-flight payouts cannot be repurposed; exclude those lots until their outcomes are verified. Any real compensation or external payment uses the existing approved transfer workflow and single dispatcher.
6. Provide one handover statement with source records, original seller, current responsible business, old/new rights, liabilities, compensation, actor, approval and reconciliation result. Use a stable handover ID for idempotency and lock the affected contracts, both owners, entitlement lots and treasury pool with the same ordering as refunds and payouts. A failed activation posts nothing; a later cancellation uses reviewed compensating entries. Do not erase the original handover or replay external sends.

The approval to support this workflow is not approval of a particular handover amount or liability split. Those choices belong in each concrete transfer review. No extra general policy answer is needed to prepare this workflow.

At cutover, lock/version the owner and contract snapshot. Paid/processing checkouts keep their saved owner even if the webhook arrives later. Unpaid sessions must be invalidated/requoted or explicitly grandfathered before activating the transfer; never change the recipient of an already-confirmed charge. An incomplete impact review blocks cutover.

Remove historical deposit restatement from this normal flow. Any genuine correction belongs in the separately approved historical adjustment process. Historical sales analytics use the saved financial owner; handover adjustments and later accepted contract versions are reported separately. Operational venue analytics can use current operator with a clear transfer marker. A handover is not another sale.

## One promotion model

Use one server-side promotion calculator for venue bookings, memberships, marketplace, provider website and staff-entered eligible sales. Save its immutable result on the order/contract and each allocated receipt.

A code needs: percent/fixed discount; scope; dates; maximum discount; minimum order; overall/per-customer usage; funding owner; channels; eligible payment type; and a version. Every monetary value has an explicit currency, including minimum-order and maximum-discount caps on percentage codes. Do not treat QAR and AUD caps as interchangeable. Authorized provider staff can offer discounts only for their own business. The user additionally authorized superadmin to approve provider-funded offers; capture that actor and the approved terms. Ordinary platform staff do not gain this authority.

Save: original price, discount, customer total, funding owner, fee basis/rule, provider/company entitlements, processing payer, online/arrival amounts, owner version, campaign version and each allocation. Prevent rounding leaks using currency-aware integer minor units and deterministic distribution across slots/items.

### Confirmed funding rules

Illustrative QAR100 sale, QAR20 original percentage fee, QAR10 discount; amounts below exclude actual processing costs.

| Model | Customer pays | Bookboll share | Provider share |
| --- | ---: | ---: | ---: |
| Provider-funded price discount, percentage fee recalculated on checkout price | 90 | 18 | 72 |
| Bookboll-funded external-venue discount | 90 | 10 | 80 |
| Bookboll-owned venue discount | 90 | 90 | 0 |

The user confirmed the existing net-price rule: for a provider-funded discount, a percentage platform fee or system fee is calculated on the discounted checkout price. Thus QAR90 at 20% gives Bookboll QAR18 and the provider QAR72 before actual processing costs. Do not preserve the original QAR20 fee or add another discount deduction to the provider wallet. The funding label describes who offered the price reduction; the fee naturally falls with its basis. Apply the applicable existing fee rule, not an extra platform-plus-system charge. Fixed fees retain their saved terms; this decision changes neither their amount nor other eligibility rules. Existing sold receipts and issued codes retain their saved policy. Genuine saved-payer processing shortfalls remain debt, never a silently clamped loss.

The user confirmed that Bookboll-funded external-venue discounts are initially capped at Bookboll's applicable fee. Preserve the provider's original agreed entitlement and deduct the discount from the company allocation; do not also apply the provider price-discount calculation to that promotion. For the table above, the customer pays90, the provider retains80 and Bookboll receives10. A larger subsidy is outside this release; it would require a separately approved reserved company promotion budget and explicit funded provider entitlement. For Bookboll-owned venues, the reduced online receipt belongs entirely to Bookboll before its actual costs, without an artificial internal commission cap or provider allocation.

### Payment and refund behavior

- Full online: allocate the reduced actual charge once. No second wallet discount debit after the reduced receipt has already been allocated.
- Deposit plus arrival: use funding-specific calculations. Under the confirmed provider price-discount rule, calculate the deposit/fee on the discounted sale. The fee basis is the discounted contracted sale, not only the pay-now deposit; subsequent remaining collections must not assess the same fee again. Under Bookboll funding, calculate the original deposit and provider entitlement first, then reduce the company-funded online portion. Example with QAR100, a 20% fee/deposit and QAR10 discount: provider price discount means pay now18 and arrival72; Bookboll funding means pay now10 and arrival80. Preserve fixed-deposit limits and block any allocation needing an unfunded subsidy. Show total, pay now and pay on arrival; only actual online collections enter online wallets.
- Offline: provider-funded price discounts are allowed under the chosen fee basis; record real direct collection and any genuine system-fee debt. No Stripe/Wise cash is invented. Defer Bookboll cash subsidies on offline sales initially.
- Membership: connect the currently advertised membership promo scope to the current membership checkout. Reuse existing introductory offer terms; default new codes to the first eligible payment only, with no stacking or accidental discount on every invoice. Existing sold multi-period benefits remain honored.
- Bookboll-owned online sales: one company receipt, full net amount before/after its actual costs. Old internal venue/platform analytics labels may remain historical categories, never separate wallet owners.
- Full/partial refunds: cap each refund at the actual collected amount remaining on that specific payment, with item-level saved allocations and cumulative rounding. Stripe refunds cannot include unpaid arrival amounts or direct-cash collections. Unpaid arrival debt can be cancelled; a genuine direct-cash refund is recorded against its actual collector without moving online-wallet cash. Never refund list price that was not paid or deduct/restore the promotion twice. Reverse affected net entitlements consistently; preserve separately evidenced processing/dispute/FX costs under existing payer policy.
- Code use: atomically reserve usage/budget at checkout; consume once on verified success. Unknown outcomes retain reservations. Definitively failed/expired unused checkout releases them. Recommend no automatic reusable-code restoration after a completed sale is refunded; support can issue a deliberate replacement.
- Both channels share eligibility and usage limits. Validate the saved contracting owner as well as venue/listing ID: a new business's code cannot discount the old owner's outstanding contract merely because the venue matches. Prevent code self-extension through repeated checkout sessions or a venue transfer.

Customer checkout shows original price, discount and final total, with a short “Offer from [business/Bookboll]” attribution and clear online/arrival amounts. Staff payment, booking, member and wallet drawers show **Discount funded by**, fee basis, final shares, payer of actual costs and links. Analytics report before-discount sales, discounts by funding owner and collected sales without treating discounts as cash movement or mixing QAR and AUD.

## Listing comeback offers

Move setup to **Listing extras → Comeback offer**, marked recommended but off until the business or superadmin authorizes it. Fields: discount percentage, maximum amount, a compact share example and enable switch. External listings use the approved provider-funded rule; Bookboll-owned listings fund the offer from company revenue. Copies start disabled; changing the funding business or currency requires new authorization.

Recommend one use, seven-day expiry, the same opted-in listing, and both marketplace/provider-site checkouts. Issue only after the first qualifying completed booking, subject to existing communication consent and deduplication. Notifications remain responsible for delivery templates/status, not price policy.

Stop new issuance from the obsolete global/country/city campaign defaults after migration. Preserve already-issued codes' saved funding, scope and expiry; do not silently convert an old Bookboll-funded promise into a provider charge. Pause unredeemed old-owner campaigns for explicit handling during transfer.

Initial comeback support should be venue bookings. Membership promo/intro support uses the common calculator; a membership comeback campaign needs a separate clear completion/renewal trigger before enabling it.

## Approvals

Use one compact **Approvals** module with **To review**, **Needs attention** and **History**. Type filters: Business, Venue, Booking listing, Membership listing, Business transfer, Bank account, Payout.

Rows show type icon, name, business, requested change, age, status and **Review**. A drawer contains before/after fields, readiness problems and actions. Keep long descriptions out of the list. Existing approved content remains live while edits await approval.

- Business approval precedes venue eligibility; venue/listing and membership readiness checks are explicit dependencies for the intended new action/publication. A pending queue state does not automatically suspend existing member access, booked services or an already-operating provider site.
- Membership approval checks plan, schedule/access and payment readiness without altering existing member contracts.
- Content staff handle permitted ordinary submissions; superadmin handles ownership, bank and payout approvals.
- Selected compatible content edits can be approved together with exact-version checks. Bank, ownership and financial transfers are reviewed individually. Remove blanket “Approve all” across unrelated categories.
- Request changes is its own submission state with a reason, not approved-plus-paused.
- Payout approval references the same new wallet request/recipient/quote. Provider requests are automatically generated month-end, superadmin approved, then executed by the single worker. Bookboll withdrawals are manually initiated and approved.
- Remove the older “send transfer then mark Paid” workflow from this queue. Do not create a second request or sender. Unknown external outcomes retain reservations; changed quote/recipient/amount invalidates approval.

## Delivery and acceptance

1. Correct fee labels, negative-balance explanation and membership links. Verify same underlying amounts before/after.
2. Remove agreement entry points while archiving evidence; implement request deduplication, selected-wallet loading and separate booking lookups.
3. Introduce the report read model and targeted invalidation; verify every summary/receipt allocation against the current classifier.
4. Implement ownership-version/contract snapshots and transfer impact review before enabling broader reassignment.
5. Implement the unified promotion calculator, checkout/display links and listing comeback opt-in using the confirmed funding rules.
6. Consolidate approval records and integrate the already-planned payout approval/outbox worker. Preserve the existing single financial dispatcher until cutover gates pass.

Acceptance includes both channels; external/owned businesses; full/deposit/remaining/offline payments; memberships and future charges; fixed/percentage discounts; currency exponents; mixed multi-slot rounding; failed/duplicate/unknown checkouts; full/partial refunds; disputes/fee returns; FX; transfer during checkout/refund; bank delays; Wednesday release; month-end approval; and manual company withdrawal.

Assert conservation for every real charge and reversal; no second discount debit, no rewritten historic ownership, no fictitious online cash, no duplicate fee, no stale permission cache, no weakened payout verification and no double sending. Test A→B, A→Bookboll and Bookboll→B, including existing membership debts and independently operated programs. Removing agreements or changing the operating business alone must have zero monetary delta. An approved financial handover must conserve total cash and total ownership claims, with exact source-lot links, balanced owner movements and no duplicated revenue. Test stale approvals, partial selection, pending entitlement, existing debts, refund/dispute after handover, compensation, concurrency with payouts and failed activation.

The new central journal remains a staged shadow implementation. These improvements must not suggest all legacy financial paths are already replaced. Tax and earned-income reporting stay deferred.

## Decisions confirmed on 6 December 2026

1. **Provider-funded discounts:** percentage platform/system fees use the discounted checkout price. QAR100 minus10 at20% means company18/provider72, before actual processing costs. This preserves the existing approved price-discount rule.
2. **Venue transfers:** allow a separately reviewed financial handover. Historical receipts remain immutable; any approved rights/liability changes use linked adjustments and accepted contract versions. A venue edit alone moves no money.
3. **Bookboll-funded external discounts:** cap at Bookboll's fee initially. A greater company-funded subsidy is outside the initial release.
4. **Provider-funded offers:** superadmin may authorize them. Save the actual actor and terms; ordinary platform staff cannot authorize this spending.
5. **Transfer distinction:** the new business takes future operational/service obligations at cutover regardless of historical financial handover. The user explicitly confirmed that a refund of an old receipt still comes from the original business's share. Historical earnings, receivables and financial liabilities move only through the separately selected and approved financial handover; the venue transfer alone does not reassign old money. Existing committed collections retain their saved financial owner unless that financial right is expressly included in the review. New contracts use the new business.

These policy questions are resolved. Specific handover contracts, amounts, responsibilities and compensation still require review when an actual transfer is proposed. Other defaults above remain recommendations for a simple first release; this plan does not authorize production financial cutover.

## Code evidence

- Balance calculation: [BookbollWallet](../../bookboll-BACKEND/app/Services/BookbollWallet.php); negative banner: [BookbollBalance](../../bookboll-new-system/admin/src/pages/BookbollBalance.vue).
- Combined dispute/processing cost: [ProcessingCostReport](../../bookboll-BACKEND/app/Support/ProcessingCostReport.php), [PaymentDetailService](../../bookboll-BACKEND/app/Services/PaymentDetailService.php), [CheckoutPaymentBreakdown](../../bookboll-new-system/admin/src/components/CheckoutPaymentBreakdown.vue).
- Report rebuild and broad invalidation: [PaymentReportService](../../bookboll-BACKEND/app/Services/PaymentReportService.php), [PaymentReportCache](../../bookboll-BACKEND/app/Support/PaymentReportCache.php).
- Wallet loading: [BusinessWalletController](../../bookboll-BACKEND/app/Http/Controllers/Admin/BusinessWalletController.php), [BusinessWallet page](../../bookboll-new-system/admin/src/pages/BusinessWallet.vue).
- Transfer and membership owner conflict: [VenueTransferService](../../bookboll-BACKEND/app/Services/VenueTransferService.php), [PaymentFinancialContext](../../bookboll-BACKEND/app/Support/PaymentFinancialContext.php), [MembershipListingPolicy](../../bookboll-BACKEND/app/Support/MembershipListingPolicy.php), [MembershipCollections](../../bookboll-BACKEND/app/Services/MembershipCollections.php).
- Promotion policy: [BookingPromotion](../../bookboll-BACKEND/app/Support/BookingPromotion.php), [Promocode](../../bookboll-BACKEND/app/Models/Promocode.php), [ComebackOfferService](../../bookboll-BACKEND/app/Services/ComebackOfferService.php), [existing posting specification](ACCOUNTING_POSTING_SPEC.md).
- Approval conflict: [Approvals page](../../bookboll-new-system/admin/src/pages/Approvals.vue), [ApprovalsDashboardService](../../bookboll-BACKEND/app/Services/ApprovalsDashboardService.php).
